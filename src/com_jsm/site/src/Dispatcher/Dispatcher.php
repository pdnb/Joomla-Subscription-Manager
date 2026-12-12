<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Dispatcher;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Dispatcher\ComponentDispatcher;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Site dispatcher. Member views require a Joomla login; guests are sent to com_users
 * with a return URL. Views also re-check identity (defence in depth).
 */
class Dispatcher extends ComponentDispatcher
{
    /** Views that only an authenticated member may open. */
    public const MEMBER_VIEWS = ['member', 'profile', 'checkout', 'orders', 'order', 'change', 'payments', 'payment', 'paymentresult', 'downloads', 'donate'];

    /**
     * Tasks reachable without a login: provider webhooks (authenticated by their signature instead) and the
     * return bounce, which changes nothing and only redirects to the member's result page.
     */
    public const PUBLIC_TASKS = ['webhook.receive', 'return.receive'];

    protected function checkAccess(): void
    {
        parent::checkAccess();

        if (\in_array(strtolower($this->input->getCmd('task', '')), self::PUBLIC_TASKS, true)) {
            return;
        }

        $view = strtolower($this->input->getCmd('view', 'member'));

        if (!\in_array($view, self::MEMBER_VIEWS, true)) {
            return;
        }

        $user = $this->app->getIdentity();

        if (($user === null || $user->guest) && $this->app instanceof SiteApplication) {
            $return = base64_encode(Uri::getInstance()->toString());
            $planId = $this->input->getInt('plan_id', 0);

            // A guest sent to log in for a plan (the checkout page, or its form posted after the session ended) comes
            // back to that checkout, and Joomla's "Create an account" link preselects the plan on the registration form.
            if ($planId > 0 && ($view === 'checkout' || strtolower($this->input->getCmd('task', '')) === 'checkout.place')) {
                $this->app->setUserState('com_jsm.signup_plan', $planId);
                $return = base64_encode(Route::_('index.php?option=com_jsm&view=checkout&plan_id=' . $planId, false, Route::TLS_IGNORE, true));
            }

            $this->app->enqueueMessage(Text::_($view === 'donate' ? 'COM_JSM_LOGIN_REQUIRED_DONATE' : 'COM_JSM_LOGIN_REQUIRED'), 'notice');
            $this->app->redirect(Route::_('index.php?option=com_users&view=login&return=' . urlencode($return), false));
        }
    }
}
