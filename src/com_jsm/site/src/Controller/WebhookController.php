<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Payment\WebhookRequest;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Public provider callback: index.php?option=com_jsm&task=webhook.receive&provider=<plugin>.
 *
 * No login and no form token: authenticity comes from the provider's signature over the raw body, which the
 * gateway verifies (with timestamp tolerance) before anything is stored or changed. Only POST is accepted.
 * The response is a small JSON status; errors never reveal configuration.
 */
class WebhookController extends BaseController
{
    public function receive(): void
    {
        if ($this->input->getMethod() !== 'POST') {
            $this->respond(405, 'method not allowed');

            return;
        }

        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (\is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', strtolower(substr($key, 5)))] = $value;
            }
        }

        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        try {
            $services = Services::get();
            $result   = $services->webhooks()->receive(
                $this->input->getCmd('provider', ''),
                new WebhookRequest((string) file_get_contents('php://input'), $headers, $services->clock()->now())
            );
        } catch (\Throwable $e) {
            Log::add('JSM webhook error: ' . $e->getMessage(), Log::ERROR, 'jsm');
            $result = ['status' => 500, 'message' => 'error'];
        }

        $this->respond($result['status'], $result['message']);
    }

    private function respond(int $status, string $message): void
    {
        $app = $this->app;

        if ($app instanceof WebApplicationInterface) {
            $app->setHeader('status', (string) $status, true);
            $app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
            $app->setHeader('Cache-Control', 'no-store', true);
            $app->sendHeaders();
        }

        echo json_encode(['status' => $message], JSON_THROW_ON_ERROR);
        $app->close();
    }
}
