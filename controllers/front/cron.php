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

use WebhookPrestashop\Config\ModuleConfig;
use WebhookPrestashop\Service\WebhookQueueProcessor;

class WebhookPrestashopCronModuleFrontController extends ModuleFrontController
{
    public function initContent(): void
    {
        $expectedToken = ModuleConfig::getCronToken();
        $providedToken = trim((string) Tools::getValue('token', ''));

        if ($providedToken === '' && isset($_SERVER['HTTP_X_CRON_TOKEN'])) {
            $providedToken = trim((string) $_SERVER['HTTP_X_CRON_TOKEN']);
        }

        if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            $this->sendJsonResponse(403, [
                'success' => false,
                'error' => 'Unauthorized: invalid cron token.',
            ]);
        }

        $limit = min(50, max(1, (int) Tools::getValue('limit', 20)));
        $stats = (new WebhookQueueProcessor())->processBatch($limit);

        $this->sendJsonResponse(200, [
            'success' => true,
            'timestamp' => date('c'),
            'stats' => $stats,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendJsonResponse(int $statusCode, array $payload): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo $json !== false ? $json : '{}';
        exit;
    }
}
