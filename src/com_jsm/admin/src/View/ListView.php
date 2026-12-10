<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View;

use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Form\Form;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Pagination\Pagination;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Shared setup of the searchable admin list views (search tools, pagination, toolbar). */
abstract class ListView extends BaseHtmlView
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
        /** @var ListModel $model */
        $model = $this->getModel();
        $model->setUseExceptions(true);

        $this->items         = $model->getItems() ?: [];
        $this->pagination    = $model->getPagination();
        $this->state         = $model->getState();
        $this->filterForm    = $model->getFilterForm();
        $this->activeFilters = $model->getActiveFilters();

        $this->filterForm?->addControlField('task')->addControlField('boxchecked', '0');
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');
        $this->addToolbar(ToolbarFor::document($this->getDocument()));

        parent::display($tpl);
    }

    abstract protected function addToolbar(Toolbar $toolbar): void;

    protected function addPreferences(Toolbar $toolbar): void
    {
        $user = $this->getCurrentUser();

        if ($user->authorise('core.admin', 'com_jsm') || $user->authorise('core.options', 'com_jsm')) {
            $toolbar->preferences('com_jsm');
        }
    }
}
