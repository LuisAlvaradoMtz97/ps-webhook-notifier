<?php

/**
 * 2026 Webhook PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/afl-3.0.php
 *
 * @author    Luis Eduardo Alvarado Martínez <luis.alvaradomtz97@gmail.com>
 * @copyright 2026 Webhook PrestaShop
 * @license   https://opensource.org/licenses/afl-3.0.php Academic Free License (AFL 3.0)
 */

declare(strict_types=1);

namespace WebhookPrestashop\HttpClient;

if (!defined('_PS_VERSION_')) {
    exit;
}

use WebhookPrestashop\Config\ModuleConfig;
use WebhookPrestashop\DTO\CustomerMessagePayload;
use WebhookPrestashop\DTO\CustomerPayload;
use WebhookPrestashop\DTO\OrderPayload;
use WebhookPrestashop\DTO\OrderReturnPayload;
use WebhookPrestashop\DTO\PayloadInterface;
use WebhookPrestashop\Enum\TipoPruebas;
use WebhookPrestashop\Logger\WebhookLogger;
use WebhookPrestashop\Repository\WebhookEventRepository;
use WebhookPrestashop\Service\WebhookQueueProcessor;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\RequestOptions;
use Throwable;
use WebhookPrestashop\DTO\OrderShipingPayload;

class WebhookSender
{
    /**
     * Modo híbrido (Outbox):
     * 1. Persiste el evento en MySQL en estado "pending" para no perderlo ante caídas de memoria o red.
     * 2. Programa el envío inmediato al finalizar la respuesta HTTP (register_shutdown_function),
     *    capturando únicamente el ID numérico en memoria.
     * 3. Si el proceso PHP muere antes o el receptor falla, el Cron rescata y reintenta el evento.
     *
     * @return array{success: bool, http_code: int, response: string, error: ?string, duration_ms: float}
     */
    public function send(PayloadInterface $payload, ?int $entityId = null): array
    {
        $url = trim(ModuleConfig::getWebhookUrl());
        if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            $err = 'URL de Webhook inválida o no configurada.';
            WebhookLogger::warning($err, $entityId);

            return [
                'success'     => false,
                'http_code'   => 0,
                'response'    => '',
                'error'       => $err,
                'duration_ms' => 0.0,
            ];
        }

        $jsonBody   = $payload->toJson();
        $payloadArr = $payload->toArray();
        $eventName  = $payload->getEventName();
        $eventId    = $payload->getEventId();
        $timestamp  = (string) ($payloadArr['timestamp'] ?? date('c'));

        $repository     = new WebhookEventRepository();
        $idWebhookEvent = $repository->enqueue(
            $eventId,
            $eventName,
            $jsonBody,
            $timestamp,
            $entityId,
            ModuleConfig::DEFAULT_MAX_ATTEMPTS
        );

        if ($idWebhookEvent === null) {
            return [
                'success'     => false,
                'http_code'   => 0,
                'response'    => '',
                'error'       => 'El evento ya fue encolado previamente o no se pudo persistir en base de datos.',
                'duration_ms' => 0.0,
            ];
        }

