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
use WebhookPrestashop\DTO\OrderPayload;
use WebhookPrestashop\DTO\OrderShipingPayload;
use WebhookPrestashop\HttpClient\WebhookSender;
use WebhookPrestashop\Logger\WebhookLogger;
use Configuration;
use Order;
use OrderCarrier;
use Throwable;

class OrderEventHandler
{
    private WebhookSender $sender;

    public function __construct(?WebhookSender $sender = null)
    {
        $this->sender = $sender ?? new WebhookSender();
    }

    /**
     * Procesa la creación de un nuevo pedido (actionValidateOrder).
     */
    public function handleOrderCreated(array $params): void
    {
        if (!ModuleConfig::isEnabled() || !ModuleConfig::shouldNotifyOrders()) {
            return;
        }

        try {
            $order = $params['order'] ?? null;
            if (!$order instanceof Order || !(int) $order->id) {
                WebhookLogger::warning('Se recibió un evento de nuevo pedido pero sin instancia válida de Order.');

                return;
            }

            $payload = OrderPayload::fromOrder($order, 'order.created');
            $this->sender->send($payload, (int) $order->id);
        } catch (Throwable $e) {
            WebhookLogger::error('Excepción no controlada en handleOrderCreated: ' . $e->getMessage());
        }
    }

    /**
     * Procesa cuando un pedido se le es modificado el número de guía de un pedido en especifico
     */
    public function handelOrderUpdateShiping(array $params): void
    {
        if(!ModuleConfig::isEnabled() || !ModuleConfig::shouldNotifyOrderShiping()) {
            return;
        }

        try {
            $orderCarrier = $params['object'] ?? null;
            if(!$orderCarrier instanceof OrderCarrier ) {
                WebhookLogger::warning('Se recibió un evento de edicion de número de guia sin instancia valida de orderCarrier.');

                return;
            }

            $payload = OrderShipingPayload::fromOrder($orderCarrier, 'order.update_shiping');
            $this->sender->send($payload, (int) $orderCarrier->id_order);
        } catch (Throwable $e){
            WebhookLogger::error('Excepción no controlada en handelOrderUpdateShiping: '. $e->getMessage());
        }
    }

    /**
     * Procesa el cambio de estado de un pedido (actionOrderStatusPostUpdate).
     */
    public function handleOrderStatusUpdated(array $params): void
    {
        if (!ModuleConfig::isEnabled()) {
            return;
        }

        try {
            $idOrder = (int) ($params['id_order'] ?? 0);
            if (!$idOrder) {
                return;
            }

            $order = new Order($idOrder);
            if (!(int) $order->id) {
                return;
            }

            $idCanceledState = (int) Configuration::get('PS_OS_CANCELED');
            $isCancelled = ((int) $order->current_state === $idCanceledState);

            // Si es cancelación y está habilitada la notificación de cancelaciones
            if ($isCancelled && ModuleConfig::shouldNotifyCancellations()) {
                $payload = OrderPayload::fromOrder($order, 'order.cancelled');
                $this->sender->send($payload, (int) $order->id);

                return;
            }

            // Notificación regular de cambio de estado
            if (ModuleConfig::shouldNotifyOrders() && ModuleConfig::shouldNotifyStatusChange()) {
                $payload = OrderPayload::fromOrder($order, 'order.status_updated');
                $this->sender->send($payload, (int) $order->id);
            }
        } catch (Throwable $e) {
            WebhookLogger::error('Excepción no controlada en handleOrderStatusUpdated: ' . $e->getMessage());
        }
    }
}
