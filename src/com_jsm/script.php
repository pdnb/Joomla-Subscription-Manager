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
        // Mail templates are configuration, not history: they go with the component (all languages).
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $db->setQuery(
            $db->createQuery()->delete($db->quoteName('#__mail_templates'))->where($db->quoteName('extension') . ' = ' . $db->quote('com_jsm'))
        )->execute();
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
        // added in 1.5.0
        ['#__jsm_notifications', 'idx_related', 'ADD INDEX `idx_related` (`related_type`, `related_id`)'],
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
        // added in 1.5.0
        ['#__jsm_notifications', 'locked_until', "ADD COLUMN `locked_until` datetime DEFAULT NULL COMMENT 'Claimed by a sender until then (crash-safe)' AFTER `next_attempt_at`"],
        ['#__jsm_notifications', 'modified', 'ADD COLUMN `modified` datetime DEFAULT NULL AFTER `created`'],
        // added in 1.12.0 (plan chosen on the registration form)
        ['#__jsm_members', 'signup_plan_id', "ADD COLUMN `signup_plan_id` int unsigned DEFAULT NULL COMMENT 'Plan chosen on the registration form; used once' AFTER `suspend_reason`"],
        ['#__jsm_members', 'signup_plan_at', "ADD COLUMN `signup_plan_at` datetime DEFAULT NULL COMMENT 'When it was chosen (UTC); expires after 30 days' AFTER `signup_plan_id`"],
        // added in 1.13.0 (the series column brings its own unique key, which replaces the one on seq alone)
        [
            '#__jsm_receipts',
            'series',
            "ADD COLUMN `series` varchar(16) NOT NULL DEFAULT 'membership' COMMENT 'membership|donation, each numbered on its own' AFTER `seq`,"
            . ' ADD UNIQUE KEY `idx_series_seq` (`series`, `seq`),'
            . ' DROP INDEX `idx_seq`',
        ],
        ['#__jsm_receipts', 'payer_tax_id', "ADD COLUMN `payer_tax_id` varchar(13) NOT NULL DEFAULT '' COMMENT 'Donation receipts only' AFTER `payer_country`"],
        ['#__jsm_receipts', 'payer_address', "ADD COLUMN `payer_address` varchar(500) NOT NULL DEFAULT '' COMMENT 'Donation receipts only' AFTER `payer_tax_id`"],
    ];

    private const NULLABLE_REPAIRS = [
        // [table, column, ALTER clause] — a column that must accept NULL: since 1.13.0 (donations have no member)
        ['#__jsm_orders', 'member_id', "MODIFY `member_id` int unsigned DEFAULT NULL COMMENT 'NULL for donations'"],
    ];

    /**
     * com_mails templates (template id suffix => tags), registered on install and update, removed on uninstall.
     * Mirrors Domain\NotificationEvent; tests/Unit/RenewalDomainTest keeps the two in step.
     */
    private const TEMPLATES = [
        'new_subscription'        => ['plan', 'member_email', 'order_number', 'amount'],
        'order_created'           => ['plan', 'order_number', 'amount', 'pay_until'],
        'renewal_order'           => ['plan', 'order_number', 'amount', 'end_date', 'pay_until'],
        'payment_pending'         => ['plan', 'payment_number', 'amount'],
        'payment_confirmed'       => ['plan', 'payment_number', 'amount'],
        'payment_rejected'        => ['plan', 'payment_number', 'amount', 'reason'],
        'subscription_activated'  => ['plan', 'start_date', 'end_date'],
        'subscription_renewed'    => ['plan', 'end_date'],
        'renewal_reminder_manual' => ['plan', 'end_date', 'days'],
        'renewal_reminder_auto'   => ['plan', 'end_date', 'days', 'amount'],
        'grace_started'           => ['plan', 'end_date', 'grace_end'],
        'subscription_expired'    => ['plan', 'end_date'],
        'subscription_cancelled'  => ['plan', 'end_date'],
        'payment_failed'          => ['plan', 'amount', 'reason', 'retry_date'],
        'auto_renew_stopped'      => ['plan', 'amount', 'reason', 'end_date'],
        'receipt'                 => ['receipt_number', 'plan', 'amount', 'description'],
        'donation_receipt'        => ['receipt_number', 'amount'],
    ];

    private const COMMON_TAGS = ['name', 'username', 'sitename', 'siteurl', 'link'];

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $this->registerMailTemplates($db);

        if ($type !== 'install' && $type !== 'discover_install') {
            return true;
        }

        foreach (self::COLUMN_REPAIRS as [$table, $column, $alter]) {
            $exists = $db->setQuery(
                'SHOW COLUMNS FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName('Field') . ' = ' . $db->quote($column)
            )->loadResult();

            if (!$exists) {
                $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ' . $alter)->execute();
            }
        }

        foreach (self::NULLABLE_REPAIRS as [$table, $column, $alter]) {
            $info = $db->setQuery(
                'SHOW COLUMNS FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName('Field') . ' = ' . $db->quote($column)
            )->loadObject();

            if ($info !== null && $info->Null === 'NO') {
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
    /**
     * Adds missing templates (INSERT IGNORE keeps an administrator's edits and language variants) and refreshes the
     * tag list of the default rows, so tags added by an upgrade become available in the editor.
     */
    private function registerMailTemplates(DatabaseInterface $db): void
    {
        foreach (self::TEMPLATES as $suffix => $tags) {
            $key    = strtoupper($suffix);
            $params = (string) json_encode(['tags' => array_merge(self::COMMON_TAGS, $tags)]);
            $db->setQuery(
                'INSERT IGNORE INTO ' . $db->quoteName('#__mail_templates')
                . ' (template_id, extension, language, subject, body, htmlbody, attachments, params) VALUES ('
                . implode(', ', [
                    $db->quote('com_jsm.' . $suffix),
                    $db->quote('com_jsm'),
                    $db->quote(''),
                    $db->quote('COM_JSM_MAIL_' . $key . '_SUBJECT'),
                    $db->quote('COM_JSM_MAIL_' . $key . '_BODY'),
                    $db->quote(''),
                    $db->quote(''),
                    $db->quote($params),
                ]) . ')'
            )->execute();
            $db->setQuery(
                $db->createQuery()->update($db->quoteName('#__mail_templates'))
                    ->set($db->quoteName('params') . ' = ' . $db->quote($params))
                    ->where([$db->quoteName('template_id') . ' = ' . $db->quote('com_jsm.' . $suffix), $db->quoteName('language') . ' = ' . $db->quote('')])
            )->execute();
        }
    }
};
