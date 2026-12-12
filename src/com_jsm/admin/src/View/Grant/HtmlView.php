<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Grant;

use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Jsm\Component\Jsm\Administrator\Model\GrantModel;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Grant membership: pick a Joomla user and a plan, then record a payment received offline or give it free. */
class HtmlView extends BaseHtmlView
{
    /** @var Form|false */
    protected $form = false;

    /** @var list<object> */
    protected array $subscriptions = [];

    protected bool $canOffline = false;

    protected bool $canComplimentary = false;

    public function display($tpl = null): void
    {
        $user                   = $this->getCurrentUser();
        $this->canOffline       = $user->authorise('jsm.payment.approve', 'com_jsm');
        $this->canComplimentary = $user->authorise('jsm.subscription.manage', 'com_jsm');

        if (!$this->canOffline && !$this->canComplimentary) {
            throw new NotAllowed(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        /** @var GrantModel $model */
        $model      = $this->getModel();
        $this->form = $model->getForm();

        if ($this->form === false) {
            throw new GenericDataException(implode("\n", $model->getErrors()), 500);
        }

        // Someone who may grant in only one mode is not offered the other.
        if (!$this->canOffline || !$this->canComplimentary) {
            $only = $this->canOffline ? 'offline' : 'complimentary';
            $this->form->setFieldAttribute('mode', 'type', 'hidden');
            $this->form->setValue('mode', null, $only);
        }

        $this->subscriptions = $model->getSubscriptions((int) $this->form->getValue('user_id'));
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        Factory::getApplication()->getInput()->set('hidemainmenu', true);
        ToolbarHelper::title(Text::_('COM_JSM_GRANT_TITLE'), 'plus');
        ToolbarFor::document($this->getDocument())->linkButton('back', 'JTOOLBAR_BACK')->url(Route::_('index.php?option=com_jsm&view=members'))->icon('icon-arrow-left');

        parent::display($tpl);
    }
}
