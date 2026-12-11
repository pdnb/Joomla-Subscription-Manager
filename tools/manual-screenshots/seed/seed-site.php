<?php

/**
 * Prepares the local manual site (fake data only) before the com_membership migration runs.
 *
 *   php seed-site.php --site=D:\laragon\www\jsm-manual --src-db=jsm_manual_src
 *
 * - Joomla groups 13 Regular / 14 Student (same ids as AsianPA)
 * - renames the admin account, sets the member password (env MANUAL_PASS) on every fake account
 * - fake members (Joomla users) and a fake com_membership source database for migrate.php
 * - AsianPA's user settings (self-registration, no activation), a member menu, 2C2P configured with dummy keys
 *
 * Every name, e-mail and transaction in here is invented. Never point this at a real site.
 */

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Menu as MenuTable;
use Joomla\CMS\Table\Usergroup;
use Joomla\CMS\User\UserHelper;

$opt  = getopt('', ['site:', 'src-db:']);
$site = rtrim(str_replace('\\', '/', $opt['site'] ?? ''), '/');
$src  = $opt['src-db'] ?? 'jsm_manual_src';
$pass = getenv('MANUAL_PASS') ?: '';

if (!str_contains($site, 'jsm-manual') || $pass === '') {
    fwrite(STDERR, "usage: MANUAL_PASS=... php seed-site.php --site=<path to jsm-manual> [--src-db=jsm_manual_src]\n");
    exit(1);
}

define('_JEXEC', 1);
define('JPATH_BASE', $site);
require_once JPATH_BASE . '/includes/defines.php';
require_once JPATH_BASE . '/includes/framework.php';

$container = Factory::getContainer();
$container->alias('session', 'session.cli')->alias('JSession', 'session.cli')
    ->alias(\Joomla\CMS\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\Session::class, 'session.cli')
    ->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
Factory::$application = $container->get(\Joomla\Console\Application::class);
Factory::$application->createExtensionNamespaceMap();

$db = Factory::getContainer()->get('DatabaseDriver');
$p  = $db->getPrefix();

// ---------------------------------------------------------------- user groups 13 Regular / 14 Student
foreach ([13 => 'Regular', 14 => 'Student'] as $id => $title) {
    if ((int) $db->setQuery("SELECT COUNT(*) FROM {$p}usergroups WHERE id = $id")->loadResult()) {
        continue;
    }
    $db->setQuery("ALTER TABLE {$p}usergroups AUTO_INCREMENT = $id")->execute();
    $g = new Usergroup($db);
    $g->bind(['parent_id' => 2, 'title' => $title]);
    $g->store() || throw new RuntimeException($g->getError());
    if ((int) $g->id !== $id) {
        throw new RuntimeException("group $title got id {$g->id}, expected $id");
    }
    echo "group $id $title\n";
}
(new Usergroup($db))->rebuild();

// ---------------------------------------------------------------- accounts
$hash = UserHelper::hashPassword($pass);
$db->setQuery("UPDATE {$p}users SET name = 'APA Secretariat', username = 'apaadmin', email = 'secretariat@apa.example', password = " . $db->quote($hash) . " WHERE username IN ('jsmadmin','apaadmin')")->execute();

