<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Dashboard;

use Jsm\Component\Jsm\Administrator\Model\DashboardModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends BaseHtmlView
{
    /** @var array<string,mixed> */
    protected array $stats = [];

    protected string $defaultCurrency = 'THB';

    public function display($tpl = null): void
    {
        /** @var DashboardModel $model */
        $model       = $this->getModel();
        $this->stats = $model->getStats();
        $this->defaultCurrency = (string) ComponentHelper::getParams('com_jsm')->get('default_currency', 'THB');

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');
        $this->addToolbar();

        parent::display($tpl);
    }

    private function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_JSM_DASHBOARD'), 'credit-card');

        $document = $this->getDocument();

        if ($document instanceof HtmlDocument && Factory::getApplication()->getIdentity()?->authorise('core.admin', 'com_jsm')) {
            $document->getToolbar()?->preferences('com_jsm');
        }
    }
}
