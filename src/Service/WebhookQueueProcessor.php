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

namespace WebhookPrestashop\Service;

if (!defined('_PS_VERSION_')) {
    exit;
}

use WebhookPrestashop\Config\ModuleConfig;
use WebhookPrestashop\Database\SchemaInstaller;
use WebhookPrestashop\HttpClient\WebhookSender;
use WebhookPrestashop\Logger\WebhookLogger;
use WebhookPrestashop\Repository\WebhookEventRepository;

class WebhookQueueProcessor
{
    private const BACKOFF_SECONDS = [60, 300, 900, 3600, 21600];

    private WebhookEventRepository $repository;
    private WebhookSender $sender;

    public function __construct(?WebhookSender $sender = null, ?WebhookEventRepository $repository = null)
    {
        $this->sender = $sender ?? new WebhookSender();
        $this->repository = $repository ?? new WebhookEventRepository();
    }

    /**
     * Procesa un evento recién encolado (ejecutado típicamente desde register_shutdown_function).
     *
     * @return array{claimed: bool, success: bool, http_code: int, error: ?string, duration_ms: float}
     */
    public function processSingleEvent(int $idWebhookEvent): array
    {
        $event = $this->repository->claimEventById($idWebhookEvent);
        if ($event === null) {
            return [
                'claimed' => false,
                'success' => false,
                'http_code' => 0,
                'error' => 'El evento no está pendiente o ya fue reclamado por otro proceso.',
                'duration_ms' => 0.0,
            ];
        }

        $result = $this->dispatchEventRow($event);

        return [
            'claimed' => true,
            'success' => $result['success'],
            'http_code' => $result['http_code'],
            'error' => $result['error'],
            'duration_ms' => $result['duration_ms'],
        ];
    }

    /**
     * Reintenta un evento puntual desde el Backoffice sin esperar al cron.
     *
     * @return array{claimed: bool, success: bool, http_code: int, error: ?string, duration_ms: float}
     */
    public function retryEventNow(int $idWebhookEvent): array
    {
        SchemaInstaller::ensureExists();
        $this->repository->resetEventForImmediateRetry($idWebhookEvent);

        return $this->processSingleEvent($idWebhookEvent);
    }

    /**
     * Procesa un lote de eventos pendientes (usado por el Cron y el botón manual del Backoffice).
     * Rescata procesos colgados, purga historial > 7 días y protege contra saturación de memoria.
     *
     * @return array{rescued: int, purged: int, processed: int, sent: int, retried: int, failed: int, stopped_memory: bool}
     */
    public function processBatch(int $limit = 20): array
    {
        SchemaInstaller::ensureExists();

        $rescued = $this->repository->rescueStuckProcessing(5);
        $purged = $this->repository->purgeOlderThanDays(ModuleConfig::DEFAULT_RETENTION_DAYS);

        $stats = [
            'rescued' => $rescued,
            'purged' => $purged,
            'processed' => 0,
            'sent' => 0,
            'retried' => 0,
            'failed' => 0,
            'stopped_memory' => false,
        ];

        $ids = $this->repository->getReadyEventIds($limit);
        foreach ($ids as $idWebhookEvent) {
            if ($this->isMemoryNearLimit()) {
                $stats['stopped_memory'] = true;
                WebhookLogger::warning('Procesamiento de cola detenido preventivamente por uso cercano al límite de memoria.');

                break;
            }

            $event = $this->repository->claimEventById($idWebhookEvent);
            if ($event === null) {
                continue;
            }

            $result = $this->dispatchEventRow($event);
            $stats['processed']++;

            if ($result['success']) {
                $stats['sent']++;
            } elseif ($result['marked_failed']) {
                $stats['failed']++;
            } else {
                $stats['retried']++;
            }

            unset($event, $result);
        }

        return $stats;
    }

    /**
     * Ejecuta el envío HTTP de una fila de cola y actualiza su estado resultante.
     *
     * @return array{success: bool, http_code: int, error: ?string, duration_ms: float, marked_failed: bool}
     */
    private function dispatchEventRow(array $event): array
    {
        $idWebhookEvent = (int) $event['id_webhook_event'];
        $entityId = isset($event['entity_id']) && $event['entity_id'] !== null ? (int) $event['entity_id'] : null;

        if (!ModuleConfig::isEnabled()) {
            $err = 'El módulo está deshabilitado actualmente; el evento permanecerá reprogramado.';
            $attempts = ((int) $event['attempts']) + 1;
            $maxAttempts = max(1, (int) $event['max_attempts']);

            return $this->handleFailure($idWebhookEvent, $attempts, $maxAttempts, 0, $err, 0.0);
        }

        $result = $this->sender->sendStoredPayload(
            (string) $event['event_name'],
            (string) $event['event_id'],
            (string) $event['event_timestamp'],
            (string) $event['payload'],
            $entityId
        );

        if ($result['success']) {
            $this->repository->markSent($idWebhookEvent, (int) $result['http_code']);

            return [
                'success' => true,
                'http_code' => (int) $result['http_code'],
                'error' => null,
                'duration_ms' => (float) $result['duration_ms'],
                'marked_failed' => false,
            ];
        }

        $attempts = ((int) $event['attempts']) + 1;
        $maxAttempts = max(1, (int) $event['max_attempts']);

        return $this->handleFailure(
            $idWebhookEvent,
            $attempts,
            $maxAttempts,
            (int) $result['http_code'],
            $result['error'],
            (float) $result['duration_ms']
        );
    }

    /**
     * Decide si el evento se reprograma con backoff exponencial o pasa a estado fallido definitivo.
     *
     * @return array{success: bool, http_code: int, error: ?string, duration_ms: float, marked_failed: bool}
     */
    private function handleFailure(
        int $idWebhookEvent,
        int $attempts,
        int $maxAttempts,
        int $httpCode,
        ?string $error,
        float $durationMs
    ): array {
        if ($attempts >= $maxAttempts) {
            $this->repository->markFailed($idWebhookEvent, $attempts, $httpCode, $error);

            return [
                'success' => false,
                'http_code' => $httpCode,
                'error' => $error,
                'duration_ms' => $durationMs,
                'marked_failed' => true,
            ];
        }

        $delaySeconds = $this->getBackoffSeconds($attempts);
        $nextRetryAt = date('Y-m-d H:i:s', time() + $delaySeconds);
        $this->repository->markForRetry($idWebhookEvent, $attempts, $nextRetryAt, $httpCode, $error);

        return [
            'success' => false,
            'http_code' => $httpCode,
            'error' => $error,
            'duration_ms' => $durationMs,
            'marked_failed' => false,
        ];
    }

    private function getBackoffSeconds(int $attemptNumber): int
    {
        $index = max(0, min($attemptNumber - 1, count(self::BACKOFF_SECONDS) - 1));

        return self::BACKOFF_SECONDS[$index];
    }

    private function isMemoryNearLimit(): bool
    {
        $limitStr = trim((string) ini_get('memory_limit'));
        if ($limitStr === '' || $limitStr === '-1') {
            return false;
        }

        $limitBytes = $this->parseMemoryLimitToBytes($limitStr);
        if ($limitBytes <= 0) {
            return false;
        }

        return memory_get_usage(true) >= (int) ($limitBytes * 0.80);
    }

    private function parseMemoryLimitToBytes(string $value): int
    {
        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => (int) $value,
        };
    }
}
