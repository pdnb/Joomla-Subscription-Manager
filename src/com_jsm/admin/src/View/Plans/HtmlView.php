<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Plans;

use Jsm\Component\Jsm\Administrator\Model\PlansModel;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Pagination\Pagination;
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
        /** @var PlansModel $model */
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
        $canDo   = ContentHelper::getActions('com_jsm');
        $toolbar = ToolbarFor::document($this->getDocument());

        ToolbarHelper::title(Text::_('COM_JSM_PLANS_TITLE'), 'list');

        if ($canDo->get('core.create')) {
            $toolbar->addNew('plan.add');
        }

        if ($canDo->get('core.edit.state') && $this->items !== []) {
            // The fluent setters return the base ToolbarButton type, so keep the DropdownButton reference.
            $dropdown = $toolbar->dropdownButton('status-group', 'JTOOLBAR_CHANGE_STATUS');
            $dropdown->toggleSplit(false)->icon('icon-ellipsis-h')->buttonClass('btn btn-action')->listCheck(true);
            $child = $dropdown->getChildToolbar();
            $child->publish('plans.publish')->listCheck(true);
            $child->unpublish('plans.unpublish')->listCheck(true);
            $child->archive('plans.archive')->listCheck(true);
            $child->checkin('plans.checkin')->listCheck(true);

            if ((string) $this->state?->get('filter.state') !== '-2') {
                $child->trash('plans.trash')->listCheck(true);
            }
        }

        if ((string) $this->state?->get('filter.state') === '-2' && $canDo->get('core.delete')) {
            $toolbar->delete('plans.delete', 'JTOOLBAR_DELETE_FROM_TRASH')->message('COM_JSM_PLANS_CONFIRM_DELETE')->listCheck(true);
        }

        if ($canDo->get('core.admin') || $canDo->get('core.options')) {
            $toolbar->preferences('com_jsm');
        }
    }
}
