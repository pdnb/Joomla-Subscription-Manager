<?php

/**
 * Automated installation lifecycle test for pkg_jsm against a real Joomla 6 site.
 *
 *   php tests/Install/install-test.php --joomla=D:/laragon/www/joomla --url=http://joomla.test \
 *       [--php=D:/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe] [--reset] [--from=<older pkg_jsm zip>]
 *
 * --reset  uninstalls JSM and DROPS all #__jsm_* tables first so the run starts from a clean install.
 *          Use it only on a disposable test site.
 * --from   installs this older package first, so the main install is a real upgrade from that release.
 *
 * Exit code 0 = all checks passed.
 */

declare(strict_types=1);

$opts = getopt('', ['joomla:', 'url:', 'php::', 'reset', 'from::']);

if (empty($opts['joomla']) || empty($opts['url'])) {
    fwrite(STDERR, "Usage: php tests/Install/install-test.php --joomla=<site path> --url=<site url> [--php=<php binary>] [--reset]\n");
    exit(2);
}

$root    = dirname(__DIR__, 2);
$site    = rtrim(str_replace('\\', '/', $opts['joomla']), '/');
$url     = rtrim($opts['url'], '/');
$php     = $opts['php'] ?? PHP_BINARY;
$reset   = isset($opts['reset']);
final class Tally
{
    public static int $passed = 0;
    public static int $failed = 0;
}

function check(bool $ok, string $label, string $detail = ''): void
{
    $ok ? Tally::$passed++ : Tally::$failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $label . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

function step(string $title): void
{
    echo "\n== {$title}\n";
}

/**
 * Reads DB settings from configuration.php without executing it.
 *
 * @return array<string,string>
 */
function siteConfig(string $site): array
{
    $src = (string) file_get_contents($site . '/configuration.php');
    $out = [];

    foreach (['host', 'user', 'password', 'db', 'dbprefix'] as $key) {
        if (!preg_match('/public \$' . $key . " = '((?:[^'\\\\]|\\\\.)*)';/", $src, $m)) {
            throw new RuntimeException("Cannot read \${$key} from configuration.php");
        }
        $out[$key] = stripcslashes($m[1]);
    }

    return $out;
}

/** @return array{0:int,1:string} */
function joomlaCli(string $php, string $site, string $args): array
{
    $cmd = escapeshellarg($php) . ' ' . escapeshellarg($site . '/cli/joomla.php') . ' ' . $args . ' -n --no-ansi 2>&1';
    exec($cmd, $output, $code);

    return [$code, implode("\n", $output)];
}

function buildZip(string $srcDir, string $out): void
{
    // Reuse build/build.php logic by invoking it on a given src tree.
    $buildRoot = dirname($srcDir);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($buildRoot . '/build/build.php') . ' 2>&1', $o, $code);

    if ($code !== 0) {
        throw new RuntimeException("Build failed:\n" . implode("\n", $o));
    }

    copy($buildRoot . '/dist/pkg_jsm.zip', $out);
}

function rcopy(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

    foreach ($it as $f) {
        $target = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
        $f->isDir() ? @mkdir($target, 0777, true) : copy($f->getPathname(), $target);
    }
}

/**
 * One HTTP request through the stream wrapper. Headers come from stream_get_meta_data(), which works the same on
 * PHP 8.3 and 8.4+ ($http_response_header is only filled when named literally, and is deprecated in 8.5).
 *
 * @param array<string, mixed> $http stream context "http" options
 * @return array{0: string, 1: list<string>} body, response headers (status line first)
 */
function fetch(string $url, array $http): array
{
    $fh = @fopen($url, 'r', false, stream_context_create(['http' => $http + ['follow_location' => 0, 'ignore_errors' => true, 'timeout' => 20]]));

    if ($fh === false) {
        return ['', []];
    }

    $headers = stream_get_meta_data($fh)['wrapper_data'] ?? [];
    $body    = (string) stream_get_contents($fh);
    fclose($fh);

    return [$body, array_values(array_filter($headers, 'is_string'))];
}

/** @return array{0:int,1:string,2:string} */
function httpStatus(string $url): array
{
    [, $headers] = fetch($url, ['method' => 'GET']);
    $status  = isset($headers[0]) && preg_match('/\s(\d{3})\s?/', $headers[0], $m) ? (int) $m[1] : 0;
    $loc     = '';
    $cache   = '';

    foreach ($headers as $h) {
        if (stripos($h, 'Location:') === 0) {
            $loc = trim(substr($h, 9));
        }
        if (stripos($h, 'Cache-Control:') === 0) {
            $cache = trim(substr($h, 14));
        }
    }

    return [$status, $loc, $cache];
}

/**
 * One POST, no redirects followed.
 *
 * @param list<string> $headers
 * @return array{status: int, body: string}
 */
