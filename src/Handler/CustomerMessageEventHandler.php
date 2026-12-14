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

namespace WebhookPrestashop\Handler;

if (!defined('_PS_VERSION_')) {
    exit;
}

use WebhookPrestashop\Config\ModuleConfig;
use WebhookPrestashop\DTO\CustomerMessagePayload;
use WebhookPrestashop\HttpClient\WebhookSender;
use WebhookPrestashop\Logger\WebhookLogger;
use CustomerMessage;
use CustomerThread;
use Throwable;
use Validate;

class CustomerMessageEventHandler 
{
    private WebhookSender $sender;

    public function __construct(?WebhookSender $sender = null)
    {
        $this->sender = $sender ?? new WebhookSender();
    }

    public function handleCustomerMessageCreated(array $params): void
    {
        if (!ModuleConfig::isEnabled() || !ModuleConfig::shouldNotifyCustomerMessage()) {
            return;
        }

        try {
            $customerMessage = $params['object'] ?? null;
            if (!$customerMessage instanceof CustomerMessage || !(int) $customerMessage->id) {
                WebhookLogger::warning('Se recibio un evento de mensaje de cliente pero sin instalcia valida de CustomerMessage.');

                return;
            }

            // VALIDACIÓN CLAVE: Si tiene id_employee > 0, lo escribió un empleado en el Back Office. Lo ignoramos.
            if ((int) $customerMessage->id_employee > 0) {
                return;
            }

            // Validación adicional: Asegurar que el hilo del cliente exista y tenga un cliente asociado
            $customerThread = new CustomerThread((int) $customerMessage->id_customer_thread);
            if (!Validate::isLoadedObject($customerThread) || !(int) $customerThread->id_customer) {
                WebhookLogger::warning('El mensaje de cliente no está asociado a un CustomerThread válido.');

                return;
            }

            $payload = CustomerMessagePayload::fromCustomerMessagePayload($customerMessage, 'customerMessage.created');
            $this->sender->send($payload, (int) $customerMessage->id);
        } catch (Throwable $e) {
            WebhookLogger::error('Excepcion no controlada en handleCustomerMessageCreated: ' . $e->getMessage());
        }
    }
}
