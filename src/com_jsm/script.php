<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Version;

return new class () implements InstallerScriptInterface {
    private const MIN_PHP    = '8.3.0';
    private const MIN_JOOMLA = '6.0.0';

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    /**
     * Data is intentionally retained: no uninstall SQL ships with JSM, so orders, payments,
     * transactions, invoices and audit logs survive. Destructive cleanup is a separate,
     * documented manual operation (INSTALLATION.md).
     */
    public function uninstall(InstallerAdapter $adapter): bool
    {
        Factory::getApplication()->enqueueMessage(Text::_('COM_JSM_UNINSTALL_DATA_RETAINED'), 'warning');

        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        if (version_compare(PHP_VERSION, self::MIN_PHP, '<')) {
            Factory::getApplication()->enqueueMessage(sprintf('JSM requires PHP %s or later.', self::MIN_PHP), 'error');

            return false;
        }

        if (version_compare(JVERSION, self::MIN_JOOMLA, '<') || (new Version())->isCompatible('7.0.0')) {
            Factory::getApplication()->enqueueMessage(sprintf('JSM requires Joomla %s.x.', '6'), 'error');

            return false;
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }
};
