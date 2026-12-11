<?php

declare(strict_types=1);

namespace Jsm\Tests\Integration;

use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\TestCase;

/**
 * Loads the real install SQL into an isolated MySQL database (prefix jt_) for every test class.
 * Skips if MySQL is unreachable.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected static DatabaseInterface $db;

    public static function setUpBeforeClass(): void
    {
        $name = (string) getenv('JSM_TEST_DB_NAME');

        if (!preg_match('/^[a-z0-9_]+_test$/', $name)) {
            self::fail('JSM_TEST_DB_NAME must end with _test to protect real databases');
        }

        try {
            $server = new \mysqli((string) getenv('JSM_TEST_DB_HOST'), (string) getenv('JSM_TEST_DB_USER'), (string) getenv('JSM_TEST_DB_PASS'));
        } catch (\mysqli_sql_exception $e) {
            self::markTestSkipped('MySQL not available: ' . $e->getMessage());
        }

        $server->query('DROP DATABASE IF EXISTS `' . $name . '`');
        $server->query('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $server->close();

        /** @var DatabaseDriver $db */
        $db = (new DatabaseFactory())->getDriver('mysqli', [
            'host'     => (string) getenv('JSM_TEST_DB_HOST'),
            'user'     => (string) getenv('JSM_TEST_DB_USER'),
            'password' => (string) getenv('JSM_TEST_DB_PASS'),
            'database' => $name,
            'prefix'   => 'jt_',
        ]);

        // Minimal stand-in for Joomla's #__users (identity table owned by Joomla core).
        $db->setQuery('CREATE TABLE `jt_users` (`id` int NOT NULL AUTO_INCREMENT, `name` varchar(400) NOT NULL, `username` varchar(150) NOT NULL DEFAULT "", `email` varchar(100) NOT NULL, `block` tinyint NOT NULL DEFAULT 0, `sendEmail` tinyint NOT NULL DEFAULT 0, `registerDate` datetime NULL, `lastvisitDate` datetime NULL, `params` text NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        // Joomla custom fields: receipts read the payer's Affiliation and Country from here.
        $db->setQuery('CREATE TABLE `jt_fields` (`id` int NOT NULL AUTO_INCREMENT, `context` varchar(255) NOT NULL, `name` varchar(255) NOT NULL, `state` tinyint NOT NULL DEFAULT 1, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE `jt_fields_values` (`field_id` int NOT NULL, `item_id` varchar(255) NOT NULL, `value` text) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE `jt_usergroups` (`id` int unsigned NOT NULL AUTO_INCREMENT, `title` varchar(100) NOT NULL DEFAULT "", PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE `jt_user_usergroup_map` (`user_id` int unsigned NOT NULL DEFAULT 0, `group_id` int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`user_id`, `group_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE `jt_categories` (`id` int NOT NULL AUTO_INCREMENT, `title` varchar(255) NOT NULL, `extension` varchar(50) NOT NULL DEFAULT "com_jsm", `parent_id` int NOT NULL DEFAULT 0, `lft` int NOT NULL DEFAULT 0, `rgt` int NOT NULL DEFAULT 0, `level` int NOT NULL DEFAULT 1, `published` tinyint NOT NULL DEFAULT 1, PRIMARY KEY (`id`)) ENGINE=InnoDB')->execute();
        $db->setQuery('CREATE TABLE `jt_content` (`id` int NOT NULL AUTO_INCREMENT, `catid` int NOT NULL DEFAULT 0, `title` varchar(255) NOT NULL, `introtext` mediumtext NOT NULL, `fulltext` mediumtext NOT NULL, `state` tinyint NOT NULL DEFAULT 1, PRIMARY KEY (`id`), KEY `idx_catid` (`catid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')->execute();
        $db->setQuery('CREATE TABLE `jt_menu` (`id` int NOT NULL AUTO_INCREMENT, `client_id` tinyint NOT NULL DEFAULT 0, `title` varchar(255) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB')->execute();
        $db->setQuery('CREATE TABLE `jt_modules` (`id` int NOT NULL AUTO_INCREMENT, `client_id` tinyint NOT NULL DEFAULT 0, `title` varchar(100) NOT NULL, `module` varchar(50) NOT NULL DEFAULT "mod_custom", `position` varchar(50) NOT NULL DEFAULT "", `published` tinyint NOT NULL DEFAULT 1, PRIMARY KEY (`id`)) ENGINE=InnoDB')->execute();
        $db->setQuery('CREATE TABLE `jt_viewlevels` (`id` int unsigned NOT NULL AUTO_INCREMENT, `title` varchar(100) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB')->execute();
        $db->setQuery("INSERT INTO `jt_viewlevels` (id, title) VALUES (1, 'Public'), (2, 'Registered'), (3, 'Special')")->execute();

        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/src/com_jsm/admin/sql/install.mysql.utf8.sql');

        foreach (DatabaseDriver::splitSql($sql) as $statement) {
            if (trim($statement) !== '' && !str_starts_with(trim($statement), '--')) {
                $db->setQuery($db->replacePrefix($statement))->execute();
            }
        }

        static::$db = $db;
    }

    /** @param array<string,scalar|null> $row */
    protected static function insert(string $table, array $row): int
    {
        $obj = (object) $row;
        static::$db->insertObject($table, $obj, 'id');

        return (int) $obj->id;
    }
}
