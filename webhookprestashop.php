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

if (!defined('_PS_VERSION_')) {
    exit;
}

// Autoloader fallback para el namespace WebhookPrestashop\
spl_autoload_register(static function (string $class): void {
    $prefix = 'WebhookPrestashop\\';
    if (str_starts_with($class, $prefix)) {
        $relativeClass = substr($class, strlen($prefix));
        $file = __DIR__ . '/src/' . str_replace('\\', '/', $relativeClass) . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }
});

use PrestaShopLogger;

use WebhookPrestashop\Config\ModuleConfig;
use WebhookPrestashop\Database\SchemaInstaller;
use WebhookPrestashop\Enum\TipoPruebas;
use WebhookPrestashop\Handler\CustomerEventHandler;
use WebhookPrestashop\Handler\CustomerMessageEventHandler;
use WebhookPrestashop\Handler\OrderEventHandler;
use WebhookPrestashop\Handler\OrderReturnEventHandler;
use WebhookPrestashop\HttpClient\WebhookSender;
use WebhookPrestashop\Repository\WebhookEventRepository;
use WebhookPrestashop\Service\WebhookQueueProcessor;

class WebhookPrestashop extends Module
{
    public function __construct()
    {
        $this->name = 'webhookprestashop';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Luis Eduardo Alvarado Martínez';
        $this->need_instance = 0;
        $this->bootstrap = true;

        // Compatible con PrestaShop 9.0 en adelante
        $this->ps_versions_compliancy = [
            'min' => '9.0.0',
            'max' => '9.9.9',
        ];

        parent::__construct();

        $this->displayName = $this->l('Webhook PrestaShop');
        $this->description = $this->l('Send notifications via Webhook to third-party platforms when an order is created or updated.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall Webhook PrestaShop? The webhook configuration will be lost.');
    }

    public function install(): bool
    {
        return parent::install()
            && $this->registerHook('actionValidateOrder')
            && $this->registerHook('actionOrderStatusPostUpdate')
            && $this->registerHook('actionCustomerAccountAdd')
            && $this->registerHook('actionObjectCustomerMessageAddAfter')
            && $this->registerHook('actionOrderReturn')
            && $this->registerHook('actionObjectOrderCarrierUpdateAfter') //Falta por interoducir el evento
            && ModuleConfig::installDefaults()
            && SchemaInstaller::install();
    }

    public function uninstall(): bool
    {
        return SchemaInstaller::uninstall() && ModuleConfig::uninstall() && parent::uninstall();
    }

    /**
     * Interfaz de configuración del módulo en el Backoffice.
     */
    public function getContent(): string
    {
        SchemaInstaller::ensureExists();
        (new WebhookEventRepository())->purgeOlderThanDays(ModuleConfig::DEFAULT_RETENTION_DAYS);

        $output = '';

        // Procesar guardado de configuración
        if (Tools::isSubmit('submitWebhookPrestashopConfig')) {
            $output .= $this->processConfiguration();
        }

        // Procesar pruebas de webhook
        if (Tools::isSubmit('submitWebhookPrestashopTest')) {
            $output .= $this->processTestWebhook(TipoPruebas::PEDIDO_NUEVO);
        }

        if (Tools::isSubmit('submitWebhookPrestashopTestNotifyPedidoModificado')) {
            $output .= $this->processTestWebhook(TipoPruebas::PEDIDO_MODIFICADO);
        }

        if (Tools::isSubmit('submitWebhookPrestashopTestNewClient')) {
            $output .= $this->processTestWebhook(TipoPruebas::CLIENTE_NUEVO);
        }

        if (Tools::isSubmit('submitWebhookPrestashopTestNewClientMessage')) {
            $output .= $this->processTestWebhook(TipoPruebas::MENSAJE_CLIENTE);
        }

        if (Tools::isSubmit('submitWebhookPrestashopTestOrderCancelled')) {
            $output .= $this->processTestWebhook(TipoPruebas::PEDIDO_CANCELADO);
        }

        if (Tools::isSubmit('submitWebhookPrestashopTestOrderReturn')) {
            $output .= $this->processTestWebhook(TipoPruebas::DEVOLUCION_PEDIDO);
        }
        if (Tools::isSubmit('submitWebhookPrestashopTestOrderUpdateShiping')) {
            $output .= $this->processTestWebhook(TipoPruebas::PEDIDO_CAMBIO_NUMERO_ENVIO);
        }


        // Petición AJAX del Backoffice para procesar reintentos por lotes sin saturar al receptor
        if ((string) Tools::getValue('webhook_ajax_retry', '') === '1') {
            $this->handleAjaxRetryBatch();
        }

        // Procesar acciones sobre la cola de eventos
        if (Tools::isSubmit('submitWebhookPrestashopProcessQueue')) {
            $output .= $this->processQueueBatchAction();
        }

        if (Tools::isSubmit('submitWebhookPrestashopRetryFailed')) {
            $output .= $this->processRetryAllFailedAction();
        }

        if (Tools::isSubmit('submitWebhookPrestashopRetrySelected')) {
            $output .= $this->processRetrySelectedEventsAction();
        }

        if (Tools::isSubmit('submitWebhookPrestashopRetryEvent')) {
            $allowSent = (string) Tools::getValue('webhook_allow_sent', '0') === '1';
            $output .= $this->processRetrySingleEventAction(
                (int) Tools::getValue('submitWebhookPrestashopRetryEvent'),
                $allowSent
            );
        }

        if (Tools::isSubmit('submitWebhookPrestashopRegenerateCronToken')) {
            ModuleConfig::regenerateCronToken();
            $output .= $this->displayConfirmation($this->l('Token del Cron regenerado correctamente. Actualiza tu crontab con la nueva URL.'));
        }

        $activeTab = $this->resolveActiveTab();

        return $output . $this->renderTabbedInterface($activeTab);
    }

    /**
     * Hook disparado inmediatamente tras crearse y validarse un pedido.
     */
    public function hookActionValidateOrder(array $params): void
    {
        $handler = new OrderEventHandler();
        $handler->handleOrderCreated($params);
    }

    /**
     * Hook disparado para cuando cambia el número de guia de un pedido         ---         PENDIENTE ESTA ACCION
     */

    public function hookActionObjectOrderCarrierUpdateAfter(array $params): void
    {

        try {

            $handler = new OrderEventHandler();
            $handler->handelOrderUpdateShiping($params);
        } catch (\Throwable $e) {
            PrestaShopLogger::addLog('Error Webhook ' . ' - ' . $e->getMessage(), 3,
             null, 'Order',$params['object']->id_order, true);

        }
    }


    // Hook para notificacion de mensajes enviados por parte del usuario
    public function hookActionObjectCustomerMessageAddAfter(array $params): void
    {
        $handler = new CustomerMessageEventHandler();
        $handler->handleCustomerMessageCreated($params);
    }

    /**
     * Hook disparado cuando cambia el estado de un pedido.
     */
    public function hookActionOrderStatusPostUpdate(array $params): void
    {
        $handler = new OrderEventHandler();
        $handler->handleOrderStatusUpdated($params);
    }

    /**
     * Hook disparado inmediatamente tras registrarse un cliente.
     */
    public function hookActionCustomerAccountAdd(array $params): void
    {
        $handler = new CustomerEventHandler();
        $handler->handleCustomerCreated($params);
    }

    /**
     * Hook disparado al solicitar una devolución de pedido desde la cuenta de cliente.
     * Se ejecuta en PrestaShop después de persistir los artículos devueltos (addReturnDetail).
     */
    public function hookActionOrderReturn(array $params): void
    {
        $handler = new OrderReturnEventHandler();
        $handler->handleOrderReturn($params);
    }

