<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class SubscriptionsController extends BaseController
{
    /**
     * Runs the billing workflow now (order expiry, grace/expiry, renewal orders). Phase 6 schedules the same call.
     */
    public function maintenance(): void
    {
        $this->checkToken();

        $return = Route::_('index.php?option=com_jsm&view=subscriptions', false);
        $user   = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor('subscriptions.maintenance'), 'com_jsm')) {
            $this->setRedirect($return, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $r = Services::get()->maintenance()->run(AuditLogService::ACTOR_ADMIN, (int) $user->id);

        $this->setRedirect($return, Text::sprintf(
            'COM_JSM_MAINTENANCE_DONE',
            $r['payments_expired'],
            $r['orders_expired'],
            $r['grace'],
            $r['expired'],
            $r['cancelled'],
            $r['renewals_issued']
        ));
    }
}