function httpPost(string $url, string $body, array $headers = []): array
{
    [$resp, $head] = fetch($url, ['method' => 'POST', 'header' => implode("\r\n", array_merge(['Content-Type: application/json'], $headers)), 'content' => $body]);

    return ['status' => isset($head[0]) && preg_match('/\s(\d{3})\s?/', $head[0], $m) ? (int) $m[1] : 0, 'body' => $resp];
}

/**
 * GET with redirects followed (max 5). Returns final status, body, URL and the hop list.
 *
 * @return array{status:int, body:string, url:string, hops:list<string>}
 */
function httpGet(string $base, string $url): array
{
    $hops = [];

    for ($i = 0; $i < 5; $i++) {
        [$body, $headers] = fetch($url, ['method' => 'GET']);
        $status  = isset($headers[0]) && preg_match('/\s(\d{3})\s?/', $headers[0], $m) ? (int) $m[1] : 0;
        $hops[]  = $status . ' ' . $url;
        $loc     = '';

        foreach ($headers as $h) {
            if (stripos($h, 'Location:') === 0) {
                $loc = trim(substr($h, 9));
            }
        }

        if (!\in_array($status, [301, 302, 303, 307, 308], true) || $loc === '') {
            return ['status' => $status, 'body' => $body, 'url' => $url, 'hops' => $hops];
        }

        $url = str_starts_with($loc, 'http') ? $loc : rtrim($base, '/') . '/' . ltrim($loc, '/');
    }

    return ['status' => 0, 'body' => '', 'url' => $url, 'hops' => $hops];
}

$cfg = siteConfig($site);
$p   = $cfg['dbprefix'];
$db  = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['db']);
$db->set_charset('utf8mb4');

$one   = static fn (string $sql) => ($r = $db->query($sql)) && ($row = $r->fetch_row()) ? $row[0] : null;
$extId = static fn (string $element) => $one("SELECT extension_id FROM {$p}extensions WHERE element = '" . $db->real_escape_string($element) . "'");
$jsmTables = static fn (): int => (int) $one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . $db->real_escape_string(str_replace('_', '\\_', $p) . 'jsm\\_') . "%'");
$schema = static fn () => $one("SELECT s.version_id FROM {$p}schemas s JOIN {$p}extensions e USING (extension_id) WHERE e.element = 'com_jsm'");
$hasIndex = static fn (string $table, string $index): bool => (int) $one("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}{$table}' AND INDEX_NAME = '" . $db->real_escape_string($index) . "'") > 0;
$hasColumn = static fn (string $table, string $column): bool => (int) $one("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}{$table}' AND COLUMN_NAME = '" . $db->real_escape_string($column) . "'") > 0;
$hasTable = static fn (string $table): bool => (int) $one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}" . $db->real_escape_string($table) . "'") > 0;
$hasFk = static fn (string $name): bool => (int) $one("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = '" . $db->real_escape_string($name) . "'") > 0;
$menus  = static fn (): int => (int) $one("SELECT COUNT(*) FROM {$p}menu WHERE client_id = 1 AND (link LIKE 'index.php?option=com_jsm%' OR link LIKE '%component=com_jsm%' OR link LIKE '%extension=com_jsm%')");

$version = (string) simplexml_load_file($root . '/src/pkg_jsm.xml')->version;
$work    = sys_get_temp_dir() . '/jsm-install-test-' . bin2hex(random_bytes(4));
@mkdir($work, 0777, true);

echo "JSM install lifecycle test — package {$version}\nSite: {$site} ({$url}), DB {$cfg['db']} prefix {$p}\n";

// ---------------------------------------------------------------------------
step('Build');
$zip = $work . '/pkg_jsm.zip';
buildZip($root . '/src', $zip);
check(is_file($zip), 'pkg_jsm.zip built', (string) filesize($zip) . ' bytes');

// ---------------------------------------------------------------------------
if ($reset) {
    step('Reset (destructive, test site only)');

    if ($id = $extId('pkg_jsm')) {
        joomlaCli($php, $site, 'extension:remove ' . (int) $id);
    }

    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $res = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . str_replace('_', '\\_', $p) . "jsm\\_%'");

    foreach ($res->fetch_all() as [$t]) {
        $db->query('DROP TABLE `' . $t . '`');
    }

    $db->query('SET FOREIGN_KEY_CHECKS = 1');
    check($jsmTables() === 0, 'no #__jsm_* tables remain');
}

if (!empty($opts['from'])) {
    step('Install the previous release');
    [$code, $out] = joomlaCli($php, $site, 'extension:install --path=' . escapeshellarg((string) $opts['from']));
    check($code === 0 && str_contains($out, 'installed successfully'), 'previous release installed', $code === 0 ? '' : $out);
    $fromSchema = (string) $schema();
    check($fromSchema !== '' && version_compare($fromSchema, $version, '<'), 'previous schema ' . $fromSchema . ' is older than ' . $version);
}

