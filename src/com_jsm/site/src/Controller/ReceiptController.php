<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Receipt PDF for the member who paid. The receipt is found by its id and must belong to the logged-in user; a
 * receipt of someone else is a 404, the same as a missing one (no existence oracle). The link carries the session's
 * form token.
 */
class ReceiptController extends BaseController
{
    public function download(): void
    {
        $user = $this->app->getIdentity();

        if ($user === null || $user->guest) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        if (!$this->checkToken('get', false)) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=payments', false), Text::_('JINVALID_TOKEN_NOTICE'), 'error');

            return;
        }

        try {
            $file = Services::get()->receipts()->downloadForUser($this->input->getInt('id'), (int) $user->id);
        } catch (NotFoundException) {
            throw new \RuntimeException(Text::_('COM_JSM_ERROR_RECEIPT_NOT_FOUND'), 404);
        }

        $app = $this->app;

        if (!$app instanceof WebApplicationInterface) {
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $app->setHeader('Content-Type', 'application/pdf', true);
        $app->setHeader('Content-Length', (string) \strlen($file['bytes']), true);
        $app->setHeader('Content-Disposition', 'inline; filename="' . $file['name'] . '"', true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $app->setHeader('X-Robots-Tag', 'noindex', true);
        $app->sendHeaders();
        echo $file['bytes'];
        $app->close();
    }
}