    private function processConfiguration(): string
    {
        $url = trim((string) Tools::getValue(ModuleConfig::KEY_WEBHOOK_URL));
        $enabled = (bool) Tools::getValue(ModuleConfig::KEY_ENABLED);
        $secret = trim((string) Tools::getValue(ModuleConfig::KEY_SECRET_TOKEN));
        $timeout = (int) Tools::getValue(ModuleConfig::KEY_TIMEOUT);
        $verifySsl = (bool) Tools::getValue(ModuleConfig::KEY_VERIFY_SSL);
        $notifyOrders = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_ORDERS);
        $notifyStatus = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_STATUS_CHANGE);
        $notifyCustomer = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_CUSTOMER_REGISTRATION);
        $notifyCustomerMessage  = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_CUSTOMER_MESSAGE);
        $notifyCancellations = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_CANCELLATIONS);
        $notifyReturns = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_RETURNS);
        $notifyOrderShiping = (bool) Tools::getValue(ModuleConfig::KEY_NOTIFY_ORDER_SHIPING);
        $logRequests = (bool) Tools::getValue(ModuleConfig::KEY_LOG_REQUESTS);

        if ($enabled && (empty($url) || !filter_var($url, FILTER_VALIDATE_URL))) {
            return $this->displayError($this->l('Debes ingresar una URL válida para el Webhook si el módulo está habilitado.'));
        }

        if ($timeout < 1 || $timeout > 30) {
            return $this->displayError($this->l('El tiempo de espera (timeout) debe estar entre 1 y 30 segundos.'));
        }

        Configuration::updateValue(ModuleConfig::KEY_ENABLED, $enabled ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_WEBHOOK_URL, $url);
        Configuration::updateValue(ModuleConfig::KEY_SECRET_TOKEN, $secret);
        Configuration::updateValue(ModuleConfig::KEY_TIMEOUT, (string) $timeout);
        Configuration::updateValue(ModuleConfig::KEY_VERIFY_SSL, $verifySsl ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_NOTIFY_ORDERS, $notifyOrders ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_NOTIFY_STATUS_CHANGE, $notifyStatus ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_NOTIFY_CUSTOMER_REGISTRATION, $notifyCustomer ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_LOG_REQUESTS, $logRequests ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_NOTIFY_CUSTOMER_MESSAGE, $notifyCustomerMessage ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_NOTIFY_CANCELLATIONS, $notifyCancellations ? '1' : '0');
        Configuration::updateValue(ModuleConfig::KEY_NOTIFY_RETURNS, $notifyReturns ? '1' : '0');
        COnfiguration::updateValue(ModuleConfig::KEY_NOTIFY_ORDER_SHIPING, $notifyOrderShiping ? '1' : '0');

        return $this->displayConfirmation($this->l('Configuración guardada correctamente.'));
    }

    private function processTestWebhook(TipoPruebas $tipoPrueba): string
    {
        $sender = new WebhookSender();
        $result = $sender->sendTest($tipoPrueba);

        if ($result['success']) {
            return $this->displayConfirmation(
                sprintf(
                    $this->l('¡Prueba exitosa [%s]! El webhook respondió HTTP %d en %s ms.'),
                    $tipoPrueba->label(),
                    $result['http_code'],
                    $result['duration_ms']
                )
            );
        }

        return $this->displayError(
            sprintf(
                $this->l('Error en la prueba del webhook [%s]. Código HTTP: %d | Error: %s | Tiempo: %s ms'),
                $tipoPrueba->label(),
                $result['http_code'],
                $result['error'] ?? 'Sin respuesta',
                $result['duration_ms']
            )
        );
    }

    private function renderConfigurationForm(): string
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') ? Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG') : 0;
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitWebhookPrestashopConfig';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->fields_value = [
            ModuleConfig::KEY_ENABLED => Configuration::get(ModuleConfig::KEY_ENABLED),
            ModuleConfig::KEY_WEBHOOK_URL => Configuration::get(ModuleConfig::KEY_WEBHOOK_URL),
            ModuleConfig::KEY_SECRET_TOKEN => Configuration::get(ModuleConfig::KEY_SECRET_TOKEN),
            ModuleConfig::KEY_TIMEOUT => Configuration::get(ModuleConfig::KEY_TIMEOUT) ?: ModuleConfig::DEFAULT_TIMEOUT,
            ModuleConfig::KEY_VERIFY_SSL => Configuration::get(ModuleConfig::KEY_VERIFY_SSL),
            ModuleConfig::KEY_NOTIFY_ORDERS => Configuration::get(ModuleConfig::KEY_NOTIFY_ORDERS),
            ModuleConfig::KEY_NOTIFY_STATUS_CHANGE => Configuration::get(ModuleConfig::KEY_NOTIFY_STATUS_CHANGE),
            ModuleConfig::KEY_NOTIFY_CUSTOMER_REGISTRATION => Configuration::get(ModuleConfig::KEY_NOTIFY_CUSTOMER_REGISTRATION),
            ModuleConfig::KEY_NOTIFY_CUSTOMER_MESSAGE => Configuration::get(ModuleConfig::KEY_NOTIFY_CUSTOMER_MESSAGE),
            ModuleConfig::KEY_NOTIFY_CANCELLATIONS => Configuration::get(ModuleConfig::KEY_NOTIFY_CANCELLATIONS),
            ModuleConfig::KEY_NOTIFY_RETURNS => Configuration::get(ModuleConfig::KEY_NOTIFY_RETURNS),
            ModuleConfig::KEY_NOTIFY_ORDER_SHIPING => Configuration::get(ModuleConfig::KEY_NOTIFY_ORDER_SHIPING),

            ModuleConfig::KEY_LOG_REQUESTS => Configuration::get(ModuleConfig::KEY_LOG_REQUESTS),
        ];

        $fieldsForm = [
            'form' => [
                'legend' => [
                    'title' => $this->l('Configuración de Webhook'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Habilitar Webhook'),
                        'name' => ModuleConfig::KEY_ENABLED,
                        'is_bool' => true,
                        'desc' => $this->l('Activa o desactiva el envío de eventos de pedidos.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => 1,
                                'label' => $this->l('Sí'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => 0,
                                'label' => $this->l('No'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('URL del Webhook de destino'),
                        'name' => ModuleConfig::KEY_WEBHOOK_URL,
                        'size' => 60,
                        'required' => true,
                        'desc' => $this->l('URL completa (ej. https://api.tercero.com/webhooks/orders) que recibirá las peticiones POST en JSON.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Token / Clave Secreta'),
                        'name' => ModuleConfig::KEY_SECRET_TOKEN,
                        'size' => 60,
                        'desc' => $this->l('Se enviará en la cabecera Authorization (Bearer <token>) y en la firma HMAC-SHA256 (X-Webhook-Signature) para que el receptor verifique la autenticidad.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Tiempo de espera (Timeout en segundos)'),
                        'name' => ModuleConfig::KEY_TIMEOUT,
                        'size' => 10,
                        'desc' => $this->l('Tiempo máximo que PrestaShop esperará respuesta del servidor externo. Recomendado: 3 a 5 segundos para no ralentizar el checkout.'),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Verificar certificado SSL'),
                        'name' => ModuleConfig::KEY_VERIFY_SSL,
                        'is_bool' => true,
                        'desc' => $this->l('Mantener activado en entornos de producción por seguridad.'),
                        'values' => [
                            ['id' => 'ssl_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'ssl_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar pedidos / órdenes'),
                        'name' => ModuleConfig::KEY_NOTIFY_ORDERS,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa, enviará una notificación (order.created) cuando un cliente confirme un pedido.'),
                        'values' => [
                            ['id' => 'orders_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'orders_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar también cambios de estado'),
                        'name' => ModuleConfig::KEY_NOTIFY_STATUS_CHANGE,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa y las notificaciones de pedidos están habilitadas, también enviará una notificación (order.status_updated) cuando cambie el estado del pedido.'),
                        'values' => [
                            ['id' => 'status_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'status_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar registro de nuevos clientes'),
                        'name' => ModuleConfig::KEY_NOTIFY_CUSTOMER_REGISTRATION,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa, enviará una notificación (customer.created) cada vez que un cliente se registre en la tienda.'),
                        'values' => [
                            ['id' => 'cust_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'cust_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    // Añadimos la opcion para notificar referente a los mensajes
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar mensajes recibidos por clientes'),
                        'name' => ModuleConfig::KEY_NOTIFY_CUSTOMER_MESSAGE,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa, enviará una notificacion cada vez que el cliente envie un mensaje directo referente a un pedido'),
                        'values' => [
                            ['id' => 'cust_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'cust_off', 'value' =>  0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar cancelaciones de pedidos'),
                        'name' => ModuleConfig::KEY_NOTIFY_CANCELLATIONS,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa, enviará una notificación (order.cancelled) cuando un pedido pase al estado Cancelado.'),
                        'values' => [
                            ['id' => 'cancel_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'cancel_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar devoluciones de pedidos'),
                        'name' => ModuleConfig::KEY_NOTIFY_RETURNS,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa, enviará una notificación (order_return.created) cuando un cliente solicite una devolución de mercancía.'),
                        'values' => [
                            ['id' => 'return_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'return_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Notificar actualizacion de número de guía'),
                        'name' => ModuleConfig::KEY_NOTIFY_ORDER_SHIPING,
                        'is_bool' => true,
                        'desc' => $this->l('Si se activa, enviará una notificación (order.update_shiping) cuando se actualice el dato del numero de envio de una orden es epecifico.'),
                        'values' => [
                            ['id' => 'return_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'return_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Registrar logs en PrestaShop'),
                        'name' => ModuleConfig::KEY_LOG_REQUESTS,
                        'is_bool' => true,
                        'desc' => $this->l('Guarda registros de los envíos en Parámetros Avanzados > Registros / Logs.'),
                        'values' => [
                            ['id' => 'log_on', 'value' => 1, 'label' => $this->l('Sí')],
                            ['id' => 'log_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ]
                ],
                'submit' => [
                    'title' => $this->l('Guardar configuración'),
                    'class' => 'btn btn-primary pull-right',
                ],
            ],
        ];

        $formHtml = $helper->generateForm([$fieldsForm]);
        $dropdownHtml = $this->renderTestDropdownHtml();

        if (str_contains($formHtml, '<div class="panel-footer">')) {
            return str_replace('<div class="panel-footer">', '<div class="panel-footer">' . $dropdownHtml, $formHtml);
        }

        return $formHtml . $dropdownHtml;
    }

    private function renderTestDropdownHtml(): string
    {
        return '
        <div class="btn-group dropup pull-left webhook-test-dropdown" style="margin-right: 10px;">
            <button type="button" class="btn btn-info dropdown-toggle" data-toggle="dropdown" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false" style="padding: 6px 14px;">
                <i class="process-icon-refresh icon-refresh"></i> 
                <span>' . $this->l('Probar Webhook') . '</span> 
                <span class="caret" style="margin-left: 5px;"></span>
            </button>
            <ul class="dropdown-menu" style="min-width: 300px; padding: 6px 0; margin-bottom: 5px; box-shadow: 0 4px 12px rgba(0,0,0,0.15); border-radius: 4px;">
                <li class="dropdown-header" style="padding: 6px 15px; font-weight: bold; color: #7a878e; text-transform: uppercase; font-size: 11px;">' . $this->l('Selecciona la prueba a ejecutar') . '</li>
                <li class="divider" style="margin: 4px 0;"></li>
                <li>
                    <button type="submit" name="submitWebhookPrestashopTest" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-shopping-cart" style="margin-right: 8px; color: #25b9d7;"></i> ' . $this->l('Notificar Nuevo Pedido') . ' <small class="text-muted" style="color: #999;">(order.created)</small>
                    </button>
                </li>
                <li>
                    <button type="submit" name="submitWebhookPrestashopTestNotifyPedidoModificado" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-refresh" style="margin-right: 8px; color: #fbbb22;"></i> ' . $this->l('Notificar Modificación Pedido') . ' <small class="text-muted" style="color: #999;">(order.status_updated)</small>
                    </button>
                </li>
                <li>
                    <button type="submit" name="submitWebhookPrestashopTestNewClient" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-user" style="margin-right: 8px; color: #72c279;"></i> ' . $this->l('Notificar Nuevo Cliente') . ' <small class="text-muted" style="color: #999;">(customer.created)</small>
                    </button>
                </li>
                <li>
                    <button type="submit" name="submitWebhookPrestashopTestNewClientMessage" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-envelope" style="margin-right: 8px; color: #8a6d3b;"></i> ' . $this->l('Notificar Mensaje Cliente') . ' <small class="text-muted" style="color: #999;">(customerMessage.created)</small>
                    </button>
                </li>
                <li>
                    <button type="submit" name="submitWebhookPrestashopTestOrderCancelled" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-ban" style="margin-right: 8px; color: #d9534f;"></i> ' . $this->l('Notificar Cancelación Pedido') . ' <small class="text-muted" style="color: #999;">(order.cancelled)</small>
                    </button>
                </li>
                <li>
                    <button type="submit" name="submitWebhookPrestashopTestOrderReturn" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-reply" style="margin-right: 8px; color: #e08f95;"></i> ' . $this->l('Notificar Devolución Pedido') . ' <small class="text-muted" style="color: #999;">(order_return.created)</small>
                    </button>
                </li>
                 <li>
                    <button type="submit" name="submitWebhookPrestashopTestOrderUpdateShiping" class="btn btn-link btn-block" style="text-align: left; width: 100%; color: #363a41; text-decoration: none; padding: 8px 16px; border: none; background: transparent; cursor: pointer;">
                        <i class="icon-truck" style="margin-right: 8px; color: #e08f95;"></i> ' . $this->l('Notificar Cambio Número Guía') . ' <small class="text-muted" style="color: #999;">(order.update_shiping)</small>
                    </button>
                </li>
            </ul>
        </div>
        <style>
            .webhook-test-dropdown .dropdown-menu > li > button:hover,
            .webhook-test-dropdown .dropdown-menu > li > button:focus {
                background-color: #f5f5f5 !important;
                color: #25b9d7 !important;
                text-decoration: none !important;
            }
            .panel-footer {
                overflow: visible !important;
            }
        </style>
        <script>
            (function() {
                function initWebhookDropdown() {
                    var btn = document.querySelector(".webhook-test-dropdown .dropdown-toggle");
                    var menu = document.querySelector(".webhook-test-dropdown .dropdown-menu");
                    if (!btn || !menu) return;
                    btn.addEventListener("click", function(e) {
                        e.preventDefault();
                        e.stopPropagation();
                        var isOpen = menu.style.display === "block";
                        menu.style.display = isOpen ? "none" : "block";
                    });
                    document.addEventListener("click", function() {
                        if (menu) menu.style.display = "none";
                    });
                }
                if (document.readyState === "loading") {
                    document.addEventListener("DOMContentLoaded", initWebhookDropdown);
                } else {
                    initWebhookDropdown();
                }
            })();
        </script>';
    }

    private function processQueueBatchAction(): string
    {
        $stats = (new WebhookQueueProcessor())->processBatch(20);

        return $this->displayConfirmation(
            sprintf(
                $this->l('Cola procesada. Procesados: %d | Enviados: %d | Reprogramados: %d | Fallidos: %d | Rescatados: %d'),
                $stats['processed'],
                $stats['sent'],
                $stats['retried'],
                $stats['failed'],
                $stats['rescued']
            )
        );
    }

    private function processRetryAllFailedAction(): string
    {
        $failedIds = (new WebhookEventRepository())->getFailedEventIds();
        if (empty($failedIds)) {
            return $this->displayConfirmation($this->l('No hay eventos fallidos para reintentar.'));
        }

        $batchSize = $this->resolveBatchSize();
        $stats = (new WebhookQueueProcessor())->retrySelectedEvents(
            $failedIds,
            false,
            $batchSize,
            $this->getAdminActorLabel()
        );
        $remaining = count($stats['deferred_ids']);

        $message = sprintf(
            $this->l('Lote de eventos fallidos procesado (máx. %d por lote). Procesados: %d | Enviados: %d | Reprogramados: %d | Fallidos: %d | Omitidos: %d'),
            $batchSize,
            $stats['processed'],
            $stats['sent'],
            $stats['retried'],
            $stats['failed'],
            $stats['skipped']
        );

        if ($remaining > 0) {
            $message .= ' | ' . sprintf(
                $this->l('Quedan %d eventos fallidos pendientes para el siguiente lote.'),
                $remaining
            );
        }

        return $this->displayConfirmation($message);
    }

    private function processRetrySelectedEventsAction(): string
    {
        $rawIds = Tools::getValue('webhook_event_ids', []);
        if (!is_array($rawIds)) {
            $rawIds = explode(',', (string) $rawIds);
        }

        $eventIds = $this->normalizeEventIds($rawIds);
        if (empty($eventIds)) {
            return $this->displayError($this->l('Debes seleccionar al menos un evento para reintentar.'));
        }

        $allowSent = (string) Tools::getValue('webhook_allow_sent', '0') === '1';
        $batchSize = $this->resolveBatchSize();
        $stats = (new WebhookQueueProcessor())->retrySelectedEvents(
            $eventIds,
            $allowSent,
            $batchSize,
            $this->getAdminActorLabel()
        );
        $remaining = count($stats['deferred_ids']);

        $message = sprintf(
            $this->l('Reintento de eventos seleccionados (lote de %d). Procesados: %d | Enviados: %d | Reprogramados: %d | Fallidos: %d | Omitidos: %d'),
            $batchSize,
            $stats['processed'],
            $stats['sent'],
            $stats['retried'],
            $stats['failed'],
            $stats['skipped']
        );

        if ($remaining > 0) {
            $message .= ' | ' . sprintf(
                $this->l('Restan %d eventos seleccionados sin procesar para evitar saturar al receptor.'),
                $remaining
            );
        }

        return $this->displayConfirmation($message);
    }

    private function processRetrySingleEventAction(int $idWebhookEvent, bool $allowSent = false): string
    {
        if ($idWebhookEvent <= 0) {
            return $this->displayError($this->l('Identificador de evento inválido.'));
        }

        $result = (new WebhookQueueProcessor())->retryEventNow(
            $idWebhookEvent,
            $allowSent,
            $this->getAdminActorLabel()
        );
        if (!$result['claimed']) {
            return $this->displayError(
                sprintf(
                    $this->l('No se pudo reintentar el evento #%d: %s'),
                    $idWebhookEvent,
                    $result['error'] ?? $this->l('puede estar enviándose o no disponible.')
                )
            );
        }

        $wasSent = ($result['previous_status'] === WebhookEventRepository::STATUS_SENT);
        if ($result['success']) {
            $template = $wasSent
                ? $this->l('Evento #%d reenviado manualmente con éxito (HTTP %d en %s ms).')
                : $this->l('Evento #%d reintentado con éxito (HTTP %d en %s ms).');

            return $this->displayConfirmation(
                sprintf(
                    $template,
                    $idWebhookEvent,
                    $result['http_code'],
                    $result['duration_ms']
                )
            );
        }

        return $this->displayError(
            sprintf(
                $this->l('El reintento del evento #%d falló (HTTP %d): %s'),
                $idWebhookEvent,
                $result['http_code'],
                $result['error'] ?? 'Sin respuesta'
            )
        );
    }

    private function handleAjaxRetryBatch(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            $this->sendAdminJsonResponse(405, [
                'success' => false,
                'error' => 'Método no permitido. Usa POST.',
            ]);
        }

        if (!isset($this->context->employee) || (int) $this->context->employee->id <= 0) {
            $this->sendAdminJsonResponse(403, [
                'success' => false,
                'error' => 'Acceso denegado: sesión de administrador requerida.',
            ]);
        }

        $action = trim((string) Tools::getValue('webhook_action', 'process_batch'));
        if ($action === 'list_failed') {
            $failedIds = (new WebhookEventRepository())->getFailedEventIds();
            $this->sendAdminJsonResponse(200, [
                'success' => true,
                'ids' => $failedIds,
                'total' => count($failedIds),
            ]);
        }

        $rawIds = Tools::getValue('webhook_event_ids', []);
        if (!is_array($rawIds)) {
            $rawIds = explode(',', (string) $rawIds);
        }

        $eventIds = $this->normalizeEventIds($rawIds);
        if (empty($eventIds)) {
            $this->sendAdminJsonResponse(400, [
                'success' => false,
                'error' => 'No se recibieron eventos válidos para procesar.',
            ]);
        }

        $allowSent = (string) Tools::getValue('webhook_allow_sent', '0') === '1';
        $batchSize = $this->resolveBatchSize();
        $stats = (new WebhookQueueProcessor())->retrySelectedEvents(
            $eventIds,
            $allowSent,
            $batchSize,
            $this->getAdminActorLabel()
        );

        $this->sendAdminJsonResponse(200, [
            'success' => true,
            'batch_size' => $batchSize,
            'stats' => $stats,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendAdminJsonResponse(int $statusCode, array $payload): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo $json !== false ? $json : '{}';
        exit;
    }

    private function resolveBatchSize(): int
    {
        $batchSize = (int) Tools::getValue('webhook_batch_size', 10);

        return min(50, max(1, $batchSize));
    }

    /**
     * @param array<int|string, mixed> $rawIds
     *
     * @return int[]
     */
    private function normalizeEventIds(array $rawIds): array
    {
        $clean = [];
        foreach ($rawIds as $id) {
            $intId = (int) trim((string) $id);
            if ($intId > 0) {
                $clean[$intId] = $intId;
            }
        }

        return array_values($clean);
    }

    private function getAdminActorLabel(): string
    {
        if (isset($this->context->employee) && (int) $this->context->employee->id > 0) {
            $fullName = trim((string) $this->context->employee->firstname . ' ' . (string) $this->context->employee->lastname);

            return $fullName !== ''
                ? sprintf('admin #%d (%s)', (int) $this->context->employee->id, $fullName)
                : sprintf('admin #%d', (int) $this->context->employee->id);
        }

        return 'Backoffice';
    }

    private function resolveActiveTab(): string
    {
        $isEventsAction = Tools::isSubmit('submitWebhookPrestashopProcessQueue')
            || Tools::isSubmit('submitWebhookPrestashopRetryFailed')
            || Tools::isSubmit('submitWebhookPrestashopRetrySelected')
            || Tools::isSubmit('submitWebhookPrestashopRetryEvent')
            || Tools::isSubmit('submitWebhookPrestashopRegenerateCronToken')
            || (string) Tools::getValue('webhook_tab', '') === 'events'
            || (string) Tools::getValue('webhook_status', '') !== ''
            || (string) Tools::getValue('webhook_page', '') !== '';

        return $isEventsAction ? 'events' : 'config';
    }

    private function renderTabbedInterface(string $activeTab): string
    {
        $counts = (new WebhookEventRepository())->getStatusCounts();
        $isConfigActive = ($activeTab === 'config');
        $isEventsActive = ($activeTab === 'events');
        $attentionCount = $counts['pending'] + $counts['failed'];
        $badgeStyle = $attentionCount > 0 ? 'background-color: #fbbb22; color: #fff;' : '';

        return '
        <div id="webhook-prestashop-tabs-wrapper">
            <ul class="nav nav-tabs webhook-bo-tabs" role="tablist" style="margin-bottom: 15px;">
                <li class="nav-item' . ($isConfigActive ? ' active' : '') . '">
                    <a href="#webhook-tab-config" class="nav-link' . ($isConfigActive ? ' active' : '') . '" data-webhook-tab="config" role="tab">
                        <i class="icon-cogs"></i> ' . $this->l('General') . '
                    </a>
                </li>
                <li class="nav-item' . ($isEventsActive ? ' active' : '') . '">
                    <a href="#webhook-tab-events" class="nav-link' . ($isEventsActive ? ' active' : '') . '" data-webhook-tab="events" role="tab">
                        <i class="icon-list-alt"></i> ' . $this->l('Historial y Cola de Eventos') . '
                        <span class="badge" style="margin-left: 5px; ' . $badgeStyle . '">' . (int) $counts['total'] . '</span>
                    </a>
                </li>
            </ul>
            <div class="webhook-tab-content">
                <div id="webhook-tab-config" class="webhook-tab-pane" style="display: ' . ($isConfigActive ? 'block' : 'none') . ';">
                    ' . $this->renderConfigurationForm() . '
                </div>
                <div id="webhook-tab-events" class="webhook-tab-pane" style="display: ' . ($isEventsActive ? 'block' : 'none') . ';">
                    ' . $this->renderEventsPanel($counts) . '
                </div>
            </div>
        </div>
        <style>
            .webhook-bo-tabs > li > a {
                cursor: pointer;
                font-weight: 600;
            }
            .webhook-bo-tabs > li.active > a,
            .webhook-bo-tabs > li > a.active {
                background-color: #fff;
                border-bottom-color: transparent;
                color: #25b9d7;
            }
        </style>
        <script>
            (function() {
                function activateWebhookTab(tabName) {
                    var links = document.querySelectorAll(".webhook-bo-tabs [data-webhook-tab]");
                    var panes = document.querySelectorAll("#webhook-prestashop-tabs-wrapper .webhook-tab-pane");
                    links.forEach(function(link) {
                        var isMatch = link.getAttribute("data-webhook-tab") === tabName;
                        link.classList.toggle("active", isMatch);
                        if (link.parentElement) {
                            link.parentElement.classList.toggle("active", isMatch);
                        }
                    });
                    panes.forEach(function(pane) {
                        pane.style.display = pane.id === ("webhook-tab-" + tabName) ? "block" : "none";
                    });
                }

                document.addEventListener("click", function(e) {
                    var link = e.target.closest(".webhook-bo-tabs [data-webhook-tab]");
                    if (!link) return;
                    e.preventDefault();
                    var tabName = link.getAttribute("data-webhook-tab");
                    activateWebhookTab(tabName);
                    if (window.history && window.history.replaceState) {
                        var url = new URL(window.location.href);
                        url.searchParams.set("webhook_tab", tabName);
                        window.history.replaceState(null, "", url.toString());
                    }
                });
            })();
        </script>';
    }

    /**
     * @param array{total: int, pending: int, processing: int, sent: int, failed: int}|null $counts
     */
    private function renderEventsPanel(?array $counts = null): string
    {
        $repository = new WebhookEventRepository();
        $counts = $counts ?? $repository->getStatusCounts();
        $statusFilter = trim((string) Tools::getValue('webhook_status', ''));
        $page = max(1, (int) Tools::getValue('webhook_page', 1));
        $eventsPage = $repository->getEvents($statusFilter, $page, 15);

        $baseAdminUrl = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name
            . '&tab_module=' . $this->tab
            . '&module_name=' . $this->name
            . '&webhook_tab=events'
            . '&token=' . Tools::getAdminTokenLite('AdminModules');

        $cronToken = ModuleConfig::getCronToken();
        $cronUrl = $this->context->link->getModuleLink($this->name, 'cron', ['token' => $cronToken]);
        $cronCommand = '* * * * * curl -fsS "' . $cronUrl . '" > /dev/null 2>&1';

        $filtersHtml = $this->renderStatusFilterLinks($baseAdminUrl, $statusFilter, $counts);
        $rowsHtml = $this->renderEventsRows($eventsPage['items'], $baseAdminUrl, $statusFilter, $eventsPage['page']);
        $paginationHtml = $this->renderEventsPagination($baseAdminUrl, $statusFilter, $eventsPage['page'], $eventsPage['total_pages']);

        $bulkActionUrl = $baseAdminUrl
            . ($statusFilter !== '' ? '&webhook_status=' . urlencode($statusFilter) : '')
            . '&webhook_page=' . $eventsPage['page']
            . '#webhook-events-panel';
        $ajaxRetryUrl = $baseAdminUrl . '&webhook_ajax_retry=1';
        $failedCount = (int) $counts['failed'];
        $failedDisabledAttr = $failedCount === 0 ? ' disabled="disabled"' : '';

        return '
        <div class="panel" id="webhook-events-panel">
            <div class="panel-heading">
                <i class="icon-list-alt"></i> ' . $this->l('Cola e Historial de Eventos Webhook (Últimos 7 días)') . '
                <span class="badge" style="margin-left: 8px;">' . (int) $counts['total'] . '</span>
            </div>
            <div class="row" style="margin-bottom: 15px;">
                <div class="col-lg-12">
                    <div class="alert alert-info" style="margin-bottom: 15px;">
                        <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px;">
                            <div style="flex: 1; min-width: 280px;">
                                <strong>' . $this->l('Cron de respaldo y reintentos automáticos:') . '</strong>
                                <p style="margin: 4px 0 6px;">' . $this->l('Los eventos se guardan en MySQL antes de enviarse. Si el servidor se queda sin memoria o el receptor falla, este cron rescata y reintenta automáticamente los pendientes y purga el historial mayor a 7 días.') . '</p>
                                <code style="display: block; padding: 6px 8px; word-break: break-all; background: #fff; color: #333; border: 1px solid #bce8f1; border-radius: 3px;">' . $this->escapeHtml($cronCommand) . '</code>
                            </div>
                            <form method="post" action="' . $this->escapeHtml($baseAdminUrl) . '" style="margin: 0;">
                                <button type="submit" name="submitWebhookPrestashopRegenerateCronToken" class="btn btn-default btn-sm" onclick="return confirm(\'' . $this->l('¿Regenerar el token del Cron? La URL anterior dejará de funcionar.') . '\');">
                                    <i class="icon-key"></i> ' . $this->l('Regenerar token Cron') . '
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <form id="webhook-bulk-retry-form" method="post" action="' . $this->escapeHtml($bulkActionUrl) . '" style="display: none;">
                <input type="hidden" name="webhook_allow_sent" id="webhook-bulk-allow-sent" value="0">
            </form>
            <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px;">
                <div>' . $filtersHtml . '</div>
                <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 8px;">
                    <label for="webhook-batch-size" style="margin: 0; font-weight: normal; font-size: 12px; color: #555;">
                        ' . $this->l('Tamaño de lote:') . '
                        <select id="webhook-batch-size" name="webhook_batch_size" form="webhook-bulk-retry-form" class="form-control input-sm" style="display: inline-block; width: auto; margin-left: 4px;">
                            <option value="5">5</option>
                            <option value="10" selected="selected">10</option>
                            <option value="20">20</option>
                            <option value="50">50</option>
                        </select>
                    </label>
                    <span id="webhook-selected-counter" class="text-muted" style="font-size: 12px;">0 ' . $this->l('seleccionados') . '</span>
                    <button type="submit" id="webhook-btn-retry-selected" name="submitWebhookPrestashopRetrySelected" form="webhook-bulk-retry-form" class="btn btn-info btn-sm" disabled="disabled">
                        <i class="icon-check-square-o"></i> ' . $this->l('Reintentar seleccionados') . '
                    </button>
                    <button type="submit" id="webhook-btn-retry-all-failed" name="submitWebhookPrestashopRetryFailed" form="webhook-bulk-retry-form" class="btn btn-warning btn-sm"' . $failedDisabledAttr . '>
                        <i class="icon-refresh"></i> ' . $this->l('Reintentar todos los fallidos') . ' (' . $failedCount . ')
                    </button>
                    <form method="post" action="' . $this->escapeHtml($baseAdminUrl) . '" style="margin: 0;">
                        <button type="submit" name="submitWebhookPrestashopProcessQueue" class="btn btn-primary btn-sm">
                            <i class="icon-play"></i> ' . $this->l('Procesar cola ahora') . '
                        </button>
                    </form>
                </div>
            </div>
            <div id="webhook-batch-progress" class="alert alert-info" style="display: none; margin-bottom: 12px;">
                <div style="display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 6px;">
                    <strong id="webhook-batch-progress-title">' . $this->l('Preparando lotes...') . '</strong>
                    <div style="display: flex; gap: 6px;">
                        <button type="button" id="webhook-batch-stop-btn" class="btn btn-danger btn-xs">
                            <i class="icon-stop"></i> ' . $this->l('Detener') . '
                        </button>
                        <button type="button" id="webhook-batch-reload-btn" class="btn btn-default btn-xs" style="display: none;">
                            <i class="icon-refresh"></i> ' . $this->l('Actualizar tabla') . '
                        </button>
                    </div>
                </div>
                <div class="progress" style="margin-bottom: 6px; height: 14px;">
                    <div id="webhook-batch-progress-bar" class="progress-bar progress-bar-striped active" role="progressbar" style="width: 0%;"></div>
                </div>
                <small id="webhook-batch-progress-stats"></small>
            </div>
            <div class="table-responsive">
                <table class="table table-striped table-hover">
                    <thead>
                        <tr>
                            <th style="width: 34px; text-align: center;">
                                <input type="checkbox" id="webhook-select-all" title="' . $this->l('Seleccionar todos en esta página') . '">
                            </th>
                            <th>' . $this->l('ID') . '</th>
                            <th>' . $this->l('Evento') . '</th>
                            <th>' . $this->l('Entidad') . '</th>
                            <th>' . $this->l('Estado') . '</th>
                            <th>' . $this->l('Intentos') . '</th>
                            <th>' . $this->l('HTTP') . '</th>
                            <th>' . $this->l('Último error') . '</th>
                            <th>' . $this->l('Creado') . '</th>
                            <th>' . $this->l('Enviado / Próx. intento') . '</th>
                            <th style="text-align: right;">' . $this->l('Acciones') . '</th>
                        </tr>
                    </thead>
                    <tbody>' . $rowsHtml . '</tbody>
                </table>
            </div>
            ' . $paginationHtml . '
        </div>
        <script>
            (function() {
                var ajaxUrl = ' . json_encode($ajaxRetryUrl) . ';
                var statusSent = ' . json_encode(WebhookEventRepository::STATUS_SENT) . ';
                var batchPauseMs = 1000;
                var stopRequested = false;
                var isRunning = false;

                function getSelectableCheckboxes() {
                    return Array.prototype.slice.call(document.querySelectorAll(".js-webhook-event-checkbox:not(:disabled)"));
                }

                function getCheckedCheckboxes() {
                    return Array.prototype.slice.call(document.querySelectorAll(".js-webhook-event-checkbox:checked"));
                }

                function updateSelectionUi() {
                    var selectable = getSelectableCheckboxes();
                    var checked = getCheckedCheckboxes();
                    var sentCount = checked.filter(function(cb) {
                        return cb.getAttribute("data-status") === statusSent;
                    }).length;

                    var counter = document.getElementById("webhook-selected-counter");
                    var retrySelectedBtn = document.getElementById("webhook-btn-retry-selected");
                    var selectAll = document.getElementById("webhook-select-all");

                    if (counter) {
                        var text = checked.length + (checked.length === 1 ? " seleccionado" : " seleccionados");
                        if (sentCount > 0) {
                            text += " (" + sentCount + (sentCount === 1 ? " enviado" : " enviados") + ")";
                        }
                        counter.textContent = text;
                    }

                    if (retrySelectedBtn && !isRunning) {
                        retrySelectedBtn.disabled = checked.length === 0;
                    }

                    if (selectAll) {
                        selectAll.checked = selectable.length > 0 && checked.length === selectable.length;
                        selectAll.indeterminate = checked.length > 0 && checked.length < selectable.length;
                    }
                }

                function setControlsRunning(running) {
                    isRunning = running;
                    var retrySelectedBtn = document.getElementById("webhook-btn-retry-selected");
                    var retryAllBtn = document.getElementById("webhook-btn-retry-all-failed");
                    var batchSelect = document.getElementById("webhook-batch-size");
                    var stopBtn = document.getElementById("webhook-batch-stop-btn");
                    var reloadBtn = document.getElementById("webhook-batch-reload-btn");

                    if (retrySelectedBtn) retrySelectedBtn.disabled = running || getCheckedCheckboxes().length === 0;
                    if (retryAllBtn) retryAllBtn.disabled = running || ' . ($failedCount === 0 ? 'true' : 'false') . ';
                    if (batchSelect) batchSelect.disabled = running;
                    if (stopBtn) stopBtn.style.display = running ? "inline-block" : "none";
                    if (reloadBtn) reloadBtn.style.display = running ? "none" : "inline-block";
                }

                function sleep(ms) {
                    return new Promise(function(resolve) {
                        setTimeout(resolve, ms);
                    });
                }

                function updateProgressPanel(type, title, percent, statsText) {
                    var panel = document.getElementById("webhook-batch-progress");
                    var titleEl = document.getElementById("webhook-batch-progress-title");
                    var bar = document.getElementById("webhook-batch-progress-bar");
                    var statsEl = document.getElementById("webhook-batch-progress-stats");
                    if (!panel || !titleEl || !bar || !statsEl) return;

                    panel.style.display = "block";
                    panel.className = "alert alert-" + type;
                    titleEl.textContent = title;
                    bar.style.width = Math.max(0, Math.min(100, percent)) + "%";
                    bar.classList.toggle("active", type === "info");
                    statsEl.textContent = statsText;
                }

                async function postBatchRequest(params) {
                    var body = new URLSearchParams();
                    Object.keys(params).forEach(function(key) {
                        var value = params[key];
                        if (Array.isArray(value)) {
                            value.forEach(function(item) {
                                body.append(key + "[]", String(item));
                            });
                        } else {
                            body.append(key, String(value));
                        }
                    });

                    var response = await fetch(ajaxUrl, {
                        method: "POST",
                        credentials: "same-origin",
                        headers: {
                            "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8"
                        },
                        body: body.toString()
                    });

                    if (!response.ok) {
                        throw new Error("Respuesta HTTP " + response.status + " al procesar el lote.");
                    }

                    var data = await response.json();
                    if (!data || !data.success) {
                        throw new Error((data && data.error) ? data.error : "Error inesperado al procesar el lote.");
                    }

                    return data;
                }

                async function runBatchedRetries(ids, allowSent, batchSize, modeLabel) {
                    if (!ids.length) {
                        updateProgressPanel("warning", "No hay eventos para procesar.", 0, "");
                        return;
                    }

                    var chunks = [];
                    for (var i = 0; i < ids.length; i += batchSize) {
                        chunks.push(ids.slice(i, i + batchSize));
                    }

                    stopRequested = false;
                    setControlsRunning(true);

                    var totals = {
                        processed: 0,
                        sent: 0,
                        retried: 0,
                        failed: 0,
                        skipped: 0
                    };
                    var stoppedByMemory = false;

                    try {
                        for (var idx = 0; idx < chunks.length; idx++) {
                            if (stopRequested) {
                                break;
                            }

                            var batchIds = chunks[idx];
                            var pctBefore = Math.round((idx / chunks.length) * 100);
                            updateProgressPanel(
                                "info",
                                modeLabel + " — Ejecutando lote " + (idx + 1) + " de " + chunks.length + " (" + batchIds.length + " eventos)...",
                                pctBefore,
                                "Procesados: " + totals.processed + " | Enviados: " + totals.sent + " | Reprogramados: " + totals.retried + " | Fallidos: " + totals.failed + " | Omitidos: " + totals.skipped
                            );

                            var res = await postBatchRequest({
                                webhook_action: "process_batch",
                                webhook_batch_size: batchSize,
                                webhook_allow_sent: allowSent ? "1" : "0",
                                webhook_event_ids: batchIds
                            });

                            var st = res.stats || {};
                            totals.processed += Number(st.processed || 0);
                            totals.sent += Number(st.sent || 0);
                            totals.retried += Number(st.retried || 0);
                            totals.failed += Number(st.failed || 0);
                            totals.skipped += Number(st.skipped || 0);

                            var pctAfter = Math.round(((idx + 1) / chunks.length) * 100);
                            updateProgressPanel(
                                "info",
                                modeLabel + " — Lote " + (idx + 1) + " de " + chunks.length + " completado",
                                pctAfter,
                                "Procesados: " + totals.processed + " | Enviados: " + totals.sent + " | Reprogramados: " + totals.retried + " | Fallidos: " + totals.failed + " | Omitidos: " + totals.skipped
                            );

                            if (st.stopped_memory) {
                                stoppedByMemory = true;
                                break;
                            }

                            if (idx < chunks.length - 1 && !stopRequested) {
                                await sleep(batchPauseMs);
                            }
                        }

                        var finalType = (stoppedByMemory || stopRequested) ? "warning" : "success";
                        var finalTitle = stoppedByMemory
                            ? "Proceso detenido preventivamente por memoria cercana al límite."
                            : (stopRequested ? "Proceso detenido por el administrador." : "Proceso por lotes completado.");

                        updateProgressPanel(
                            finalType,
                            finalTitle,
                            stopRequested ? Math.round(((totals.processed + totals.skipped) / ids.length) * 100) : 100,
                            "Total eventos: " + ids.length + " | Procesados: " + totals.processed + " | Enviados: " + totals.sent + " | Reprogramados: " + totals.retried + " | Fallidos: " + totals.failed + " | Omitidos: " + totals.skipped
                        );
                    } catch (err) {
                        updateProgressPanel(
                            "danger",
                            "Error durante el procesamiento por lotes: " + (err && err.message ? err.message : String(err)),
                            0,
                            "Procesados antes del error: " + totals.processed + " | Enviados: " + totals.sent + " | Fallidos: " + totals.failed
                        );
                    } finally {
                        setControlsRunning(false);
                    }
                }

                document.addEventListener("change", function(e) {
                    if (e.target && e.target.id === "webhook-select-all") {
                        var isChecked = e.target.checked;
                        getSelectableCheckboxes().forEach(function(cb) {
                            cb.checked = isChecked;
                        });
                        updateSelectionUi();
                    } else if (e.target && e.target.classList && e.target.classList.contains("js-webhook-event-checkbox")) {
                        updateSelectionUi();
                    }
                });

                document.addEventListener("click", function(e) {
                    var toggleBtn = e.target.closest(".js-webhook-toggle-payload");
                    if (toggleBtn) {
                        var targetId = toggleBtn.getAttribute("data-target");
                        var row = document.getElementById(targetId);
                        if (row) {
                            row.style.display = row.style.display === "none" ? "table-row" : "none";
                        }
                        return;
                    }

                    if (e.target.closest("#webhook-batch-stop-btn")) {
                        stopRequested = true;
                        return;
                    }

                    if (e.target.closest("#webhook-batch-reload-btn")) {
                        window.location.reload();
                        return;
                    }

                    var retrySelectedBtn = e.target.closest("#webhook-btn-retry-selected");
                    if (retrySelectedBtn) {
                        var checked = getCheckedCheckboxes();
                        if (!checked.length) {
                            e.preventDefault();
                            return;
                        }

                        var sentCount = checked.filter(function(cb) {
                            return cb.getAttribute("data-status") === statusSent;
                        }).length;
                        var allowSent = sentCount > 0;
                        var batchSizeEl = document.getElementById("webhook-batch-size");
                        var batchSize = batchSizeEl ? (parseInt(batchSizeEl.value, 10) || 10) : 10;

                        var confirmMsg = allowSent
                            ? "Has seleccionado " + checked.length + " evento(s), de los cuales " + sentCount + " ya están ENVIADOS. Reenviar eventos ya enviados puede generar duplicados si el sistema receptor no valida event_id. ¿Deseas reenviarlos en lotes de " + batchSize + "?"
                            : "¿Reintentar los " + checked.length + " evento(s) seleccionados en lotes de " + batchSize + " (con pausa entre lotes)?";

                        if (!window.confirm(confirmMsg)) {
                            e.preventDefault();
                            return;
                        }

                        var allowSentInput = document.getElementById("webhook-bulk-allow-sent");
                        if (allowSentInput) allowSentInput.value = allowSent ? "1" : "0";

                        if (window.fetch) {
                            e.preventDefault();
                            var ids = checked.map(function(cb) { return parseInt(cb.value, 10); }).filter(function(n) { return n > 0; });
                            runBatchedRetries(ids, allowSent, batchSize, "Reintento de seleccionados");
                        }
                        return;
                    }

                    var retryAllBtn = e.target.closest("#webhook-btn-retry-all-failed");
                    if (retryAllBtn) {
                        var batchSelect = document.getElementById("webhook-batch-size");
                        var size = batchSelect ? (parseInt(batchSelect.value, 10) || 10) : 10;

                        if (!window.confirm("¿Deseas seleccionar todos los eventos fallidos y reintentarlos en lotes de " + size + " (con pausa entre lotes para no saturar al receptor)?")) {
                            e.preventDefault();
                            return;
                        }

                        var allowInput = document.getElementById("webhook-bulk-allow-sent");
                        if (allowInput) allowInput.value = "0";

                        if (!window.fetch) {
                            return;
                        }

                        e.preventDefault();
                        setControlsRunning(true);
                        updateProgressPanel("info", "Consultando eventos fallidos...", 0, "");
                        postBatchRequest({ webhook_action: "list_failed" })
                            .then(function(data) {
                                var ids = Array.isArray(data.ids) ? data.ids : [];
                                if (!ids.length) {
                                    setControlsRunning(false);
                                    updateProgressPanel("warning", "No hay eventos fallidos para reintentar.", 0, "");
                                    return;
                                }
                                runBatchedRetries(ids, false, size, "Reintento de todos los fallidos");
                            })
                            .catch(function(err) {
                                setControlsRunning(false);
                                updateProgressPanel(
                                    "danger",
                                    "No se pudo obtener la lista de fallidos: " + (err && err.message ? err.message : String(err)),
                                    0,
                                    ""
                                );
                            });
                    }
                });

                document.addEventListener("submit", function(e) {
                    var sentForm = e.target.closest(".js-webhook-confirm-sent-form");
                    if (!sentForm) return;
                    var msg = sentForm.getAttribute("data-confirm-message") || "¿Deseas reenviar este evento ya enviado?";
                    if (!window.confirm(msg)) {
                        e.preventDefault();
                    }
                });

                updateSelectionUi();
            })();
        </script>';
    }

    /**
     * @param array{total: int, pending: int, processing: int, sent: int, failed: int} $counts
     */
    private function renderStatusFilterLinks(string $baseAdminUrl, string $activeStatus, array $counts): string
    {
        $tabs = [
            '' => [$this->l('Todos'), $counts['total']],
            WebhookEventRepository::STATUS_PENDING => [$this->l('Pendientes'), $counts['pending']],
            WebhookEventRepository::STATUS_PROCESSING => [$this->l('En proceso'), $counts['processing']],
            WebhookEventRepository::STATUS_SENT => [$this->l('Enviados'), $counts['sent']],
            WebhookEventRepository::STATUS_FAILED => [$this->l('Fallidos'), $counts['failed']],
        ];

        $html = '<div class="btn-group btn-group-sm">';
        foreach ($tabs as $statusKey => $meta) {
            $isActive = ($activeStatus === $statusKey);
            $url = $baseAdminUrl . ($statusKey !== '' ? '&webhook_status=' . urlencode($statusKey) : '') . '#webhook-events-panel';
            $btnClass = $isActive ? 'btn btn-info' : 'btn btn-default';
            $html .= '<a href="' . $this->escapeHtml($url) . '" class="' . $btnClass . '">'
                . $this->escapeHtml($meta[0]) . ' <span class="badge">' . (int) $meta[1] . '</span></a>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function renderEventsRows(array $items, string $baseAdminUrl, string $statusFilter, int $page): string
    {
        if (empty($items)) {
            return '<tr><td colspan="11" class="text-center" style="padding: 20px; color: #7a878e;">'
                . $this->l('No hay eventos registrados en los últimos 7 días para este filtro.')
                . '</td></tr>';
        }

        $actionUrl = $baseAdminUrl
            . ($statusFilter !== '' ? '&webhook_status=' . urlencode($statusFilter) : '')
            . '&webhook_page=' . $page
            . '#webhook-events-panel';

        $html = '';
        foreach ($items as $row) {
            $id = (int) $row['id_webhook_event'];
            $status = (string) $row['status'];
            $eventName = (string) $row['event_name'];
            $eventId = (string) $row['event_id'];
            $entityId = $row['entity_id'] !== null ? '#' . (int) $row['entity_id'] : '-';
            $attempts = (int) $row['attempts'] . ' / ' . (int) $row['max_attempts'];
            $httpCode = !empty($row['http_code']) ? (string) (int) $row['http_code'] : '-';
            $rawError = (string) ($row['last_error'] ?? '');
            $shortError = $rawError !== '' ? mb_substr($rawError, 0, 70) . (mb_strlen($rawError) > 70 ? '...' : '') : '-';
            $createdAt = (string) $row['created_at'];
            $timingText = '-';
            if ($status === WebhookEventRepository::STATUS_SENT && !empty($row['sent_at'])) {
                $timingText = (string) $row['sent_at'];
            } elseif ($status === WebhookEventRepository::STATUS_PENDING && !empty($row['next_retry_at'])) {
                $timingText = $this->l('Reintento: ') . (string) $row['next_retry_at'];
            }

            $isSelectable = in_array(
                $status,
                [
                    WebhookEventRepository::STATUS_PENDING,
                    WebhookEventRepository::STATUS_FAILED,
                    WebhookEventRepository::STATUS_SENT,
                ],
                true
            );
            $checkboxAttr = $isSelectable
                ? 'form="webhook-bulk-retry-form" data-status="' . $this->escapeHtml($status) . '"'
                : 'disabled="disabled" title="' . $this->l('Evento en proceso; no se puede reintentar en este momento.') . '"';
            $checkboxHtml = '<input type="checkbox" class="js-webhook-event-checkbox" name="webhook_event_ids[]" value="' . $id . '" ' . $checkboxAttr . '>';

            $retryBtn = '';
            if (in_array($status, [WebhookEventRepository::STATUS_PENDING, WebhookEventRepository::STATUS_FAILED], true)) {
                $retryBtn = '<form method="post" action="' . $this->escapeHtml($actionUrl) . '" style="display: inline-block; margin-right: 4px;">'
                    . '<input type="hidden" name="webhook_allow_sent" value="0">'
                    . '<button type="submit" name="submitWebhookPrestashopRetryEvent" value="' . $id . '" class="btn btn-warning btn-xs" title="' . $this->l('Reintentar envío ahora (1 intento adicional con el mismo JSON y event_id)') . '">'
                    . '<i class="icon-refresh"></i> ' . $this->l('Reintentar')
                    . '</button></form>';
            } elseif ($status === WebhookEventRepository::STATUS_SENT) {
                $confirmSent = sprintf(
                    $this->l('ATENCIÓN: El evento #%d ya fue ENVIADO. Reenviarlo mandará el mismo JSON y event_id, y podría generar duplicados si el receptor no valida idempotencia. ¿Deseas reenviarlo?'),
                    $id
                );
                $retryBtn = '<form method="post" action="' . $this->escapeHtml($actionUrl) . '" class="js-webhook-confirm-sent-form" data-confirm-message="' . $this->escapeHtml($confirmSent) . '" style="display: inline-block; margin-right: 4px;">'
                    . '<input type="hidden" name="webhook_allow_sent" value="1">'
                    . '<button type="submit" name="submitWebhookPrestashopRetryEvent" value="' . $id . '" class="btn btn-default btn-xs" style="border-color: #d9534f; color: #d9534f;" title="' . $this->l('Reenviar evento ya enviado (requiere confirmación)') . '">'
                    . '<i class="icon-warning"></i> ' . $this->l('Reenviar')
                    . '</button></form>';
            }

            $payloadToggle = '<button type="button" class="btn btn-default btn-xs js-webhook-toggle-payload" data-target="webhook-payload-' . $id . '">'
                . '<i class="icon-code"></i> ' . $this->l('Ver JSON')
                . '</button>';

            $html .= '<tr>'
                . '<td style="text-align: center;">' . $checkboxHtml . '</td>'
                . '<td><strong>#' . $id . '</strong></td>'
                . '<td><code>' . $this->escapeHtml($eventName) . '</code><br><small style="color: #7a878e;">' . $this->escapeHtml($eventId) . '</small></td>'
                . '<td>' . $this->escapeHtml($entityId) . '</td>'
                . '<td>' . $this->renderStatusBadge($status) . '</td>'
                . '<td>' . $this->escapeHtml($attempts) . '</td>'
                . '<td>' . $this->escapeHtml($httpCode) . '</td>'
                . '<td title="' . $this->escapeHtml($rawError) . '">' . $this->escapeHtml($shortError) . '</td>'
                . '<td><small>' . $this->escapeHtml($createdAt) . '</small></td>'
                . '<td><small>' . $this->escapeHtml($timingText) . '</small></td>'
                . '<td style="text-align: right; white-space: nowrap;">' . $retryBtn . $payloadToggle . '</td>'
                . '</tr>'
                . '<tr id="webhook-payload-' . $id . '" style="display: none; background-color: #f9fafb;">'
                . '<td colspan="11"><pre style="margin: 0; max-height: 280px; overflow: auto; font-size: 12px;">'
                . $this->escapeHtml($this->formatJsonPretty((string) $row['payload']))
                . '</pre></td>'
                . '</tr>';
        }

        return $html;
    }

    private function renderEventsPagination(string $baseAdminUrl, string $statusFilter, int $page, int $totalPages): string
    {
        if ($totalPages <= 1) {
            return '';
        }

        $html = '<nav aria-label="Paginación de eventos"><ul class="pagination pagination-sm" style="margin: 10px 0 0;">';
        for ($i = 1; $i <= $totalPages; $i++) {
            $url = $baseAdminUrl
                . ($statusFilter !== '' ? '&webhook_status=' . urlencode($statusFilter) : '')
                . '&webhook_page=' . $i
                . '#webhook-events-panel';
            $activeClass = $i === $page ? ' class="active"' : '';
            $html .= '<li' . $activeClass . '><a href="' . $this->escapeHtml($url) . '">' . $i . '</a></li>';
        }
        $html .= '</ul></nav>';

        return $html;
    }

    private function renderStatusBadge(string $status): string
    {
        $map = [
            WebhookEventRepository::STATUS_SENT => ['label' => $this->l('Enviado'), 'bg' => '#72c279'],
            WebhookEventRepository::STATUS_PENDING => ['label' => $this->l('Pendiente'), 'bg' => '#fbbb22'],
            WebhookEventRepository::STATUS_PROCESSING => ['label' => $this->l('Procesando'), 'bg' => '#25b9d7'],
            WebhookEventRepository::STATUS_FAILED => ['label' => $this->l('Fallido'), 'bg' => '#d9534f'],
        ];

        $meta = $map[$status] ?? ['label' => $status, 'bg' => '#7a878e'];

        return '<span class="badge" style="background-color: ' . $meta['bg'] . '; color: #fff;">'
            . $this->escapeHtml($meta['label'])
            . '</span>';
    }

    private function formatJsonPretty(string $rawJson): string
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return $rawJson;
        }

        $pretty = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $pretty !== false ? $pretty : $rawJson;
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