$donationSchema = static function () use ($one, $p, $hasTable, $hasColumn, $hasIndex, $hasFk): bool {
    return $hasTable('jsm_donations') && $hasIndex('jsm_donations', 'idx_order') && $hasIndex('jsm_donations', 'idx_payment')
        && $hasFk('fk_jsm_donations_order') && $hasFk('fk_jsm_donations_payment')
        && $hasColumn('jsm_receipts', 'series') && $hasColumn('jsm_receipts', 'payer_tax_id') && $hasColumn('jsm_receipts', 'payer_address')
        && $hasIndex('jsm_receipts', 'idx_series_seq') && !$hasIndex('jsm_receipts', 'idx_seq')
        && $one("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}jsm_orders' AND COLUMN_NAME = 'member_id'") === 'YES'
        && (int) $one("SELECT COUNT(*) FROM {$p}jsm_sequences WHERE name = 'donation_receipt'") === 1;
};

$cleanInstall = $jsmTables() === 0 && !$extId('com_jsm');

// ---------------------------------------------------------------------------
step($cleanInstall ? 'Clean install' : (!empty($opts['from']) ? 'Upgrade from the previous release' : 'Install over existing JSM tables'));
[$code, $out] = joomlaCli($php, $site, 'extension:install --path=' . escapeshellarg($zip));
check($code === 0 && str_contains($out, 'installed successfully'), 'Joomla installer reports success', $code === 0 ? '' : $out);
check((bool) $extId('com_jsm') && (bool) $extId('pkg_jsm'), 'com_jsm and pkg_jsm registered');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE element = 'com_jsm'") === 1, 'com_jsm enabled');
check($jsmTables() === 26, '26 #__jsm_* tables', (string) $jsmTables());
check((int) $one("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$p}jsm\\_%' AND (ENGINE <> 'InnoDB' OR TABLE_COLLATION NOT LIKE 'utf8mb4%')") === 0, 'all tables InnoDB + utf8mb4');
check((int) $one("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME LIKE '{$p}jsm\\_%'") === 30, '30 foreign keys');
check($schema() === $version, 'schema version recorded', (string) $schema());
check($menus() === 19, '19 admin menu entries', (string) $menus());
check((int) $one("SELECT COUNT(*) FROM {$p}assets WHERE name = 'com_jsm'") === 1, 'ACL asset created');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'system' AND element = 'jsm'") === 1, 'plg_system_jsm installed and enabled');
check($hasIndex('jsm_plans', 'idx_catalog'), 'plan catalogue index present');
check($hasColumn('jsm_subscriptions', 'pending_plan_id') && $hasFk('fk_jsm_subscriptions_pending_plan'), 'scheduled plan change column and foreign key present (1.2.0)');
check($hasColumn('jsm_payments', 'instructions') && $hasColumn('jsm_transactions', 'idempotency_key') && $hasIndex('jsm_transactions', 'idx_idempotency') && $hasColumn('jsm_transactions', 'note') && $hasColumn('jsm_transactions', 'modified'), 'payment columns and refund idempotency index present (1.3.0)');
check($one("SELECT GROUP_CONCAT(CONCAT(plugin, ':', state) ORDER BY ordering, id) FROM {$p}jsm_payment_methods WHERE plugin IN ('bank', 'promptpay', 'gateway')") === 'bank:0,promptpay:0,gateway:0', 'three payment methods seeded unpublished', (string) $one("SELECT GROUP_CONCAT(CONCAT(plugin, ':', state)) FROM {$p}jsm_payment_methods"));
check((int) $one("SELECT COUNT(*) FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment' AND element IN ('bank', 'promptpay', 'gateway') AND enabled = 1") === 3, 'three jsmpayment plugins installed and enabled');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'content' AND element = 'jsm'") === 1, 'plg_content_jsm installed and enabled (1.4.0)');
check($hasTable('jsm_downloads') && $hasTable('jsm_download_logs') && $hasIndex('jsm_downloads', 'idx_token') && $hasFk('fk_jsm_download_logs_download'), 'protected download tables, token index and log foreign key present (1.4.0)');
check($hasTable('jsm_charge_attempts') && $hasTable('jsm_task_runs') && $hasIndex('jsm_charge_attempts', 'idx_idempotency') && $hasColumn('jsm_notifications', 'locked_until') && $hasIndex('jsm_notifications', 'idx_related'), 'renewal attempt, task run and notification queue schema present (1.5.0)');
check($hasTable('jsm_plan_usergroups') && $hasFk('fk_jsm_plan_usergroups_plan') && $hasIndex('jsm_plan_usergroups', 'idx_plan_group'), 'plan user group table present (1.8.0)');
check($one("SELECT CONCAT(plugin, ':', state) FROM {$p}jsm_payment_methods WHERE plugin = 'twoctwop'") === 'twoctwop:0' && (int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'twoctwop'") === 1, '2C2P plugin installed and enabled, its method seeded unpublished (1.7.0)');
check($one("SELECT CONCAT(plugin, ':', state, ':', ordering) FROM {$p}jsm_payment_methods WHERE plugin = 'offline'") === 'offline:0:99', 'offline payment method seeded unpublished for staff grants (1.11.0)');
check($hasColumn('jsm_members', 'signup_plan_id') && $hasColumn('jsm_members', 'signup_plan_at'), 'registration plan columns present on the member table (1.12.0)');
check($donationSchema(), 'donation table, donation receipt series and sequence, and nullable order member present (1.13.0)');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'task' AND element = 'jsm'") === 1, 'plg_task_jsm installed and enabled (1.5.0)');
check((int) $one("SELECT COUNT(*) FROM {$p}mail_templates WHERE extension = 'com_jsm' AND language = '' AND subject LIKE 'COM\\_JSM\\_MAIL\\_%' AND params LIKE '%\"tags\"%'") === 17, '17 JSM mail templates registered with their tags', (string) $one("SELECT COUNT(*) FROM {$p}mail_templates WHERE extension = 'com_jsm'"));

foreach ([
    'administrator/components/com_jsm/services/provider.php',
    'administrator/components/com_jsm/access.xml',
    'administrator/components/com_jsm/config.xml',
    'administrator/components/com_jsm/fonts/DejaVuSansMono.ttf',
    'administrator/components/com_jsm/fonts/DejaVuSansMono-Bold.ttf',
    'administrator/components/com_jsm/fonts/DejaVuSansMono-Oblique.ttf',
    'administrator/components/com_jsm/fonts/DejaVu-LICENSE.txt',
    'administrator/components/com_jsm/fonts/THSarabunNew.ttf',
    'administrator/components/com_jsm/fonts/THSarabunNew-Bold.ttf',
    'administrator/components/com_jsm/fonts/THSarabunNew-Italic.ttf',
    'administrator/components/com_jsm/fonts/THSarabunNew-LICENSE.txt',
    'administrator/components/com_jsm/language/th-TH/com_jsm.ini',
    'components/com_jsm/src/Service/Router.php',
    'components/com_jsm/src/Dispatcher/Dispatcher.php',
    'components/com_jsm/tmpl/member/default.xml',
    'components/com_jsm/tmpl/plans/default.xml',
    'components/com_jsm/tmpl/plan/default.xml',
    'components/com_jsm/tmpl/profile/default.xml',
    'components/com_jsm/forms/profile.xml',
    'administrator/components/com_jsm/forms/plan.xml',
    'administrator/components/com_jsm/forms/filter_members.xml',
    'administrator/components/com_jsm/forms/coupon.xml',
    'administrator/components/com_jsm/forms/filter_subscriptions.xml',
    'administrator/components/com_jsm/forms/filter_orders.xml',
    'administrator/components/com_jsm/forms/filter_coupons.xml',
    'administrator/components/com_jsm/src/Service/CheckoutService.php',
    'administrator/components/com_jsm/tmpl/subscription/default.php',
    'components/com_jsm/tmpl/checkout/default.php',
    'components/com_jsm/tmpl/orders/default.xml',
    'components/com_jsm/tmpl/member/default_actions.php',
    'plugins/system/jsm/services/provider.php',
    'plugins/system/jsm/src/Extension/Jsm.php',
    'components/com_jsm/language/th-TH/com_jsm.ini',
    'media/com_jsm/joomla.asset.json',
    'media/com_jsm/css/site.css',
    'media/com_jsm/js/qr.js',
    'components/com_jsm/src/Controller/WebhookController.php',
    'components/com_jsm/tmpl/payment/default.php',
    'components/com_jsm/tmpl/payments/default.xml',
    'components/com_jsm/src/Controller/DonationController.php',
    'components/com_jsm/tmpl/donate/default.php',
    'components/com_jsm/tmpl/donate/default.xml',
    'administrator/components/com_jsm/forms/filter_donations.xml',
    'administrator/components/com_jsm/tmpl/donations/default.php',
    'administrator/components/com_jsm/src/Service/DonationService.php',
    'media/com_jsm/js/donate.js',
    'components/com_jsm/tmpl/paymentresult/default.php',
    'administrator/components/com_jsm/src/Service/PaymentService.php',
    'administrator/components/com_jsm/tmpl/payment/default.php',
    'plugins/jsmpayment/bank/services/provider.php',
    'plugins/jsmpayment/promptpay/src/Gateway/PromptPayPayload.php',
    'plugins/jsmpayment/gateway/src/Gateway/StripeCheckoutGateway.php',
    'plugins/jsmpayment/gateway/language/th-TH/plg_jsmpayment_gateway.ini',
    'plugins/jsmpayment/twoctwop/src/Gateway/TwoCTwoPGateway.php',
    'plugins/jsmpayment/twoctwop/language/th-TH/plg_jsmpayment_twoctwop.ini',
    'components/com_jsm/src/Controller/ReturnController.php',
    'plugins/content/jsm/src/Extension/Jsm.php',
    'plugins/content/jsm/language/th-TH/plg_content_jsm.ini',
    'plugins/task/jsm/src/Extension/Jsm.php',
    'plugins/task/jsm/forms/jsmBatch.xml',
    'plugins/task/jsm/language/th-TH/plg_task_jsm.ini',
    'administrator/components/com_jsm/tmpl/notifications/default.php',
    'administrator/components/com_jsm/tmpl/automation/default.php',
    'administrator/components/com_jsm/src/Service/RenewalService.php',
    'administrator/components/com_jsm/src/Service/SubscriptionAccessService.php',
    'administrator/components/com_jsm/src/Access/AccessGate.php',
    'administrator/components/com_jsm/tmpl/accessrules/default.php',
    'administrator/components/com_jsm/tmpl/download/edit.php',
    'components/com_jsm/src/Controller/DownloadController.php',
    'components/com_jsm/tmpl/downloads/default.xml',
] as $file) {
    check(is_file($site . '/' . $file), 'file deployed: ' . $file);
}

$assets = json_decode((string) file_get_contents($site . '/media/com_jsm/joomla.asset.json'), true);
check(array_column($assets['assets'] ?? [], 'name') === ['com_jsm.admin', 'com_jsm.site', 'com_jsm.qr', 'com_jsm.donate'], 'Web Asset Manager registry lists com_jsm.admin, com_jsm.site, com_jsm.qr and com_jsm.donate');

step('HTTP: the donation page needs a login (1.13.0)');
$donate = httpGet($url, $url . '/index.php?option=com_jsm&view=donate');
check(str_contains($donate['url'], 'com_users') || str_contains($donate['url'], 'login'), 'donation page sends guests to login', implode(' -> ', $donate['hops']));
check(!str_contains($donate['body'], 'value="donation.submit"'), 'guests are not shown the donation form');

step('HTTP: payment pages and webhook endpoint');
$pay = httpGet($url, $url . '/index.php?option=com_jsm&view=payments');
check(str_contains($pay['url'], 'com_users') || str_contains($pay['url'], 'login'), 'payment history sends guests to login', implode(' -> ', $pay['hops']));
$hook = $url . '/index.php?option=com_jsm&task=webhook.receive&provider=';
$r    = httpPost($hook . 'gateway', '{"id":"evt_forged","type":"checkout.session.completed"}', ['Stripe-Signature: t=1,v1=00']);
check($r['status'] === 400 && str_contains($r['body'], 'rejected'), 'webhook reachable without login; unsigned event rejected with 400', $r['status'] . ' ' . substr($r['body'], 0, 120));
check((int) $one("SELECT COUNT(*) FROM {$p}jsm_webhook_events WHERE provider = 'gateway' AND status = 'rejected' AND signature_valid = 0 AND payload IS NULL") >= 1, 'rejected webhook logged without its payload');
$r = httpPost($hook . 'twoctwop', '{"payload":"e30.e30.AAAA"}', ['Content-Type: application/json']);
check($r['status'] === 400, 'unconfigured 2C2P refuses notifications (1.7.0)', (string) $r['status']);
$r = httpPost($hook . 'bank', '{}');
check($r['status'] === 404, 'manual methods expose no webhook', (string) $r['status']);
[$status] = httpStatus($hook . 'gateway');
check($status === 405, 'webhook refuses GET', (string) $status);
$db->query("DELETE FROM {$p}jsm_webhook_events WHERE event_id LIKE 'rejected:%'");

// ---------------------------------------------------------------------------
step('HTTP: protected downloads');
$dl = httpGet($url, $url . '/index.php?option=com_jsm&view=downloads');
check(str_contains($dl['url'], 'com_users') || str_contains($dl['url'], 'login'), 'downloads page sends guests to login', implode(' -> ', $dl['hops']));
$dlf = httpGet($url, $url . '/index.php?option=com_jsm&task=download.file&token=' . str_repeat('a', 32));
check((str_contains($dlf['url'], 'com_users') || str_contains($dlf['url'], 'login')) && !str_contains($dlf['body'], '%PDF'), 'download endpoint sends guests to login, never a file', implode(' -> ', $dlf['hops']));

// ---------------------------------------------------------------------------
step('HTTP: guest access to member portal');
// Follow Joomla's own non-SEF -> SEF redirect, stop at the first redirect that leaves the JSM route.
$next = $url . '/index.php?option=com_jsm&view=member';
$hops = [];

for ($i = 0; $i < 5; $i++) {
    [$status, $location] = httpStatus($next);
    $hops[] = $status . ' ' . $next;

    if (!\in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
        break;
    }

    $next = str_starts_with($location, 'http') ? $location : $url . '/' . ltrim($location, '/');

    if (str_contains($location, 'com_users') || str_contains($location, 'login')) {
        break;
    }
}

check(str_contains($next, 'com_users') || str_contains($next, 'login'), 'guest is redirected to the Joomla login', implode(' -> ', $hops) . ' -> ' . $next);
check(str_contains($next, 'return='), 'login redirect carries a return URL');
[$status] = httpStatus($url . '/index.php?option=com_jsm&view=doesnotexist');
check($status === 404 || $status === 500, 'unknown view is not served', (string) $status);

// ---------------------------------------------------------------------------
step('HTTP: public plan catalogue and member-only profile');
$tag     = 'Install Probe ' . bin2hex(random_bytes(3));
$now     = gmdate('Y-m-d H:i:s');
$mkPlan  = static function (string $title, int $state, int $access) use ($db, $p, $now): int {
    $alias = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $title)) . '-' . $state . '-' . $access;
    $db->query("INSERT INTO {$p}jsm_plans (title, alias, plan_type, price, currency, interval_unit, interval_count, state, access, language, created, modified)
        VALUES ('" . $db->real_escape_string($title) . "', '" . $db->real_escape_string($alias) . "', 'monthly', 199.00, 'THB', 'month', 1, {$state}, {$access}, '*', '{$now}', '{$now}')");

    return (int) $db->insert_id;
};
$pubId     = $mkPlan($tag . ' Public', 1, 1);
$draftId   = $mkPlan($tag . ' Draft', 0, 1);
$specialId = $mkPlan($tag . ' Special', 1, 3);
$db->query("INSERT INTO {$p}jsm_plan_features (plan_id, title, ordering, state) VALUES ({$pubId}, '" . $db->real_escape_string($tag) . " Feature', 1, 1)");

$list = httpGet($url, $url . '/index.php?option=com_jsm&view=plans');
check($list['status'] === 200, 'plan listing served to guests', implode(' -> ', $list['hops']));
check(str_contains($list['body'], $tag . ' Public') && str_contains($list['body'], $tag . ' Feature'), 'published public plan and its feature listed');
check(!str_contains($list['body'], $tag . ' Draft'), 'unpublished plan hidden');
check(!str_contains($list['body'], $tag . ' Special'), 'plan above guest access level hidden');
check(str_contains($list['body'], '199.00 THB'), 'price rendered from decimal storage');

$detail = httpGet($url, $url . '/index.php?option=com_jsm&view=plan&id=' . $pubId);
check($detail['status'] === 200 && str_contains($detail['body'], $tag . ' Public'), 'plan detail page served', implode(' -> ', $detail['hops']));
check(httpGet($url, $url . '/index.php?option=com_jsm&view=plan&id=' . $draftId)['status'] === 404, 'unpublished plan detail returns 404');
check(httpGet($url, $url . '/index.php?option=com_jsm&view=plan&id=' . $specialId)['status'] === 404, 'restricted plan detail returns 404 to guests');

$profile = httpGet($url, $url . '/index.php?option=com_jsm&view=profile');
check(str_contains($profile['url'], 'com_users') || str_contains($profile['url'], 'login'), 'profile page sends guests to login', implode(' -> ', $profile['hops']));

$db->query("DELETE FROM {$p}jsm_plans WHERE id IN ({$pubId}, {$draftId}, {$specialId})");

// ---------------------------------------------------------------------------
step('Upgrade with a probe migration');
$marker = 'install-test-' . bin2hex(random_bytes(4));
$db->query("INSERT INTO {$p}jsm_audit_logs (actor_type, action, entity_type, created) VALUES ('system', '{$marker}', 'install_test', UTC_TIMESTAMP())");

$probeRoot = $work . '/probe';
rcopy($root . '/src', $probeRoot . '/src');
rcopy($root . '/build', $probeRoot . '/build');
[$maj, $min, $pat] = array_map('intval', explode('.', $version)) + [0, 0, 0];
$probeVersion = $maj . '.' . $min . '.' . ($pat + 1);

foreach (['/src/com_jsm/jsm.xml', '/src/pkg_jsm.xml'] as $manifest) {
    $xml = (string) file_get_contents($probeRoot . $manifest);
    file_put_contents($probeRoot . $manifest, str_replace("<version>{$version}</version>", "<version>{$probeVersion}</version>", $xml));
}

file_put_contents(
    $probeRoot . "/src/com_jsm/admin/sql/updates/mysql/{$probeVersion}.sql",
    "ALTER TABLE `#__jsm_audit_logs` ADD INDEX `idx_install_probe` (`entity_type`, `action`);\n"
);

// ---------------------------------------------------------------------------
step('Scheduled tasks (Joomla scheduler CLI)');
$routines = ['jsm.subscriptions.expire', 'jsm.subscriptions.grace', 'jsm.renewals.reminders', 'jsm.renewals.orders', 'jsm.renewals.charge', 'jsm.payments.cleanup', 'jsm.notifications.send', 'jsm.notifications.retry', 'jsm.users.groups'];
$db->query("DELETE FROM {$p}jsm_task_runs");

foreach ($routines as $routine) {
    $db->query("INSERT INTO {$p}scheduler_tasks (title, type, execution_rules, cron_rules, state, next_execution, params, created) VALUES ('JSM install test', '" . $routine . "', '{\"rule-type\":\"interval-hours\",\"interval-hours\":\"1\"}', '{\"type\":\"interval\",\"exp\":\"PT1H\"}', 1, '2099-01-01 00:00:00', '{\"batch_size\":\"20\"}', UTC_TIMESTAMP())");
    $taskId = (int) $db->insert_id;

    foreach ([1, 2] as $run) {
        [$code, $out] = joomlaCli($php, $site, 'scheduler:run --id=' . $taskId);
        check($code === 0 && (int) $one("SELECT last_exit_code FROM {$p}scheduler_tasks WHERE id = " . $taskId) === 0, $routine . ' run ' . $run . ' exits OK', $out . ' exit ' . (string) $one("SELECT last_exit_code FROM {$p}scheduler_tasks WHERE id = " . $taskId));
    }

    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_task_runs WHERE routine = '" . $routine . "' AND status = 'ok' AND trigger_source = 'cli' AND finished IS NOT NULL") === 2, $routine . ': both runs recorded in the task history');
    $db->query("DELETE FROM {$p}scheduler_tasks WHERE id = " . $taskId);
}

// An administrator's choice to disable the plugin must survive upgrades.
$db->query("UPDATE {$p}extensions SET enabled = 0 WHERE type = 'plugin' AND folder = 'system' AND element = 'jsm'");
$probeZip = $work . '/pkg_jsm_probe.zip';
buildZip($probeRoot . '/src', $probeZip);
[$code, $out] = joomlaCli($php, $site, 'extension:install --path=' . escapeshellarg($probeZip));
check($code === 0, 'upgrade installer reports success', $code === 0 ? '' : $out);
check($schema() === $probeVersion, 'schema advanced to ' . $probeVersion, (string) $schema());
check((int) $one("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}jsm_audit_logs' AND INDEX_NAME = 'idx_install_probe'") > 0, 'update SQL applied');
check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = '{$marker}'") === 1, 'existing data kept across upgrade');
check($menus() === 19, 'menu entries not duplicated', (string) $menus());
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'system' AND element = 'jsm'") === 0, 'upgrade keeps an administrator-disabled plugin disabled');

// ---------------------------------------------------------------------------
step('Uninstall');
joomlaCli($php, $site, 'extension:remove ' . (int) $extId('com_jsm'));
check((bool) $extId('com_jsm'), 'removing com_jsm alone is blocked (blockChildUninstall)');

[$code, $out] = joomlaCli($php, $site, 'extension:remove ' . (int) $extId('pkg_jsm'));
check($code === 0 && !$extId('pkg_jsm') && !$extId('com_jsm'), 'package uninstalled', $code === 0 ? '' : $out);
check(str_contains($out, 'were kept'), 'retention warning shown');
check($menus() === 0, 'admin menu entries removed');
check(!$one("SELECT extension_id FROM {$p}extensions WHERE type = 'plugin' AND folder = 'system' AND element = 'jsm'"), 'plg_system_jsm removed with the package');
check((int) $one("SELECT COUNT(*) FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment'") === 0 && !is_dir($site . '/plugins/jsmpayment/gateway'), 'jsmpayment plugins removed with the package');
check((int) $one("SELECT COUNT(*) FROM {$p}jsm_payment_methods WHERE plugin IN ('bank', 'promptpay', 'gateway')") === 3, 'payment method rows retained');
check(!is_dir($site . '/administrator/components/com_jsm') && !is_dir($site . '/components/com_jsm') && !is_dir($site . '/media/com_jsm'), 'component and media files removed');
check($jsmTables() === 26, 'all 26 tables retained');
check(!$one("SELECT extension_id FROM {$p}extensions WHERE type = 'plugin' AND folder = 'content' AND element = 'jsm'") && !is_dir($site . '/plugins/content/jsm'), 'plg_content_jsm removed with the package');
check(!$one("SELECT extension_id FROM {$p}extensions WHERE type = 'plugin' AND folder = 'task' AND element = 'jsm'") && !is_dir($site . '/plugins/task/jsm'), 'plg_task_jsm removed with the package');
check((int) $one("SELECT COUNT(*) FROM {$p}mail_templates WHERE extension = 'com_jsm'") === 0, 'JSM mail templates removed');
check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = '{$marker}'") === 1, 'data retained');

// ---------------------------------------------------------------------------
step('Reinstall over retained data');
$db->query("ALTER TABLE {$p}jsm_audit_logs DROP INDEX idx_install_probe");
// Simulate tables retained from 1.0.0 (before the catalogue index existed).
$db->query("ALTER TABLE {$p}jsm_plans DROP INDEX idx_catalog");
// ... and from 1.1.0 (before scheduled plan changes).
$db->query("ALTER TABLE {$p}jsm_subscriptions DROP FOREIGN KEY fk_jsm_subscriptions_pending_plan, DROP INDEX idx_pending_plan, DROP COLUMN pending_plan_id");
// ... and from 1.2.0 (before payment instructions and refund idempotency).
$db->query("ALTER TABLE {$p}jsm_transactions DROP INDEX idx_idempotency, DROP COLUMN idempotency_key, DROP COLUMN note, DROP COLUMN modified");
$db->query("ALTER TABLE {$p}jsm_payments DROP COLUMN instructions");
// ... and from 1.3.0 (before protected downloads).
$db->query("DROP TABLE {$p}jsm_download_logs, {$p}jsm_downloads");
// ... and from 1.4.0 (before renewals and the notification queue).
$db->query("DROP TABLE {$p}jsm_charge_attempts, {$p}jsm_task_runs");
$db->query("ALTER TABLE {$p}jsm_notifications DROP INDEX idx_related, DROP COLUMN locked_until, DROP COLUMN modified");
// ... and from 1.11.0 (before the plan chosen on the registration form).
$db->query("ALTER TABLE {$p}jsm_members DROP COLUMN signup_plan_at, DROP COLUMN signup_plan_id");
// ... and from before 1.13.0 (before donations): one receipt series, and every order had a member.
$db->query("DROP TABLE {$p}jsm_donations");
$db->query("ALTER TABLE {$p}jsm_receipts DROP INDEX idx_series_seq, DROP COLUMN series, DROP COLUMN payer_tax_id, DROP COLUMN payer_address, ADD UNIQUE KEY idx_seq (seq)");
$db->query("DELETE FROM {$p}jsm_sequences WHERE name = 'donation_receipt'");
$db->query('SET FOREIGN_KEY_CHECKS = 0');
$db->query("ALTER TABLE {$p}jsm_orders MODIFY member_id int unsigned NOT NULL");
$db->query('SET FOREIGN_KEY_CHECKS = 1');
check(!$donationSchema(), 'retained tables simulated without the donation schema');
[$code, $out] = joomlaCli($php, $site, 'extension:install --path=' . escapeshellarg($zip));
check($code === 0, 'reinstall succeeds', $code === 0 ? '' : $out);
check($schema() === $version, 'schema version ' . $version, (string) $schema());
check($hasIndex('jsm_plans', 'idx_catalog'), 'postflight repaired the index missing from retained older tables');
check($hasColumn('jsm_subscriptions', 'pending_plan_id') && $hasFk('fk_jsm_subscriptions_pending_plan'), 'postflight repaired the 1.2.0 column and foreign key on retained 1.1.0 tables');
check($hasColumn('jsm_payments', 'instructions') && $hasColumn('jsm_transactions', 'idempotency_key') && $hasIndex('jsm_transactions', 'idx_idempotency') && $hasColumn('jsm_transactions', 'note') && $hasColumn('jsm_transactions', 'modified'), 'postflight repaired the 1.3.0 payment columns on retained 1.2.0 tables');
check((int) $one("SELECT COUNT(*) FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment' AND enabled = 1") === 4 && $one("SELECT COUNT(*) FROM {$p}jsm_payment_methods WHERE plugin = 'twoctwop'") === '1', 'payment plugins enabled again and the 2C2P method present after reinstall');
check($one("SELECT COUNT(*) FROM {$p}jsm_payment_methods WHERE plugin = 'offline'") === '1', 'offline method present once after reinstall');
check($hasTable('jsm_downloads') && $hasTable('jsm_download_logs'), 'download tables created on retained 1.3.0 tables');
check($hasTable('jsm_charge_attempts') && $hasTable('jsm_task_runs') && $hasFk('fk_jsm_charge_attempts_subscription') && $jsmTables() === 26, 'renewal tables created on retained 1.4.0 tables');
check($hasColumn('jsm_notifications', 'locked_until') && $hasColumn('jsm_notifications', 'modified') && $hasIndex('jsm_notifications', 'idx_related'), 'postflight repaired the 1.5.0 notification columns on retained 1.4.0 tables');
check($hasColumn('jsm_members', 'signup_plan_id') && $hasColumn('jsm_members', 'signup_plan_at'), 'postflight repaired the 1.12.0 registration plan columns on retained 1.11.0 tables');
check((int) $one("SELECT COUNT(*) FROM {$p}mail_templates WHERE extension = 'com_jsm' AND language = ''") === 17, 'mail templates registered again after reinstall');
check($donationSchema(), 'donation schema restored on retained tables from before 1.13.0');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'task' AND element = 'jsm'") === 1, 'task plugin enabled again after reinstall');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'content' AND element = 'jsm'") === 1, 'content plugin enabled again after reinstall');
check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'system' AND element = 'jsm'") === 1, 'plugin enabled again after reinstall');
check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = '{$marker}'") === 1, 'retained data visible after reinstall');
$db->query("DELETE FROM {$p}jsm_audit_logs WHERE action = '{$marker}'");

// ---------------------------------------------------------------------------
echo "\nResult: " . Tally::$passed . ' passed, ' . Tally::$failed . " failed\n";
exit(Tally::$failed === 0 ? 0 : 1);