        register_shutdown_function(
            static function () use ($idWebhookEvent): void {
                // En PHP-FPM: libera al cliente ANTES de ejecutar el HTTP request.
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }

                (new WebhookQueueProcessor())->processSingleEvent($idWebhookEvent);
            }
        );

        // Retornamos de forma inmediata — el envío real ocurrirá en el shutdown del proceso (o por Cron si cae PHP).
        WebhookLogger::info(
            sprintf('Webhook [%s] guardado en cola (#%d) para envío post-respuesta a %s', $eventName, $idWebhookEvent, $url),
            $entityId
        );

        return [
            'success'     => true,
            'http_code'   => 0,
            'response'    => '',
            'error'       => null,
            'duration_ms' => 0.0,
        ];
    }

    /**
     * Envía un payload de prueba de forma SÍNCRONA.
     * Usado exclusivamente desde el backoffice para mostrar el resultado al administrador.
     * No usa register_shutdown_function — necesitamos la respuesta de forma inmediata.
     *
     * @param TipoPruebas $tipoPrueba Tipo de prueba a despachar
     *
     * @return array{success: bool, http_code: int, response: string, error: ?string, duration_ms: float}
     */
    public function sendTest(TipoPruebas $tipoPrueba = TipoPruebas::PEDIDO_NUEVO): array
    {
        $payload = match ($tipoPrueba) {
            TipoPruebas::PEDIDO_NUEVO => OrderPayload::createTestPayload('order.created'),
            TipoPruebas::PEDIDO_MODIFICADO => OrderPayload::createTestPayload('order.status_updated'),
            TipoPruebas::PEDIDO_CANCELADO => OrderPayload::createTestPayload('order.cancelled'),
            TipoPruebas::DEVOLUCION_PEDIDO => OrderReturnPayload::createTestPayload('order_return.created'),
            TipoPruebas::CLIENTE_NUEVO => CustomerPayload::createTestPayload('customer.created'),
            TipoPruebas::MENSAJE_CLIENTE => CustomerMessagePayload::createTestPayload('customerMessage.created'),
            TipoPruebas::PEDIDO_CAMBIO_NUMERO_ENVIO => OrderShipingPayload::createTestPayload('order.update_shiping'),
        };

        return $this->sendSync($payload, null);
    }

    /**
     * Envío síncrono completo: construye los headers y ejecuta el HTTP request
     * de forma bloqueante, devolviendo el resultado completo con código HTTP.
     *
     * Usado por sendTest(). Los hooks de PrestaShop deben usar send() en su lugar.
     *
     * @return array{success: bool, http_code: int, response: string, error: ?string, duration_ms: float}
     */
    public function sendSync(PayloadInterface $payload, ?int $entityId): array
    {
        $jsonBody   = $payload->toJson();
        $payloadArr = $payload->toArray();
        $eventName  = $payload->getEventName();
        $eventId    = $payload->getEventId();
        $timestamp  = (string) ($payloadArr['timestamp'] ?? date('c'));

        return $this->sendStoredPayload($eventName, $eventId, $timestamp, $jsonBody, $entityId);
    }

    /**
     * Envía un payload ya serializado (usado por sendSync y por la cola persistente).
     *
     * @return array{success: bool, http_code: int, response: string, error: ?string, duration_ms: float}
     */
    public function sendStoredPayload(
        string $eventName,
        string $eventId,
        string $timestamp,
        string $jsonBody,
        ?int $entityId = null
    ): array {
        $url = trim(ModuleConfig::getWebhookUrl());
        if (empty($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            $err = 'URL de Webhook inválida o no configurada.';
            WebhookLogger::warning($err, $entityId);

            return [
                'success'     => false,
                'http_code'   => 0,
                'response'    => '',
                'error'       => $err,
                'duration_ms' => 0.0,
            ];
        }

        $timeout   = ModuleConfig::getTimeout();
        $verifySsl = ModuleConfig::isVerifySsl();
        $headers   = $this->buildHeaders($eventName, $eventId, $timestamp, $jsonBody);

        $startTime             = microtime(true);
        $result                = $this->executeRequest($url, $jsonBody, $headers, $timeout, $verifySsl, $eventName, $entityId);
        $result['duration_ms'] = round((microtime(true) - $startTime) * 1000, 2);

        return $result;
    }

    /**
     * Construye las cabeceras HTTP estándar y firma HMAC-SHA256.
     *
     * @return array<string, string>
     */
    private function buildHeaders(string $eventName, string $eventId, string $timestamp, string $jsonBody): array
    {
        $secret  = ModuleConfig::getSecretToken();
        $headers = [
            'Content-Type'        => 'application/json',
            'Accept'              => 'application/json',
            'User-Agent'          => 'WebhookPrestashop/1.0',
            'X-Webhook-Event'     => $eventName,
            'X-Webhook-Delivery'  => $eventId,
            'X-Webhook-Timestamp' => $timestamp,
        ];

        if (!empty($secret)) {
            $headers['Authorization']       = 'Bearer ' . $secret;
            $headers['X-Webhook-Signature'] = 'sha256=' . hash_hmac('sha256', $jsonBody, $secret);
        }

        return $headers;
    }

    /**
     * Ejecuta el HTTP request real y registra el resultado en los logs de PrestaShop.
     *
     * Es llamado tanto desde el shutdown (async via send()) como directamente
     * desde sendSync(). Se declara public para que el closure del shutdown
     * pueda invocarlo correctamente, pero debe tratarse como @internal.
     *
     * @internal No invocar directamente desde fuera de WebhookSender.
     *
     * @return array{success: bool, http_code: int, response: string, error: ?string, duration_ms: float}
     */
    public function executeRequest(
        string $url,
        string $body,
        array  $headers,
        int    $timeout,
        bool   $verifySsl,
        string $eventName,
        ?int   $entityId
    ): array {
        $startTime = microtime(true);

        if (class_exists(GuzzleClient::class)) {
            $result = $this->sendWithGuzzle($url, $body, $headers, $timeout, $verifySsl);
        } else {
            $result = $this->sendWithCurl($url, $body, $headers, $timeout, $verifySsl);
        }

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);
        $result['duration_ms'] = $durationMs;

        if ($result['success']) {
            WebhookLogger::info(
                sprintf(
                    'Webhook [%s] enviado con éxito a %s (HTTP %d en %sms)',
                    $eventName,
                    $url,
                    $result['http_code'],
                    $durationMs
                ),
                $entityId
            );
        } else {
            WebhookLogger::error(
                sprintf(
                    'Fallo al enviar Webhook [%s] a %s (HTTP %d, error: %s)',
                    $eventName,
                    $url,
                    $result['http_code'],
                    $result['error'] ?? 'desconocido'
                ),
                $entityId
            );
        }

        return $result;
    }

    /**
     * Envía el payload usando Guzzle (disponible en PrestaShop 9 / Symfony).
     */
    private function sendWithGuzzle(
        string $url,
        string $body,
        array  $headers,
        int    $timeout,
        bool   $verifySsl
    ): array {
        try {
            $client = new GuzzleClient([
                RequestOptions::TIMEOUT         => $timeout,
                RequestOptions::CONNECT_TIMEOUT => min(3, $timeout),
                RequestOptions::VERIFY          => $verifySsl,
                RequestOptions::HTTP_ERRORS     => false,
            ]);

            $response   = $client->post($url, [
                RequestOptions::HEADERS => $headers,
                RequestOptions::BODY    => $body,
            ]);

            $statusCode   = $response->getStatusCode();
            $responseBody = (string) $response->getBody();
            $isSuccess    = ($statusCode >= 200 && $statusCode < 300);

            return [
                'success'  => $isSuccess,
                'http_code' => $statusCode,
                'response' => $responseBody,
                'error'    => $isSuccess ? null : sprintf('El servidor respondió con código HTTP %d', $statusCode),
            ];
        } catch (Throwable $e) {
            return [
                'success'   => false,
                'http_code' => 0,
                'response'  => '',
                'error'     => $e->getMessage(),
            ];
        }
    }

    /**
     * Envía el payload usando cURL nativo (fallback cuando Guzzle no está disponible).
     */
    private function sendWithCurl(
        string $url,
        string $body,
        array  $headers,
        int    $timeout,
        bool   $verifySsl
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'success'   => false,
                'http_code' => 0,
                'response'  => '',
                'error'     => 'No se pudo inicializar cURL',
            ];
        }

        $formattedHeaders = [];
        foreach ($headers as $name => $value) {
            $formattedHeaders[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $formattedHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        $response  = curl_exec($ch);
        $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return [
                'success'   => false,
                'http_code' => $httpCode,
                'response'  => '',
                'error'     => $curlError ?: 'Error desconocido en cURL',
            ];
        }

        $isSuccess = ($httpCode >= 200 && $httpCode < 300);

        return [
            'success'   => $isSuccess,
            'http_code' => $httpCode,
            'response'  => (string) $response,
            'error'     => $isSuccess ? null : sprintf('El servidor respondió con código HTTP %d', $httpCode),
        ];
    }
}
