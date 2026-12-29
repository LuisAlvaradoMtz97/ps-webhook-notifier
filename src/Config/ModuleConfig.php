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

namespace WebhookPrestashop\Config;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Configuration;
use Throwable;

class ModuleConfig
{
    public const KEY_ENABLED = 'WEBHOOKPRESTASHOP_ENABLED';
    public const KEY_WEBHOOK_URL = 'WEBHOOKPRESTASHOP_WEBHOOK_URL';
    public const KEY_SECRET_TOKEN = 'WEBHOOKPRESTASHOP_SECRET_TOKEN';
    public const KEY_TIMEOUT = 'WEBHOOKPRESTASHOP_TIMEOUT';
    public const KEY_VERIFY_SSL = 'WEBHOOKPRESTASHOP_VERIFY_SSL';
    public const KEY_NOTIFY_ORDERS = 'WEBHOOKPRESTASHOP_NOTIFY_ORDERS';
    public const KEY_NOTIFY_STATUS_CHANGE = 'WEBHOOKPRESTASHOP_NOTIFY_STATUS';
    public const KEY_NOTIFY_CUSTOMER_REGISTRATION = 'WEBHOOKPRESTASHOP_NOTIFY_CUSTOMER';
    public const KEY_LOG_REQUESTS = 'WEBHOOKPRESTASHOP_LOG_REQUESTS';
    public const KEY_NOTIFY_CUSTOMER_MESSAGE = 'WEBHOOKPRESTASHOP_NOTIFY_CUSTOMER_MESSAGE';
    public const KEY_NOTIFY_CANCELLATIONS = 'WEBHOOKPRESTASHOP_NOTIFY_CANCELLATIONS';
    public const KEY_NOTIFY_RETURNS = 'WEBHOOKPRESTASHOP_NOTIFY_RETURNS';
    public const KEY_CRON_TOKEN = 'WEBHOOKPRESTASHOP_CRON_TOKEN';
    public const KEY_NOTIFY_ORDER_SHIPING = 'WEBHOOKPRESTASHOP_NOTIFY_ORDER_SHIPING';

    public const DEFAULT_TIMEOUT = 5;
    public const DEFAULT_VERIFY_SSL = true;
    public const DEFAULT_ENABLED = true;
    public const DEFAULT_NOTIFY_ORDERS = true;
    public const DEFAULT_NOTIFY_STATUS = true;
    public const DEFAULT_NOTIFY_CUSTOMER_REGISTRATION = true;
    public const DEFAULT_LOG_REQUESTS = true;
    public const DEFAULT_NOTIFY_CUSTOMER_MESSAGE = true;
    public const DEFAULT_NOTIFY_CANCELLATIONS = true;
    public const DEFAULT_NOTIFY_RETURNS = true;
    public const DEFAULT_MAX_ATTEMPTS = 5;
    public const DEFAULT_RETENTION_DAYS = 7;
    public const DEFAULT_NOTIFY_ORDER_SHIPING = true ;

    /**
     * Instala los valores por defecto en la configuración de PrestaShop.
     */
    public static function installDefaults(): bool
    {
        return Configuration::updateValue(self::KEY_ENABLED, '1')
            && Configuration::updateValue(self::KEY_WEBHOOK_URL, '')
            && Configuration::updateValue(self::KEY_SECRET_TOKEN, self::generateRandomToken())
            && Configuration::updateValue(self::KEY_TIMEOUT, (string) self::DEFAULT_TIMEOUT)
            && Configuration::updateValue(self::KEY_VERIFY_SSL, '1')
            && Configuration::updateValue(self::KEY_NOTIFY_ORDERS, '1')
            && Configuration::updateValue(self::KEY_NOTIFY_STATUS_CHANGE, '1')
            && Configuration::updateValue(self::KEY_NOTIFY_CUSTOMER_REGISTRATION, '1')
            && Configuration::updateValue(self::KEY_LOG_REQUESTS, '1')
            && Configuration::updateValue(self::KEY_NOTIFY_CUSTOMER_MESSAGE, '1')
            && Configuration::updateValue(self::KEY_NOTIFY_CANCELLATIONS, '1')
            && Configuration::updateValue(self::KEY_NOTIFY_RETURNS, '1')
            && Configuration::upadteValue(self::KEY_NOTIFY_ORDER_SHIPING, '1')
            && Configuration::updateValue(self::KEY_CRON_TOKEN, self::generateRandomToken(24));
    }

