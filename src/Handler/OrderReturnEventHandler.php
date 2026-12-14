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
use WebhookPrestashop\DTO\OrderReturnPayload;
use WebhookPrestashop\HttpClient\WebhookSender;
use WebhookPrestashop\Logger\WebhookLogger;
use OrderReturn;
use Throwable;
use Validate;

class OrderReturnEventHandler
{
    private WebhookSender $sender;

    public function __construct(?WebhookSender $sender = null)
    {
        $this->sender = $sender ?? new WebhookSender();
    }

    /**
     * Procesa la solicitud o registro de una devolución de pedido (actionOrderReturn / actionObjectOrderReturnAddAfter).
     */
    public function handleOrderReturn(array $params): void
    {
        if (!ModuleConfig::isEnabled() || !ModuleConfig::shouldNotifyReturns()) {
            return;
        }

        try {
            /** @var OrderReturn|null $orderReturn */
            $orderReturn = $params['orderReturn'] ?? $params['object'] ?? null;
            if (!$orderReturn instanceof OrderReturn || !(int) $orderReturn->id) {
                WebhookLogger::warning('Se recibió un evento de devolución pero sin instancia válida de OrderReturn.');

                return;
            }

            if (!Validate::isLoadedObject($orderReturn)) {
                return;
            }

            $payload = OrderReturnPayload::fromOrderReturn($orderReturn, 'order_return.created');
            $this->sender->send($payload, (int) $orderReturn->id);
        } catch (Throwable $e) {
            WebhookLogger::error('Excepción no controlada en handleOrderReturn: ' . $e->getMessage());
        }
    }
}
