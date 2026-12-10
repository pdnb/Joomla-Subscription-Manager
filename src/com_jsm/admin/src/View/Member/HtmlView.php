<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Member;

use Jsm\Component\Jsm\Administrator\Model\MemberModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * layout=default: read-only member detail (profile, subscriptions, payments, history, suspension).
 * layout=edit:    billing profile / notes form (FormController workflow).
 */
class HtmlView extends BaseHtmlView
{
    /** @var Form|false */
    protected $form = false;

    /** @var object|false */
    protected $item = false;

    /** @var array{member: object, user: ?object, subscriptions: list<object>, history: list<object>, payments: list<object>}|null */
    protected ?array $detail = null;

    protected bool $canManage = false;

    public function display($tpl = null): void
    {
        /** @var MemberModel $model */
        $model           = $this->getModel();
        $this->canManage = $this->getCurrentUser()->authorise('jsm.member.manage', 'com_jsm');
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        if ($this->getLayout() === 'edit') {
            $this->form = $model->getForm();
            $this->item = $model->getItem();

            if ($this->form === false || $this->item === false) {
                throw new GenericDataException(implode("\n", $model->getErrors()), 500);
            }

            $this->form->addControlField('task');
            $this->editToolbar($this->item);
        } else {
            $this->detail = $model->getDetail(Factory::getApplication()->getInput()->getInt('id'));

            if ($this->detail === null) {
                throw new GenericDataException(Text::_('COM_JSM_ERROR_MEMBER_NOT_FOUND'), 404);
            }

            $this->detailToolbar();
        }

        parent::display($tpl);
    }

    private function editToolbar(object $item): void
    {
        Factory::getApplication()->getInput()->set('hidemainmenu', true);
        $isNew   = (int) $item->id === 0;
        $toolbar = ToolbarFor::document($this->getDocument());

        ToolbarHelper::title(Text::_($isNew ? 'COM_JSM_MEMBER_NEW' : 'COM_JSM_MEMBER_EDIT'), 'users');

        if ($this->canManage) {
            $toolbar->apply('member.apply');
            $toolbar->save('member.save');
        }

        $toolbar->cancel('member.cancel', $isNew ? 'JTOOLBAR_CANCEL' : 'JTOOLBAR_CLOSE');
    }

    private function detailToolbar(): void
    {
        $toolbar = ToolbarFor::document($this->getDocument());
        $id      = (int) $this->detail['member']->id;

        ToolbarHelper::title(Text::_('COM_JSM_MEMBER_DETAIL'), 'users');

        if ($this->canManage && $this->detail['member']->status !== 'user_deleted') {
            $toolbar->linkButton('edit', 'JTOOLBAR_EDIT')->url(Route::_('index.php?option=com_jsm&task=member.edit&id=' . $id))->icon('icon-edit');
        }

        $toolbar->linkButton('back', 'JTOOLBAR_BACK')->url(Route::_('index.php?option=com_jsm&view=members'))->icon('icon-arrow-left');
    }
}