    /**
     * Limpia la configuración al desinstalar.
     */
    public static function uninstall(): bool
    {
        $keys = [
            self::KEY_ENABLED,
            self::KEY_WEBHOOK_URL,
            self::KEY_SECRET_TOKEN,
            self::KEY_TIMEOUT,
            self::KEY_VERIFY_SSL,
            self::KEY_NOTIFY_ORDERS,
            self::KEY_NOTIFY_STATUS_CHANGE,
            self::KEY_NOTIFY_CUSTOMER_REGISTRATION,
            self::KEY_LOG_REQUESTS,
            self::KEY_NOTIFY_CUSTOMER_MESSAGE,
            self::KEY_NOTIFY_CANCELLATIONS,
            self::KEY_NOTIFY_RETURNS,
            self::KEY_CRON_TOKEN,
            self::KEY_NOTIFY_ORDER_SHIPING
        ];

        $res = true;
        foreach ($keys as $key) {
            if (!Configuration::deleteByName($key)) {
                $res = false;
            }
        }

        return $res;
    }

    public static function isEnabled(): bool
    {
        return (bool) Configuration::get(self::KEY_ENABLED);
    }

    public static function getWebhookUrl(): string
    {
        return (string) Configuration::get(self::KEY_WEBHOOK_URL);
    }

    public static function getSecretToken(): string
    {
        return (string) Configuration::get(self::KEY_SECRET_TOKEN);
    }

    public static function getTimeout(): int
    {
        $timeout = (int) Configuration::get(self::KEY_TIMEOUT);

        return $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;
    }

    public static function isVerifySsl(): bool
    {
        $val = Configuration::get(self::KEY_VERIFY_SSL);

        return $val === false ? self::DEFAULT_VERIFY_SSL : (bool) $val;
    }

    public static function shouldNotifyOrders(): bool
    {
        $val = Configuration::get(self::KEY_NOTIFY_ORDERS);

        return $val === false ? self::DEFAULT_NOTIFY_ORDERS : (bool) $val;
    }

    public static function shouldNotifyStatusChange(): bool
    {
        return (bool) Configuration::get(self::KEY_NOTIFY_STATUS_CHANGE);
    }

    public static function shouldNotifyCustomerRegistration(): bool
    {
        $val = Configuration::get(self::KEY_NOTIFY_CUSTOMER_REGISTRATION);

        return $val === false ? self::DEFAULT_NOTIFY_CUSTOMER_REGISTRATION : (bool) $val;
    }

    public static function shouldLogRequests(): bool
    {
        $val = Configuration::get(self::KEY_LOG_REQUESTS);

        return $val === false ? self::DEFAULT_LOG_REQUESTS : (bool) $val;
    }

    // Retorna el valor de las notificaciones de los mensajes
    public static function shouldNotifyCustomerMessage(): bool
    {
        return (bool) Configuration::get(self::KEY_NOTIFY_CUSTOMER_MESSAGE);
    }

    // Retorna el valor de las notificacion de cambio de numero de guia
    public static function shouldNotifyOrderShiping(): bool
    {
        return (bool) Configuration::get(self::KEY_NOTIFY_ORDER_SHIPING);
    }

    public static function shouldNotifyCancellations(): bool
    {
        $val = Configuration::get(self::KEY_NOTIFY_CANCELLATIONS);

        return $val === false ? self::DEFAULT_NOTIFY_CANCELLATIONS : (bool) $val;
    }

    public static function shouldNotifyReturns(): bool
    {
        $val = Configuration::get(self::KEY_NOTIFY_RETURNS);

        return $val === false ? self::DEFAULT_NOTIFY_RETURNS : (bool) $val;
    }

    public static function getCronToken(): string
    {
        $token = trim((string) Configuration::get(self::KEY_CRON_TOKEN));
        if ($token === '') {
            $token = self::generateRandomToken(24);
            Configuration::updateValue(self::KEY_CRON_TOKEN, $token);
        }

        return $token;
    }

    public static function regenerateCronToken(): string
    {
        $token = self::generateRandomToken(24);
        Configuration::updateValue(self::KEY_CRON_TOKEN, $token);

        return $token;
    }

    /**
     * Genera un token secreto criptográficamente seguro por defecto.
     */
    public static function generateRandomToken(int $bytes = 32): string
    {
        try {
            return bin2hex(random_bytes($bytes));
        } catch (Throwable $e) {
            return md5(uniqid((string) mt_rand(), true));
        }
    }
}
