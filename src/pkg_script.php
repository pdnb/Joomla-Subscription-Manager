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
    /**
     * Plugins the package enables when a run adds them: [folder, element]. The payment plugins only make
     * gateways available; no method is offered to payers until an administrator configures its plugin and
     * publishes it under Components > JSM > Payment Methods.
     */
    private const PLUGINS = [
        ['system', 'jsm'],
        ['content', 'jsm'],
        ['task', 'jsm'],
        ['jsmpayment', 'bank'],
        ['jsmpayment', 'promptpay'],
        ['jsmpayment', 'gateway'],
        ['jsmpayment', 'twoctwop'],
    ];

    /** @var array<string, bool> "folder/element" => registered before this install/update run */
    private array $existed = [];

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

        if (version_compare(PHP_VERSION, '8.3.0', '<')
            || version_compare(JVERSION, '6.0.0', '<')
            || (new Version())->isCompatible('7.0.0')) {
            Factory::getApplication()->enqueueMessage('JSM requires Joomla 6.x and PHP 8.3 or later.', 'error');

            return false;
        }

        $db = $this->db();

        foreach (self::PLUGINS as [$folder, $element]) {
            $this->existed[$folder . '/' . $element] = (bool) $db->setQuery(
                $this->pluginQuery($db->createQuery()->select($db->quoteName('extension_id'))->from($db->quoteName('#__extensions')), $folder, $element)
            )->loadResult();
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        // Enable a plugin when this run adds it (fresh install, or an upgrade from a version without it),
        // but never re-enable a plugin an administrator deliberately disabled.
        $db = $this->db();

        foreach (self::PLUGINS as [$folder, $element]) {
            if (!($this->existed[$folder . '/' . $element] ?? false)) {
                $db->setQuery(
                    $this->pluginQuery($db->createQuery()->update($db->quoteName('#__extensions'))->set($db->quoteName('enabled') . ' = 1'), $folder, $element)
                )->execute();
            }
        }

        return true;
    }

    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    private function pluginQuery(QueryInterface $query, string $folder, string $element): QueryInterface
    {
        $db = $this->db();

        return $query
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = ' . $db->quote($folder))
            ->where($db->quoteName('element') . ' = ' . $db->quote($element));
    }
};
