<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Automation;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Jsm\Component\Jsm\Administrator\Service\AutomationService;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Status of the scheduled routines: last run of each, recent runs, recent automatic charge attempts. */
class HtmlView extends BaseHtmlView
{
    /** @var array<string, int> routine id => default batch */
    protected array $routines = AutomationService::ROUTINES;

    /** @var array<string, object> */
    protected array $lastRuns = [];

    /** @var list<object> */
    protected array $recentRuns = [];

    /** @var list<object> */
    protected array $attempts = [];

    /** @var list<object> scheduler tasks using a JSM routine */
    protected array $scheduled = [];

    protected bool $pluginEnabled = false;

    protected bool $canRun = false;

    public function display($tpl = null): void
    {
        $services          = Services::get();
        $runner            = $services->taskRunner();
        $this->lastRuns    = $runner->lastRuns();
        $this->recentRuns  = $runner->recent(30);
        $this->attempts    = $services->renewals()->recentAttempts(25);
        $this->pluginEnabled = PluginHelper::isEnabled('task', 'jsm');
        $this->canRun      = $this->getCurrentUser()->authorise('jsm.subscription.manage', 'com_jsm');

        $db              = $services->db();
        $this->scheduled = $db->setQuery(
            $db->createQuery()
                ->select($db->quoteName(['id', 'title', 'type', 'state', 'last_execution', 'next_execution', 'last_exit_code']))
                ->from($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('type') . ' LIKE ' . $db->quote('jsm.%'))
                ->order($db->quoteName('type'))
        )->loadObjectList();

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');
        ToolbarHelper::title(Text::_('COM_JSM_AUTOMATION_TITLE'), 'clock');
        $toolbar = ToolbarFor::document($this->getDocument());

        if ($this->getCurrentUser()->authorise('core.manage', 'com_scheduler')) {
            $toolbar->linkButton('scheduler', 'COM_JSM_TOOLBAR_SCHEDULED_TASKS')->url('index.php?option=com_scheduler&view=tasks')->icon('icon-clock');
        }

        if ($this->getCurrentUser()->authorise('core.admin', 'com_jsm') || $this->getCurrentUser()->authorise('core.options', 'com_jsm')) {
            $toolbar->preferences('com_jsm');
        }

        parent::display($tpl);
    }
}
