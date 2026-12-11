<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\ReceiptService;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Receipt PDF download and e-mail resend for staff. Both check their ACL action (Acl::TASKS) and the form token. */
class ReceiptController extends BaseController
{
    /** Streams the receipt PDF. */
    public function download(): void
    {
        $id   = $this->input->getInt('id');
        $user = $this->app->getIdentity();
        $back = Route::_('index.php?option=com_jsm&view=receipts', false);

        if (!$this->checkToken('get', false) || !$user->authorise((string) Acl::actionFor('receipt.download'), 'com_jsm')) {
            $this->setRedirect($back, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $services = Services::get();

        try {
            $receipt = $services->receipts()->get($id);
            $bytes   = $services->receipts()->render($id);
        } catch (NotFoundException $e) {
            $this->setRedirect($back, Text::_($e->getMessage()), 'error');

            return;
        }

        $app = $this->app;

        if (!$app instanceof WebApplicationInterface) {
            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $app->setHeader('Content-Type', 'application/pdf', true);
        $app->setHeader('Content-Length', (string) \strlen($bytes), true);
        $app->setHeader('Content-Disposition', 'inline; filename="' . ReceiptService::filename($receipt) . '"', true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $app->sendHeaders();
        echo $bytes;
        $app->close();
    }

    /** Queues the receipt e-mail again; the next "Send notifications" run delivers it. */
    public function resend(): void
    {
        $this->checkToken();
        $this->setRedirect(Route::_('index.php?option=com_jsm&view=receipts', false));

        $user = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor('receipt.resend'), 'com_jsm')) {
            $this->setMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        try {
            $queued = Services::get()->receipts()->resend($this->input->post->getInt('id'), (int) $user->id);
            $this->setMessage(Text::_($queued ? 'COM_JSM_RECEIPT_RESEND_QUEUED' : 'COM_JSM_RECEIPT_RESEND_NOT_QUEUED'), $queued ? 'message' : 'warning');
        } catch (NotFoundException $e) {
            $this->setMessage(Text::_($e->getMessage()), 'error');
        }
    }
}
