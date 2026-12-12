<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Members;

use Jsm\Component\Jsm\Administrator\Model\MembersModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends BaseHtmlView
{
    /** @var Form|null */
    public $filterForm;

    /** @var array<string,mixed> */
    public $activeFilters = [];

    /** @var list<object> */
    protected array $items = [];

    protected ?Pagination $pagination = null;

    protected ?Registry $state = null;

    public function display($tpl = null): void
    {
        /** @var MembersModel $model */
        $model = $this->getModel();
        $model->setUseExceptions(true);

        $this->items         = $model->getItems() ?: [];
        $this->pagination    = $model->getPagination();
        $this->state         = $model->getState();
        $this->filterForm    = $model->getFilterForm();
        $this->activeFilters = $model->getActiveFilters();

        $this->filterForm?->addControlField('task')->addControlField('boxchecked', '0');
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');
        $this->addToolbar();

        parent::display($tpl);
    }

    private function addToolbar(): void
    {
        $user    = $this->getCurrentUser();
        $toolbar = ToolbarFor::document($this->getDocument());

        ToolbarHelper::title(Text::_('COM_JSM_MEMBERS_TITLE'), 'users');

        if ($user->authorise('jsm.member.manage', 'com_jsm')) {
            $toolbar->addNew('member.add');
        }

        if ($user->authorise('jsm.subscription.manage', 'com_jsm') || $user->authorise('jsm.payment.approve', 'com_jsm')) {
            $toolbar->linkButton('grant', 'COM_JSM_TOOLBAR_GRANT')->url(Route::_('index.php?option=com_jsm&view=grant'))->icon('icon-plus');
        }

        if ($user->authorise('jsm.export', 'com_jsm')) {
            $toolbar->standardButton('download', 'COM_JSM_TOOLBAR_EXPORT_CSV', 'members.export')->icon('icon-download')->listCheck(false);
        }

        if ($user->authorise('core.admin', 'com_jsm') || $user->authorise('core.options', 'com_jsm')) {
            $toolbar->preferences('com_jsm');
        }
    }
}
