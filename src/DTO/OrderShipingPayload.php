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

namespace WebhookPrestashop\DTO;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Address;
use Carrier;
use Configuration;
use Country;
use Order;
use OrderState;
use Shop;
use State;
use Throwable;
use OrderCarrier;

class  OrderShipingPayload implements PayloadInterface
{
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }


    public static function fromOrder(OrderCarrier $orderCarrier, string $eventName = 'order.update_shiping'): self
    {
        try{

        //Obtencion dela informacion de la orden
        $order  = new Order((int) $orderCarrier->id_order);
        $idLang = (int) ($order->id_lang ?: (Configuration::get('PS_LANG_DEFAULT') ?: 1));

        // Estado del pedido
        $orderState = new OrderState((int) $order->current_state, (int) $idLang);
        $statusName = is_array($orderState->name)
            ? ($orderState->name[$idLang] ?? reset($orderState->name))
            : $orderState->name;

        // Transportista
        $carrier = new Carrier((int) $orderCarrier->id_carrier, (int) $idLang);

        // Tienda
        $idShop = (int) ($order->id_shop ?: (Configuration::get('PS_SHOP_DEFAULT') ?: 1));
        $shop = new Shop($idShop);
        $shopUrl = (string) $shop->getBaseURL(true);
        $shopName = (string) $shop->name;

        $data = [
            'event' => $eventName,
            'event_id' => self::generateUuidV4(),
            'timestamp' => date('c'),
            'shop' => [
                'id' => $idShop,
                'name' => $shopName,
                'url' => $shopUrl,
            ],
            'order' => [
                'id' => (int) $order->id,
                'reference' => (string) $order->reference,
                'status' => [
                    'id' => (int) $order->current_state,
                    'name' => (string) $statusName,
                ],
                'tracking_number' => $orderCarrier->tracking_number ?? ""
            ],
            'carrier' => [
                'id' => (int) $carrier->id,
                'name' => (string) $carrier->name,
            ],

        ];

        return new self($data);
        } catch (Throwable $e) {
            throw new \Exception('',0, $e);
        }

    }

    public static function createTestPayload(string $eventName = 'order.update_shiping'): self
    {
        $idShop = (int) (Configuration::get('PS_SHOP_DEFAULT') ?: 1);
        $shopName = (string) (Configuration::get('PS_SHOP_NAME') ?: 'PrestaShop');
        $shopUrl = 'https://example.com/';

        try {
            $shop = new Shop($idShop);
            if (!empty($shop->name)) {
                $shopName = (string) $shop->name;
            }
            $baseUrl = (string) $shop->getBaseURL(true);
            if (!empty($baseUrl)) {
                $shopUrl = $baseUrl;
            }
        } catch (Throwable) {
            // Fallback seguro a datos mock sin consultar entidades
        }
        $data = [
            'event' => $eventName,
            'event_id' => self::generateUuidV4(),
            'timestamp' => date('c'),
            'shop' => [
                'id' => $idShop,
                'name' => $shopName,
                'url' => $shopUrl,
            ],
            'order' => [
                'id' => 99999,
                'reference' => 'TEST-ORDER-001',
                'status' => [
                    'id' => 3,
                    'name' => 'Enviado (Test)',
                ],
                'tracking_number' => 'AAAB788234-D'
            ],
            'carrier' => [
                'id' => 1,
                'name' => 'Transportista Test',
            ]
        ];

        return new self($data);
    }

    public function toArray(): array
    {
        return $this->data;
    }

    public function toJson(): string
    {
        $json = json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json !== false ? $json : '{}';
    }

    public function getEventName(): string
    {
        return (string) ($this->data['event'] ?? 'order.update_shiping');
    }

    public function getEventId(): string
    {
        return (string) ($this->data['event_id'] ?? '');
    }


    private static function generateUuidV4(): string
    {
        try {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

            return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        } catch (Throwable $e) {
            return sprintf(
                '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                mt_rand(0, 0xFFFF),
                mt_rand(0, 0xFFFF),
                mt_rand(0, 0xFFFF),
                mt_rand(0, 0x0FFF) | 0x4000,
                mt_rand(0, 0x3FFF) | 0x8000,
                mt_rand(0, 0xFFFF),
                mt_rand(0, 0xFFFF),
                mt_rand(0, 0xFFFF)
            );
        }
    }
}
