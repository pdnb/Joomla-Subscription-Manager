<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Subscription;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Read-only subscription detail with lifecycle actions (suspend, resume, cancel) and the full history. */
class HtmlView extends BaseHtmlView
{
    /** @var array{subscription: object, plan: ?object, pending_plan: ?object, user: ?object, history: list<object>, orders: list<object>} */
    protected array $detail;

    protected bool $canManage = false;

    /** automatic | manual */
    protected string $renewalMode = 'manual';

    /** @var list<object> */
    protected array $attempts = [];

    /** @var list<object> */
    protected array $notifications = [];

    public function display($tpl = null): void
    {
        try {
            $this->detail = Services::get()->subscriptions()->getDetail(Factory::getApplication()->getInput()->getInt('id'));
        } catch (NotFoundException) {
            throw new GenericDataException(Text::_('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND'), 404);
        }

        $services            = Services::get();
        $subId               = (int) $this->detail['subscription']->id;
        $this->renewalMode   = $services->renewals()->renewalMode($this->detail['subscription']);
        $this->attempts      = $services->renewals()->attempts($subId);
        $this->notifications = $services->notifications()->forRelated('subscription', $subId);
        $this->canManage     = $this->getCurrentUser()->authorise('jsm.subscription.manage', 'com_jsm');
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        ToolbarHelper::title(Text::sprintf('COM_JSM_SUBSCRIPTION_DETAIL', (int) $this->detail['subscription']->id), 'refresh');
        ToolbarFor::document($this->getDocument())->linkButton('back', 'JTOOLBAR_BACK')
            ->url(Route::_('index.php?option=com_jsm&view=subscriptions'))->icon('icon-arrow-left');

        parent::display($tpl);
    }
}
