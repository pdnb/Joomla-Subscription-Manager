<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Paymentmethods;

use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Payment methods: what payers see (title, description, order, published) and the state of each provider
 * plugin. Credentials are never shown here; "Configure" opens the plugin in the plugin manager.
 */
class HtmlView extends BaseHtmlView
{
    /** @var list<object> */
    protected array $methods = [];

    /** @var array<string, int> plugin element => extension_id */
    protected array $pluginIds = [];

    protected string $webhookBase = '';

    protected bool $canEdit = false;

    protected bool $canEditState = false;

    protected bool $canConfigure = false;

    public function display($tpl = null): void
    {
        $services      = Services::get();
        $this->methods = $services->payments()->methods();
        $db            = $services->db();

        foreach ($db->setQuery(
            $db->createQuery()->select($db->quoteName(['extension_id', 'element']))->from($db->quoteName('#__extensions'))
                ->where([$db->quoteName('type') . ' = ' . $db->quote('plugin'), $db->quoteName('folder') . ' = ' . $db->quote('jsmpayment')])
        )->loadObjectList() as $row) {
            $this->pluginIds[(string) $row->element] = (int) $row->extension_id;
        }

        $user               = $this->getCurrentUser();
        $this->canEdit      = $user->authorise('core.edit', 'com_jsm');
        $this->canEditState = $user->authorise('core.edit.state', 'com_jsm');
        $this->canConfigure = $user->authorise('core.manage', 'com_plugins') && $user->authorise('core.edit', 'com_plugins');
        $this->webhookBase  = rtrim(Uri::root(), '/') . '/index.php?option=com_jsm&task=webhook.receive&provider=';

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');
        ToolbarHelper::title(Text::_('COM_JSM_PAYMENT_METHODS_TITLE'), 'credit');

        $toolbar = ToolbarFor::document($this->getDocument());

        if ($user->authorise('core.admin', 'com_jsm') || $user->authorise('core.options', 'com_jsm')) {
            $toolbar->preferences('com_jsm');
        }

        parent::display($tpl);
    }
}