// [first, last, country, J3 plan, plan_end, status, payment_status, created]
// J3 plans: 1-3 / 10-12 Student 1..6 years, 4-9 Regular 1..6 years
$people = [
    ['Somchai',  'Rattanakul',  'TH', 6,  '2028-03-31', 'active',  'Success', '2025-04-01 10:12:00'],
    ['Nguyen',   'Thi Hoa',     'VN', 3,  '2027-08-15', 'active',  'Success', '2024-08-16 09:40:00'],
    ['Aiko',     'Morikawa',    'JP', 4,  '2026-12-24', 'active',  'Success', '2025-12-25 14:05:00'],
    ['Rahul',    'Venkatesan',  'IN', 6,  '2029-01-31', 'active',  'Success', '2026-02-01 08:30:00'],
    ['Dewi',     'Kartikasari', 'ID', 3,  '2028-06-30', 'active',  'Success', '2025-07-01 11:00:00'],
    ['Malee',    'Srisuwan',    'TH', 4,  '2027-01-05', 'active',  'Success', '2026-01-06 16:20:00'],
    ['Kenji',    'Hashimura',   'JP', 9,  '2031-05-31', 'active',  'Success', '2025-06-01 13:45:00'],
    ['Farah',    'Ismadi',      'MY', 1,  '2026-02-28', 'expired', 'Success', '2025-03-01 10:00:00'],
    ['Bayu',     'Pranoto',     'ID', 6,  '2026-10-31', 'active',  'Success', '2023-11-01 09:15:00'],
    ['Lin',      'Wei Ting',    'TW', 3,  '2027-04-30', 'active',  'Success', '2024-05-01 12:10:00'],
    ['Arjun',    'Pillai',      'IN', 4,  '2025-09-30', 'expired', 'Success', '2024-10-01 15:00:00'],
    ['Thida',    'Win Myint',   'MM', 1,  '2027-07-31', 'active',  'Success', '2026-08-01 10:25:00'],
    ['Park',     'Ji-yeon',     'KR', 6,  '2028-11-30', 'active',  'Success', '2025-12-01 09:00:00'],
    ['Pimchanok','Thongdee',    'TH', 3,  '2027-02-15', 'active',  'Success', '2024-02-16 10:40:00'],
    ['Hassan',   'Qureshi',     'PK', 5,  '2027-10-31', 'active',  'Success', '2025-11-01 17:30:00'],
    ['Maria',    'Dela Cruz',   'PH', 4,  '2026-06-30', 'expired', 'Success', '2025-07-01 08:45:00'],
    ['Sokha',    'Chhim',       'KH', 3,  '2027-09-30', 'active',  'Success', '2024-10-01 11:35:00'],
    ['Anan',     'Phromma',     'TH', 6,  '2029-06-30', 'active',  'Success', '2026-07-01 13:00:00'],
    ['Yuki',     'Sakamoto',    'JP', 4,  '2026-12-31', 'pending', 'Pending', '2026-12-08 19:12:00'],
    ['Tran',     'Van Minh',    'VN', 1,  '2026-12-31', 'pending', 'Fail',    '2026-12-02 21:05:00'],
];

$users = [];
foreach ($people as $i => [$first, $last]) {
    $username = strtolower($first . '.' . str_replace([' ', '-'], '', $last));
    $email    = $username . '@example.org';
    $existing = (int) $db->setQuery("SELECT id FROM {$p}users WHERE username = " . $db->quote($username))->loadResult();
    if (!$existing) {
        $u = (object) [
            'name' => "$first $last", 'username' => $username, 'email' => $email, 'password' => $hash,
            'block' => 0, 'sendEmail' => 0, 'registerDate' => '2023-01-01 00:00:00', 'lastvisitDate' => null,
            'activation' => '', 'params' => '{}', 'requireReset' => 0, 'resetCount' => 0,
        ];
        $db->insertObject("{$p}users", $u, 'id');
        $existing = (int) $u->id;
        $db->setQuery("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ($existing, 2)")->execute();
    }
    $users[$i] = $existing;
}
// A registered member with no membership yet (used by the member manual's subscribe walk-through).
foreach ([['Chayanin', 'Boonmee']] as [$first, $last]) {
    $username = strtolower("$first.$last");
    if (!(int) $db->setQuery("SELECT id FROM {$p}users WHERE username = " . $db->quote($username))->loadResult()) {
        $u = (object) ['name' => "$first $last", 'username' => $username, 'email' => "$username@example.org", 'password' => $hash,
            'block' => 0, 'sendEmail' => 0, 'registerDate' => '2026-12-01 00:00:00', 'lastvisitDate' => null, 'activation' => '',
            'params' => '{}', 'requireReset' => 0, 'resetCount' => 0];
        $db->insertObject("{$p}users", $u, 'id');
        $db->setQuery("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ({$u->id}, 2)")->execute();
    }
}
echo count($users) . " fake members\n";

