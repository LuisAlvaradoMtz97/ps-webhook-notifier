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
     * @return array{claimed: bool, success: bool, http_code: int, error: ?string, duration_ms: float, marked_failed: bool, attempts: int, max_attempts: int}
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
                'marked_failed' => false,
                'attempts' => 0,
                'max_attempts' => 0,
            ];
        }

        $result = $this->dispatchEventRow($event);

        return [
            'claimed' => true,
            'success' => $result['success'],
            'http_code' => $result['http_code'],
            'error' => $result['error'],
            'duration_ms' => $result['duration_ms'],
            'marked_failed' => $result['marked_failed'],
            'attempts' => $result['attempts'],
            'max_attempts' => $result['max_attempts'],
        ];
    }

    /**
     * Reintenta un evento puntual desde el Backoffice sin esperar al cron.
     * Mantiene el mismo payload JSON y event_id, otorgando 1 intento adicional.
     *
     * @return array{claimed: bool, success: bool, http_code: int, error: ?string, duration_ms: float, marked_failed: bool, previous_status: ?string, attempts: int, max_attempts: int}
     */
    public function retryEventNow(int $idWebhookEvent, bool $allowSent = false, string $actor = 'Backoffice'): array
    {
        SchemaInstaller::ensureExists();

        $existing = $this->repository->getEventById($idWebhookEvent);
        if ($existing === null) {
            return [
                'claimed' => false,
                'success' => false,
                'http_code' => 0,
                'error' => 'El evento no existe o ya fue purgado.',
                'duration_ms' => 0.0,
                'marked_failed' => false,
                'previous_status' => null,
                'attempts' => 0,
                'max_attempts' => 0,
            ];
        }

        $previousStatus = (string) ($existing['status'] ?? '');
        $eventName = (string) ($existing['event_name'] ?? '');
        $eventId = (string) ($existing['event_id'] ?? '');
        $entityId = isset($existing['entity_id']) && $existing['entity_id'] !== null ? (int) $existing['entity_id'] : null;

        $allowedStatuses = [
            WebhookEventRepository::STATUS_PENDING,
            WebhookEventRepository::STATUS_FAILED,
        ];
        if ($allowSent) {
            $allowedStatuses[] = WebhookEventRepository::STATUS_SENT;
        }

        if (!in_array($previousStatus, $allowedStatuses, true)) {
            $error = $previousStatus === WebhookEventRepository::STATUS_SENT
                ? 'El evento ya fue enviado; confirma el reenvío para volver a enviarlo.'
                : sprintf('El evento está en estado "%s" y no puede reintentarse en este momento.', $previousStatus);

            return [
                'claimed' => false,
                'success' => false,
                'http_code' => 0,
                'error' => $error,
                'duration_ms' => 0.0,
                'marked_failed' => false,
                'previous_status' => $previousStatus,
                'attempts' => (int) ($existing['attempts'] ?? 0),
                'max_attempts' => (int) ($existing['max_attempts'] ?? 0),
            ];
        }

        $reset = $this->repository->resetEventForImmediateRetry($idWebhookEvent, $allowSent);
        if (!$reset) {
            return [
                'claimed' => false,
                'success' => false,
                'http_code' => 0,
                'error' => 'No se pudo preparar el evento para reintento (puede estar procesándose en otro hilo).',
                'duration_ms' => 0.0,
                'marked_failed' => false,
                'previous_status' => $previousStatus,
                'attempts' => (int) ($existing['attempts'] ?? 0),
                'max_attempts' => (int) ($existing['max_attempts'] ?? 0),
            ];
        }

        $actionLabel = $previousStatus === WebhookEventRepository::STATUS_SENT
            ? 'Reenvío manual (evento ya enviado)'
            : 'Reintento manual';
        $startMessage = sprintf(
            '%s iniciado por %s para evento #%d [%s | %s] (estado previo: %s)',
            $actionLabel,
            $actor,
            $idWebhookEvent,
            $eventName,
            $eventId,
            $previousStatus
        );

        if ($previousStatus === WebhookEventRepository::STATUS_SENT) {
            WebhookLogger::warning($startMessage, $entityId);
        } else {
            WebhookLogger::info($startMessage, $entityId);
        }

        $result = $this->processSingleEvent($idWebhookEvent);
        $result['previous_status'] = $previousStatus;

        if (!$result['claimed']) {
            WebhookLogger::warning(
                sprintf(
                    '%s omitido por %s para evento #%d [%s | %s]: %s',
                    $actionLabel,
                    $actor,
                    $idWebhookEvent,
                    $eventName,
                    $eventId,
                    $result['error'] ?? 'ya reclamado'
                ),
                $entityId
            );

            return $result;
        }

        if ($result['success']) {
            $successMessage = sprintf(
                '%s exitoso por %s para evento #%d [%s | %s] (estado previo: %s, intento %d/%d, HTTP %d en %sms)',
                $actionLabel,
                $actor,
                $idWebhookEvent,
                $eventName,
                $eventId,
                $previousStatus,
                $result['attempts'],
                $result['max_attempts'],
                $result['http_code'],
                $result['duration_ms']
            );
            if ($previousStatus === WebhookEventRepository::STATUS_SENT) {
                WebhookLogger::warning($successMessage, $entityId);
            } else {
                WebhookLogger::info($successMessage, $entityId);
            }
        } else {
            WebhookLogger::error(
                sprintf(
                    '%s fallido por %s para evento #%d [%s | %s] (estado previo: %s, intento %d/%d, HTTP %d, error: %s)',
                    $actionLabel,
                    $actor,
                    $idWebhookEvent,
                    $eventName,
                    $eventId,
                    $previousStatus,
                    $result['attempts'],
                    $result['max_attempts'],
                    $result['http_code'],
                    $result['error'] ?? 'desconocido'
                ),
                $entityId
            );
        }

        return $result;
    }

    /**
     * Reintenta un lote acotado de eventos seleccionados desde el Backoffice para no saturar al receptor.
     *
     * @param array<int|string, mixed> $eventIds
     *
     * @return array{
     *     processed: int,
     *     sent: int,
     *     retried: int,
     *     failed: int,
     *     skipped: int,
     *     stopped_memory: bool,
     *     deferred_ids: int[],
     *     items: array<int, array{id: int, success: bool, skipped: bool, previous_status: ?string, http_code: int, error: ?string, duration_ms: float}>
     * }
     */
    public function retrySelectedEvents(
        array $eventIds,
        bool $allowSent = false,
        int $batchSize = 10,
        string $actor = 'Backoffice'
    ): array {
        SchemaInstaller::ensureExists();

        $uniqueIds = [];
        foreach ($eventIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $uniqueIds[$intId] = $intId;
            }
        }

        $orderedIds = array_values($uniqueIds);
        $batchSize = min(50, max(1, $batchSize));
        $currentBatchIds = array_slice($orderedIds, 0, $batchSize);
        $deferredIds = array_slice($orderedIds, $batchSize);

        $stats = [
            'processed' => 0,
            'sent' => 0,
            'retried' => 0,
            'failed' => 0,
            'skipped' => 0,
            'stopped_memory' => false,
            'deferred_ids' => $deferredIds,
            'items' => [],
        ];

        if (empty($currentBatchIds)) {
            return $stats;
        }

        foreach ($currentBatchIds as $index => $idWebhookEvent) {
            if ($this->isMemoryNearLimit()) {
                $stats['stopped_memory'] = true;
                $stats['deferred_ids'] = array_merge(array_slice($currentBatchIds, $index), $deferredIds);
                WebhookLogger::warning('Reintento por lotes detenido preventivamente por uso cercano al límite de memoria.');

                break;
            }

            $result = $this->retryEventNow($idWebhookEvent, $allowSent, $actor);
            if (!$result['claimed']) {
                $stats['skipped']++;
                $stats['items'][] = [
                    'id' => $idWebhookEvent,
                    'success' => false,
                    'skipped' => true,
                    'previous_status' => $result['previous_status'],
                    'http_code' => $result['http_code'],
                    'error' => $result['error'],
                    'duration_ms' => $result['duration_ms'],
                ];

                continue;
            }

            $stats['processed']++;
            if ($result['success']) {
                $stats['sent']++;
            } elseif ($result['marked_failed']) {
                $stats['failed']++;
            } else {
                $stats['retried']++;
            }

            $stats['items'][] = [
                'id' => $idWebhookEvent,
                'success' => $result['success'],
                'skipped' => false,
                'previous_status' => $result['previous_status'],
                'http_code' => $result['http_code'],
                'error' => $result['error'],
                'duration_ms' => $result['duration_ms'],
            ];
        }

        WebhookLogger::info(
            sprintf(
                'Resumen de reintento por lotes ejecutado por %s | Procesados: %d | Enviados: %d | Reprogramados: %d | Fallidos: %d | Omitidos: %d | Diferidos: %d',
                $actor,
                $stats['processed'],
                $stats['sent'],
                $stats['retried'],
                $stats['failed'],
                $stats['skipped'],
                count($stats['deferred_ids'])
            )
        );

        return $stats;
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
     * @return array{success: bool, http_code: int, error: ?string, duration_ms: float, marked_failed: bool, attempts: int, max_attempts: int}
     */
    private function dispatchEventRow(array $event): array
    {
        $idWebhookEvent = (int) $event['id_webhook_event'];
        $entityId = isset($event['entity_id']) && $event['entity_id'] !== null ? (int) $event['entity_id'] : null;
        $attempts = ((int) $event['attempts']) + 1;
        $maxAttempts = max(1, (int) $event['max_attempts']);

        if (!ModuleConfig::isEnabled()) {
            $err = 'El módulo está deshabilitado actualmente; el evento permanecerá reprogramado.';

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
                'attempts' => $attempts,
                'max_attempts' => $maxAttempts,
            ];
        }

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
     * @return array{success: bool, http_code: int, error: ?string, duration_ms: float, marked_failed: bool, attempts: int, max_attempts: int}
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
                'attempts' => $attempts,
                'max_attempts' => $maxAttempts,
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
            'attempts' => $attempts,
            'max_attempts' => $maxAttempts,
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
