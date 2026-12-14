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

namespace WebhookPrestashop\Database;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Db;

class SchemaInstaller
{
    public const TABLE_EVENTS = 'webhookprestashop_events';

    private static bool $ensured = false;

    /**
     * Crea la tabla de cola de eventos del módulo si no existe.
     */
    public static function install(): bool
    {
        $tableName = _DB_PREFIX_ . self::TABLE_EVENTS;
        $engine = defined('_MYSQL_ENGINE_') ? _MYSQL_ENGINE_ : 'InnoDB';

        $sql = 'CREATE TABLE IF NOT EXISTS `' . bqSQL($tableName) . '` (
            `id_webhook_event` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `event_id` VARCHAR(64) NOT NULL,
            `event_name` VARCHAR(64) NOT NULL,
            `entity_id` INT UNSIGNED NULL DEFAULT NULL,
            `payload` LONGTEXT NOT NULL,
            `event_timestamp` VARCHAR(40) NOT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT \'pending\',
            `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
            `next_retry_at` DATETIME NULL DEFAULT NULL,
            `locked_at` DATETIME NULL DEFAULT NULL,
            `http_code` SMALLINT UNSIGNED NULL DEFAULT NULL,
            `last_error` TEXT NULL DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `sent_at` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id_webhook_event`),
            UNIQUE KEY `uniq_event_id` (`event_id`),
            KEY `idx_status_retry` (`status`, `next_retry_at`),
            KEY `idx_locked_at` (`locked_at`),
            KEY `idx_created_at` (`created_at`)
        ) ENGINE=' . pSQL($engine) . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;';

        $result = Db::getInstance()->execute($sql);
        if ($result) {
            self::$ensured = true;
        }

        return (bool) $result;
    }

    /**
     * Elimina la tabla de cola de eventos al desinstalar el módulo.
     */
    public static function uninstall(): bool
    {
        $tableName = _DB_PREFIX_ . self::TABLE_EVENTS;
        $sql = 'DROP TABLE IF EXISTS `' . bqSQL($tableName) . '`;';
        self::$ensured = false;

        return (bool) Db::getInstance()->execute($sql);
    }

    /**
     * Garantiza una sola vez por petición que la tabla exista (útil tras actualizaciones sin reinstalar).
     */
    public static function ensureExists(): bool
    {
        if (self::$ensured) {
            return true;
        }

        return self::install();
    }
}