// ---------------------------------------------------------------- fake com_membership source database
$schema = file_get_contents(__DIR__ . '/j3-schema.sql');
$db->setQuery("DROP DATABASE IF EXISTS `$src`")->execute();
$db->setQuery("CREATE DATABASE `$src` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")->execute();
$db->select($src);
foreach (array_filter(array_map('trim', explode(';', $schema))) as $sql) {
    $db->setQuery($sql)->execute();
}
// AsianPA's J3 plan list (titles, USD and THB prices, group, published) — business data, no personal data.
$plans = [
    [1, '1 Year Student Membership', 'student', 1, 10, 350, 14, 0], [2, '2 Years Student Membership', 'student', 2, 20, 700, 14, 0],
    [3, '3 Years Student Membership', 'student', 3, 25, 875, 14, 1], [4, '1 Year Regular Membership', 'regular', 1, 30, 1050, 13, 0],
    [5, '2 Years Regular Membership', 'regular', 2, 60, 2100, 13, 0], [6, '3 Years Regular Membership', 'regular', 3, 75, 2625, 13, 1],
    [7, '4 Years Regular Membership', 'regular', 4, 110, 3850, 13, 0], [8, '5 Years Regular Membership', 'regular', 5, 130, 4550, 13, 0],
    [9, '6 Years Regular Membership', 'regular', 6, 170, 5950, 13, 0], [10, '4 Years Student Membership', 'student', 4, 75, 2625, 14, 0],
    [11, '5 Years Student Membership', 'student', 5, 95, 3325, 14, 0], [12, '6 Years Student Membership', 'student', 6, 110, 3850, 14, 0],
];
foreach ($plans as $i => [$id, $title, $type, $years, $usd, $thb, $gid, $pub]) {
    $db->setQuery("INSERT INTO v4um0_membership_plans (id,title,alias,description,type,period_year,price,price_baht,group_id,published,ordering) VALUES ("
        . implode(',', [$id, $db->quote($title), $db->quote(strtolower(str_replace(' ', '-', $title))), "''", $db->quote($type), $years, $usd, $thb, $gid, $pub, $i + 1]) . ')')->execute();
}
$price = array_column($plans, 4, 0);
foreach ($people as $i => [, , , $plan, $end, $status, $ps, $created]) {
    $sid = 1001 + $i;
    // $created is Bangkok wall time; J3 stored create_date in UTC, 2C2P reports Bangkok time.
    $local      = new DateTimeImmutable($created, new DateTimeZone('Asia/Bangkok'));
    $createdUtc = $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $db->setQuery("INSERT INTO v4um0_membership_subscriptions (id,user_id,plan_id,plan_end,price,status,payment,payment_status,notes,published,create_date) VALUES ("
        . implode(',', [$sid, $users[$i], $plan, $db->quote($end), $price[$plan], $db->quote($status), "'2C2P'", $db->quote($ps), "''", 1, $db->quote($createdUtc)]) . ')')->execute();
    if ($ps !== 'Success') {
        continue;
    }
    $when = $local->modify('-2 minutes'); // paid just before J3 recorded the subscription
    $inq  = [
        'invoiceNo' => "APA-$sid", 'tranRef' => (string) (9100000 + $sid * 7), 'respCode' => '0000', 'transactionDateTime' => $when->format('YmdHis'),
        'amount' => $price[$plan] * 35, 'fxAmount' => $price[$plan], 'fxRate' => 35, 'channelCode' => 'VI', 'agentCode' => 'KBANK',
        'cardType' => 'CREDIT', 'cardNo' => '411111XXXXXX' . str_pad((string) (1000 + $i * 37 % 9000), 4, '0'), 'issuerBank' => 'TEST BANK',
        'approvalCode' => (string) (700000 + $i * 13), 'referenceNo' => (string) (5500000 + $sid),
    ];
    $db->setQuery("INSERT INTO v4um0_membership_2c2p_items (v4_inquiry,refer_key,invoice_no,created) VALUES ("
        . $db->quote(json_encode($inq)) . ',' . $db->quote("APA-$sid") . ',' . $db->quote("APA-$sid") . ',' . $db->quote($createdUtc) . ')')->execute();
}
$db->select(Factory::getApplication()->get('db'));
echo "source db $src ready\n";

