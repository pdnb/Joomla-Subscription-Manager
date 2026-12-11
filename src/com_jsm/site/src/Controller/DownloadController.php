<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Jsm\Component\Jsm\Administrator\Access\AccessGate;
use Jsm\Component\Jsm\Administrator\Domain\AccessDeniedException;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The protected download endpoint. The link carries the file's random token and the session's form token (so another
 * site cannot make a member's browser spend their download allowance). The file is located through the database,
 * never from the request, and streamed as an attachment; its storage path is never revealed.
 */
class DownloadController extends BaseController
{
    /** Content types that a browser could render as active content are sent as opaque bytes. */
    private const ACTIVE_TYPES = '#^(text/|image/svg|application/(xhtml|xml|javascript|ecmascript|x-httpd|x-php))#i';

    public function file(): void
    {
        $back = Route::_('index.php?option=com_jsm&view=downloads', false);
        $user = $this->app->getIdentity();

        if ($user === null || $user->guest) {
            $this->setRedirect(Route::_('index.php?option=com_users&view=login', false), Text::_('COM_JSM_LOGIN_REQUIRED'), 'notice');

            return;
        }

        if (!$this->checkToken('get', false)) {
            $this->setRedirect($back, Text::_('JINVALID_TOKEN_NOTICE'), 'error');

            return;
        }

        $server = $this->input->server;

        try {
            $file = Services::get()->downloads()->authorize(
                $this->input->getCmd('token', ''),
                (int) $user->id,
                AccessGate::canBypass($user),
                $server->getString('REMOTE_ADDR', ''),
                $server->getString('HTTP_USER_AGENT', '')
            );
        } catch (NotFoundException $e) {
            $this->setRedirect($back, Text::_($e->getMessage()), 'error');

            return;
        } catch (AccessDeniedException $e) {
            $this->setRedirect($back, Text::_($e->getMessage()), 'warning');

            return;
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            Log::add('JSM download failed: ' . $e->getMessage(), Log::ERROR, 'jsm');
            $this->setRedirect($back, Text::_('COM_JSM_ERROR_DOWNLOAD_MISSING'), 'error');

            return;
        }

        if (!is_file($file['path']) || !is_readable($file['path'])) {
            Log::add('JSM download file missing for token ' . $this->input->getCmd('token', ''), Log::ERROR, 'jsm');
            $this->setRedirect($back, Text::_('COM_JSM_ERROR_DOWNLOAD_MISSING'), 'error');

            return;
        }

        $app = $this->app;

        if (!$app instanceof WebApplicationInterface) {
            return;
        }

        $mime  = preg_match(self::ACTIVE_TYPES, $file['mime']) || !preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $file['mime']) ? 'application/octet-stream' : $file['mime'];
        $ascii = preg_replace('/[^A-Za-z0-9._ ()-]+/', '_', $file['name']) ?: 'download';

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $app->setHeader('Content-Type', $mime, true);
        $app->setHeader('Content-Length', (string) filesize($file['path']), true);
        $app->setHeader('Content-Disposition', 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file['name']), true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->setHeader('Content-Security-Policy', "default-src 'none'; sandbox", true);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        $app->setHeader('X-Robots-Tag', 'noindex', true);
        $app->sendHeaders();

        $handle = fopen($file['path'], 'rb');

        if ($handle !== false) {
            while (!feof($handle)) {
                echo fread($handle, 1048576);
                flush();
            }

            fclose($handle);
        }

        $app->close();
    }
}
