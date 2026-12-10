<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Version;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;

return new class () implements InstallerScriptInterface {
    /** Whether plg_system_jsm was already registered before this install/update run. */
    private bool $pluginExisted = false;

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $db                  = $this->db();
        $this->pluginExisted = (bool) $db->setQuery($this->pluginQuery($db->createQuery()->select($db->quoteName('extension_id'))->from($db->quoteName('#__extensions'))))->loadResult();

        if (version_compare(PHP_VERSION, '8.3.0', '<')
            || version_compare(JVERSION, '6.0.0', '<')
            || (new Version())->isCompatible('7.0.0')) {
            Factory::getApplication()->enqueueMessage('JSM requires Joomla 6.x and PHP 8.3 or later.', 'error');

            return false;
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        // The system plugin carries the Joomla user integration. Enable it when this run adds it
        // (fresh install, or an upgrade from 1.0.0 which had no plugin), but never re-enable a
        // plugin an administrator deliberately disabled.
        if ($type !== 'uninstall' && !$this->pluginExisted) {
            $db = $this->db();
            $db->setQuery(
                $this->pluginQuery($db->createQuery()->update($db->quoteName('#__extensions'))->set($db->quoteName('enabled') . ' = 1'))
            )->execute();
        }

        return true;
    }

    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    private function pluginQuery(QueryInterface $query): QueryInterface
    {
        $db = $this->db();

        return $query
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('jsm'));
    }
};