// ---------------------------------------------------------------- AsianPA user settings: self-registration, no activation
$params = json_decode((string) $db->setQuery("SELECT params FROM {$p}extensions WHERE element = 'com_users'")->loadResult(), true);
$params = array_merge($params, ['allowUserRegistration' => '1', 'useractivation' => '0', 'mail_to_admin' => '0', 'minimum_length' => '8']);
$db->setQuery("UPDATE {$p}extensions SET params = " . $db->quote(json_encode($params)) . " WHERE element = 'com_users'")->execute();

// Site title instead of the Cassiopeia logo text.
$tp = json_decode((string) $db->setQuery("SELECT params FROM {$p}template_styles WHERE template = 'cassiopeia' AND client_id = 0")->loadResult(), true);
$tp = array_merge($tp, ['brand' => '1', 'siteTitle' => 'Asian Population Association', 'siteDescription' => 'Membership']);
$db->setQuery("UPDATE {$p}template_styles SET params = " . $db->quote(json_encode($tp)) . " WHERE template = 'cassiopeia' AND client_id = 0")->execute();

// ---------------------------------------------------------------- 2C2P with dummy sandbox keys (the manual stops at the pay button)
$pp = ['merchant_id' => 'JT01', 'secret_key' => 'manual-dummy-secret-not-real', 'mode' => 'sandbox', 'currencies' => 'USD', 'payment_channels' => '', 'locale' => 'en', 'api_version' => '4.3'];
$db->setQuery("UPDATE {$p}extensions SET enabled = 1, params = " . $db->quote(json_encode($pp)) . " WHERE folder = 'jsmpayment' AND element = 'twoctwop'")->execute();

// ---------------------------------------------------------------- member menu
$cid = (int) $db->setQuery("SELECT extension_id FROM {$p}extensions WHERE element = 'com_jsm' AND type = 'component'")->loadResult();
$items = [
    ['Membership Plans', 'membership-plans', 'index.php?option=com_jsm&view=plans', 1],
    ['My Membership', 'my-membership', 'index.php?option=com_jsm&view=member', 2],
    ['My Orders', 'my-orders', 'index.php?option=com_jsm&view=orders', 2],
    ['My Payments', 'my-payments', 'index.php?option=com_jsm&view=payments', 2],
    ['Billing Profile', 'billing-profile', 'index.php?option=com_jsm&view=profile', 2],
    ['Your Profile', 'your-profile', 'index.php?option=com_users&view=profile', 2],
    // Hidden from navigation. Without a Registration menu item Joomla renders the login module's
    // "Create an account" page with the Home item's settings, so its heading reads "Home".
    ['Create an account', 'create-an-account', 'index.php?option=com_users&view=registration', 1, '{"menu_show":0}'],
];
$usersCid = (int) $db->setQuery("SELECT extension_id FROM {$p}extensions WHERE element = 'com_users' AND type = 'component'")->loadResult();
foreach ($items as $item) {
    [$title, $alias, $link, $access, $params] = $item + [4 => '{}'];
    if ((int) $db->setQuery("SELECT COUNT(*) FROM {$p}menu WHERE alias = " . $db->quote($alias) . ' AND client_id = 0')->loadResult()) {
        continue;
    }
    $m = new MenuTable($db);
    $m->setLocation(1, 'last-child');
    $m->bind([
        'menutype' => 'mainmenu', 'title' => $title, 'alias' => $alias, 'link' => $link, 'type' => 'component', 'published' => 1,
        'parent_id' => 1, 'component_id' => str_contains($link, 'com_users') ? $usersCid : $cid, 'access' => $access, 'language' => '*',
        'params' => $params, 'client_id' => 0, 'home' => 0, 'img' => '', 'browserNav' => 0,
    ]);
    ($m->check() && $m->store()) || throw new RuntimeException($m->getError());
    echo "menu $title\n";
}
echo "done\n";
