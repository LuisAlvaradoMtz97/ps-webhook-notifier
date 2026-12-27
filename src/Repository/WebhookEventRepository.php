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

namespace WebhookPrestashop\Repository;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db;
use Throwable;
use WebhookPrestashop\Config\ModuleConfig;
use WebhookPrestashop\Database\SchemaInstaller;

class WebhookEventRepository
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    private function getTable(): string
    {
        return _DB_PREFIX_ . SchemaInstaller::TABLE_EVENTS;
    }

    /**
     * Inserta un evento en la tabla de cola. Devuelve el ID insertado o null si ya existía (idempotencia).
     */
    public function enqueue(
        string $eventId,
        string $eventName,
        string $jsonPayload,
        string $eventTimestamp,
        ?int $entityId = null,
        int $maxAttempts = ModuleConfig::DEFAULT_MAX_ATTEMPTS
    ): ?int {
        $table = $this->getTable();
        $now = date('Y-m-d H:i:s');
        $entitySql = $entityId !== null ? (string) $entityId : 'NULL';

        $sql = 'INSERT IGNORE INTO `' . bqSQL($table) . '`
            (`event_id`, `event_name`, `entity_id`, `payload`, `event_timestamp`, `status`, `attempts`, `max_attempts`, `created_at`)
            VALUES (
                \'' . pSQL($eventId) . '\',
                \'' . pSQL($eventName) . '\',
                ' . $entitySql . ',
                \'' . pSQL($jsonPayload, true) . '\',
                \'' . pSQL($eventTimestamp) . '\',
                \'' . pSQL(self::STATUS_PENDING) . '\',
                0,
                ' . (int) $maxAttempts . ',
                \'' . pSQL($now) . '\'
            )';

        $db = Db::getInstance();
        $executed = false;

        try {
            $executed = (bool) $db->execute($sql);
        } catch (Throwable) {
            $executed = false;
        }

        if (!$executed) {
            // Intento de autorecuperación si la tabla aún no existía tras una actualización
            SchemaInstaller::ensureExists();

            try {
                $executed = (bool) $db->execute($sql);
            } catch (Throwable) {
                return null;
            }
        }

        if (!$executed || (int) $db->Affected_Rows() === 0) {
            return null;
        }

        $insertId = (int) $db->Insert_ID();

        return $insertId > 0 ? $insertId : null;
    }

    /**
     * Reclama de forma atómica un evento pendiente por su ID para procesarlo sin colisión.
     */
    public function claimEventById(int $idWebhookEvent): ?array
    {
        $table = $this->getTable();
        $now = date('Y-m-d H:i:s');
        $db = Db::getInstance();

        $updateSql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_PROCESSING) . '\',
                `locked_at` = \'' . pSQL($now) . '\'
            WHERE `id_webhook_event` = ' . $idWebhookEvent . '
              AND `status` = \'' . pSQL(self::STATUS_PENDING) . '\'';

        if (!$db->execute($updateSql) || (int) $db->Affected_Rows() === 0) {
            return null;
        }

        $selectSql = 'SELECT * FROM `' . bqSQL($table) . '` WHERE `id_webhook_event` = ' . $idWebhookEvent;
        $row = $db->getRow($selectSql);

        return is_array($row) ? $row : null;
    }

    /**
     * Obtiene los IDs de eventos pendientes listos para enviarse o reintentarse.
     *
     * @return int[]
     */
    public function getReadyEventIds(int $limit = 20): array
    {
        $table = $this->getTable();
        $now = date('Y-m-d H:i:s');
        $limit = max(1, $limit);

        $sql = 'SELECT `id_webhook_event`
            FROM `' . bqSQL($table) . '`
            WHERE `status` = \'' . pSQL(self::STATUS_PENDING) . '\'
              AND (`next_retry_at` IS NULL OR `next_retry_at` <= \'' . pSQL($now) . '\')
            ORDER BY `created_at` ASC, `id_webhook_event` ASC
            LIMIT ' . $limit;

        $rows = Db::getInstance()->executeS($sql);
        if (!is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id_webhook_event'];
        }

        return $ids;
    }

    /**
     * Libera eventos que quedaron atorados en "processing" (ej. caída por memoria o timeout fatal).
     */
    public function rescueStuckProcessing(int $timeoutMinutes = 5): int
    {
        $table = $this->getTable();
        $cutoff = date('Y-m-d H:i:s', time() - (max(1, $timeoutMinutes) * 60));
        $db = Db::getInstance();

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_PENDING) . '\',
                `locked_at` = NULL
            WHERE `status` = \'' . pSQL(self::STATUS_PROCESSING) . '\'
              AND `locked_at` IS NOT NULL
              AND `locked_at` < \'' . pSQL($cutoff) . '\'';

        if (!$db->execute($sql)) {
            return 0;
        }

        return (int) $db->Affected_Rows();
    }

    /**
     * Marca un evento como enviado correctamente.
     */
    public function markSent(int $idWebhookEvent, int $httpCode): bool
    {
        $table = $this->getTable();
        $now = date('Y-m-d H:i:s');

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_SENT) . '\',
                `attempts` = `attempts` + 1,
                `http_code` = ' . $httpCode . ',
                `last_error` = NULL,
                `next_retry_at` = NULL,
                `locked_at` = NULL,
                `sent_at` = \'' . pSQL($now) . '\'
            WHERE `id_webhook_event` = ' . $idWebhookEvent;

        return (bool) Db::getInstance()->execute($sql);
    }

    /**
     * Reprograma un evento pendiente para su próximo intento con backoff.
     */
    public function markForRetry(
        int $idWebhookEvent,
        int $attempts,
        string $nextRetryAt,
        int $httpCode,
        ?string $error
    ): bool {
        $table = $this->getTable();
        $errorSql = $error !== null ? '\'' . pSQL(mb_substr($error, 0, 2000)) . '\'' : 'NULL';

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_PENDING) . '\',
                `attempts` = ' . $attempts . ',
                `next_retry_at` = \'' . pSQL($nextRetryAt) . '\',
                `locked_at` = NULL,
                `http_code` = ' . $httpCode . ',
                `last_error` = ' . $errorSql . '
            WHERE `id_webhook_event` = ' . $idWebhookEvent;

        return (bool) Db::getInstance()->execute($sql);
    }

    /**
     * Marca un evento como fallido definitivamente al agotar los intentos.
     */
    public function markFailed(int $idWebhookEvent, int $attempts, int $httpCode, ?string $error): bool
    {
        $table = $this->getTable();
        $errorSql = $error !== null ? '\'' . pSQL(mb_substr($error, 0, 2000)) . '\'' : 'NULL';

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_FAILED) . '\',
                `attempts` = ' . $attempts . ',
                `next_retry_at` = NULL,
                `locked_at` = NULL,
                `http_code` = ' . $httpCode . ',
                `last_error` = ' . $errorSql . '
            WHERE `id_webhook_event` = ' . $idWebhookEvent;

        return (bool) Db::getInstance()->execute($sql);
    }

    /**
     * Obtiene una fila de evento por su ID primario.
     *
     * @return array<string, mixed>|null
     */
    public function getEventById(int $idWebhookEvent): ?array
    {
        if ($idWebhookEvent <= 0) {
            return null;
        }

        $table = $this->getTable();
        $sql = 'SELECT * FROM `' . bqSQL($table) . '` WHERE `id_webhook_event` = ' . $idWebhookEvent;
        $row = Db::getInstance()->getRow($sql);

        return is_array($row) ? $row : null;
    }

    /**
     * Obtiene los IDs de todos los eventos fallidos ordenados del más antiguo al más reciente.
     *
     * @return int[]
     */
    public function getFailedEventIds(int $limit = 0): array
    {
        $table = $this->getTable();
        $sql = 'SELECT `id_webhook_event`
            FROM `' . bqSQL($table) . '`
            WHERE `status` = \'' . pSQL(self::STATUS_FAILED) . '\'
            ORDER BY `created_at` ASC, `id_webhook_event` ASC';

        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
        }

        $rows = Db::getInstance()->executeS($sql);
        if (!is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id_webhook_event'];
        }

        return $ids;
    }

    /**
     * Prepara un evento específico para reintento manual inmediato (otorga 1 intento adicional).
     * Por defecto permite "pending" y "failed"; con $allowSent = true también permite reenviar "sent".
     */
    public function resetEventForImmediateRetry(int $idWebhookEvent, bool $allowSent = false): bool
    {
        $table = $this->getTable();
        $allowedStatusesSql = $this->buildAllowedRetryStatusesSql($allowSent);

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_PENDING) . '\',
                `next_retry_at` = NULL,
                `locked_at` = NULL,
                `max_attempts` = GREATEST(`max_attempts`, `attempts` + 1)
            WHERE `id_webhook_event` = ' . $idWebhookEvent . '
              AND `status` IN (' . $allowedStatusesSql . ')';

        $db = Db::getInstance();

        return (bool) $db->execute($sql) && (int) $db->Affected_Rows() > 0;
    }

    /**
     * Prepara múltiples eventos seleccionados para reintento manual inmediato (otorga 1 intento adicional).
     *
     * @param int[] $eventIds
     */
    public function resetEventsForImmediateRetry(array $eventIds, bool $allowSent = false): int
    {
        $sanitizedIds = $this->sanitizeEventIds($eventIds);
        if (empty($sanitizedIds)) {
            return 0;
        }

        $table = $this->getTable();
        $allowedStatusesSql = $this->buildAllowedRetryStatusesSql($allowSent);
        $idsSql = implode(',', $sanitizedIds);
        $db = Db::getInstance();

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_PENDING) . '\',
                `next_retry_at` = NULL,
                `locked_at` = NULL,
                `max_attempts` = GREATEST(`max_attempts`, `attempts` + 1)
            WHERE `id_webhook_event` IN (' . $idsSql . ')
              AND `status` IN (' . $allowedStatusesSql . ')';

        if (!$db->execute($sql)) {
            return 0;
        }

        return (int) $db->Affected_Rows();
    }

    /**
     * Reencola todos los eventos fallidos para reintento.
     */
    public function resetAllFailedForRetry(): int
    {
        $table = $this->getTable();
        $db = Db::getInstance();

        $sql = 'UPDATE `' . bqSQL($table) . '`
            SET `status` = \'' . pSQL(self::STATUS_PENDING) . '\',
                `next_retry_at` = NULL,
                `locked_at` = NULL,
                `max_attempts` = GREATEST(`max_attempts`, `attempts` + 1)
            WHERE `status` = \'' . pSQL(self::STATUS_FAILED) . '\'';

        if (!$db->execute($sql)) {
            return 0;
        }

        return (int) $db->Affected_Rows();
    }

    /**
     * Elimina el historial con más de N días (por defecto 7 días = 1 semana).
     */
    public function purgeOlderThanDays(int $days = ModuleConfig::DEFAULT_RETENTION_DAYS): int
    {
        $table = $this->getTable();
        $days = max(1, $days);
        $cutoff = date('Y-m-d H:i:s', time() - ($days * 86400));
        $db = Db::getInstance();

        $sql = 'DELETE FROM `' . bqSQL($table) . '`
            WHERE `created_at` < \'' . pSQL($cutoff) . '\'';

        if (!$db->execute($sql)) {
            return 0;
        }

        return (int) $db->Affected_Rows();
    }

    /**
     * Devuelve el resumen de contadores por estado.
     *
     * @return array{total: int, pending: int, processing: int, sent: int, failed: int}
     */
    public function getStatusCounts(): array
    {
        $table = $this->getTable();
        $counts = [
            'total' => 0,
            'pending' => 0,
            'processing' => 0,
            'sent' => 0,
            'failed' => 0,
        ];

        $sql = 'SELECT `status`, COUNT(*) AS `total`
            FROM `' . bqSQL($table) . '`
            GROUP BY `status`';

        $rows = Db::getInstance()->executeS($sql);
        if (!is_array($rows)) {
            return $counts;
        }

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? '');
            $total = (int) ($row['total'] ?? 0);
            if (array_key_exists($status, $counts)) {
                $counts[$status] = $total;
            }
            $counts['total'] += $total;
        }

        return $counts;
    }

    /**
     * Obtiene eventos paginados para la tabla visual del Backoffice.
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, total_pages: int}
     */
    public function getEvents(string $statusFilter = '', int $page = 1, int $perPage = 15): array
    {
        $table = $this->getTable();
        $allowedStatuses = [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_SENT,
            self::STATUS_FAILED,
        ];

        $where = '';
        if (in_array($statusFilter, $allowedStatuses, true)) {
            $where = ' WHERE `status` = \'' . pSQL($statusFilter) . '\'';
        }

        $countSql = 'SELECT COUNT(*) FROM `' . bqSQL($table) . '`' . $where;
        $total = (int) Db::getInstance()->getValue($countSql);

        $perPage = max(1, $perPage);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $totalPages));
        $offset = ($page - 1) * $perPage;

        $listSql = 'SELECT *
            FROM `' . bqSQL($table) . '`' . $where . '
            ORDER BY `created_at` DESC, `id_webhook_event` DESC
            LIMIT ' . $perPage . ' OFFSET ' . $offset;

        $rows = Db::getInstance()->executeS($listSql);

        return [
            'items' => is_array($rows) ? $rows : [],
            'total' => $total,
            'page' => $page,
            'total_pages' => $totalPages,
        ];
    }

    private function buildAllowedRetryStatusesSql(bool $allowSent): string
    {
        $statuses = [
            '\'' . pSQL(self::STATUS_PENDING) . '\'',
            '\'' . pSQL(self::STATUS_FAILED) . '\'',
        ];

        if ($allowSent) {
            $statuses[] = '\'' . pSQL(self::STATUS_SENT) . '\'';
        }

        return implode(', ', $statuses);
    }

    /**
     * @param array<int|string, mixed> $eventIds
     *
     * @return int[]
     */
    private function sanitizeEventIds(array $eventIds): array
    {
        $clean = [];
        foreach ($eventIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $clean[$intId] = $intId;
            }
        }

        return array_values($clean);
    }
}
