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
use Joomla\Database\DatabaseInterface;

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

    /**
     * Joomla only runs sql/updates/* on an update. A fresh install over tables retained from an
     * older uninstalled version runs the install SQL (CREATE TABLE IF NOT EXISTS: a no-op for
     * existing tables) and then records the newest schema version, skipping the update files.
     * These idempotent repairs bring retained tables up to the current structure in that case.
     */
    private const INDEX_REPAIRS = [
        // [table, index name, ALTER clause] — added in 1.1.0
        ['#__jsm_plans', 'idx_catalog', 'ADD INDEX `idx_catalog` (`state`, `access`, `language`, `ordering`)'],
    ];

    private const COLUMN_REPAIRS = [
        // [table, column, ALTER clause] — added in 1.2.0
        [
            '#__jsm_subscriptions',
            'pending_plan_id',
            "ADD COLUMN `pending_plan_id` int unsigned DEFAULT NULL COMMENT 'Plan that takes over at the next renewal (scheduled downgrade)' AFTER `plan_id`,"
            . ' ADD KEY `idx_pending_plan` (`pending_plan_id`),'
            . ' ADD CONSTRAINT `fk_jsm_subscriptions_pending_plan` FOREIGN KEY (`pending_plan_id`) REFERENCES `#__jsm_plans` (`id`) ON DELETE RESTRICT',
        ],
        // added in 1.3.0
        ['#__jsm_payments', 'instructions', "ADD COLUMN `instructions` text COMMENT 'JSON: instruction type and payer-facing display data (no secrets)' AFTER `failure_reason`"],
        [
            '#__jsm_transactions',
            'idempotency_key',
            "ADD COLUMN `idempotency_key` varchar(64) DEFAULT NULL COMMENT 'Sent to the provider with refund requests' AFTER `provider_response`,"
            . ' ADD UNIQUE KEY `idx_idempotency` (`idempotency_key`)',
        ],
        ['#__jsm_transactions', 'note', 'ADD COLUMN `note` varchar(500) DEFAULT NULL AFTER `idempotency_key`'],
        ['#__jsm_transactions', 'modified', 'ADD COLUMN `modified` datetime DEFAULT NULL AFTER `created`'],
    ];

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type !== 'install' && $type !== 'discover_install') {
            return true;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        foreach (self::COLUMN_REPAIRS as [$table, $column, $alter]) {
            $exists = $db->setQuery(
                'SHOW COLUMNS FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName('Field') . ' = ' . $db->quote($column)
            )->loadResult();

            if (!$exists) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ' . $alter)->execute();
            }
        }

        foreach (self::INDEX_REPAIRS as [$table, $index, $alter]) {
            $exists = $db->setQuery(
                'SHOW INDEX FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName('Key_name') . ' = ' . $db->quote($index)
            )->loadResult();

            if (!$exists) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ' . $alter)->execute();
            }
        }

        return true;
    }
};
