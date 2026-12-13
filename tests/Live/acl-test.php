<?php

/**
 * Live end-to-end ACL / integration test against a disposable Joomla 6 test site with JSM installed.
 *
 *   php tests/Live/acl-test.php --joomla=D:/laragon/www/joomla --url=http://joomla.test \
 *       --php=D:/laragon/bin/php/php-8.3.13-Win32-vs16-x64/php.exe
 *
 * Creates throwaway users (Manager, Super User, Registered) with random passwords through the Joomla
 * CLI, drives the real admin and site forms over HTTP, checks the database, and removes everything it
 * created. Never point it at a production site.
 */

declare(strict_types=1);

$opts = getopt('', ['joomla:', 'url:', 'php::']);

if (empty($opts['joomla']) || empty($opts['url'])) {
    fwrite(STDERR, "Usage: php tests/Live/acl-test.php --joomla=<site path> --url=<site url> [--php=<php binary>]\n");
    exit(2);
}

$site = rtrim(str_replace('\\', '/', $opts['joomla']), '/');
$url  = rtrim($opts['url'], '/');
$php  = $opts['php'] ?? PHP_BINARY;

final class Tally
{
    public static int $passed = 0;
    public static int $failed = 0;
}

function check(bool $ok, string $label, string $detail = ''): void
{
    $ok ? Tally::$passed++ : Tally::$failed++;
    echo '  [' . ($ok ? 'PASS' : 'FAIL') . '] ' . $label . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

function step(string $title): void
{
    echo "\n== {$title}\n";
}

/** Minimal cookie-keeping HTTP client (one per logged-in identity). */
final class Browser
{
    /** @var list<string> pages that printed a PHP warning, notice or deprecation (site runs with error_reporting maximum) */
    public static array $phpNoise = [];

    private string $jar;

    public function __construct(private readonly string $base)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'jsmjar');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /**
     * @param array<string,mixed>|null $post
     * @return array{status:int, body:string, headers:string, url:string}
     */
    public function request(string $path, ?array $post = null, bool $follow = true): array
    {
        $ch = curl_init(str_starts_with($path, 'http') ? $path : $this->base . '/' . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS      => 6,
            CURLOPT_COOKIEJAR      => $this->jar,
            CURLOPT_COOKIEFILE     => $this->jar,
            CURLOPT_TIMEOUT        => 30,
        ]);

        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            // A file upload is sent as multipart (flat fields only); everything else as a urlencoded form.
            $multipart = array_filter($post, static fn ($v): bool => $v instanceof \CURLFile) !== [];
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
        }

        $raw  = (string) curl_exec($ch);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $res  = [
            'status'  => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'headers' => substr($raw, 0, $size),
            'body'    => substr($raw, $size),
            'url'     => (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
        ];

        // JSM_DUMP=<dir>: keep every response for debugging a failed run.
        if (($dump = getenv('JSM_DUMP')) !== false && is_dir($dump)) {
            static $n = 0;
            file_put_contents($dump . '/' . sprintf('%03d', ++$n) . '.txt', $res['url'] . "\n" . $res['headers'] . $res['body']);
        }

        if (preg_match('/(?:<b>)?(Warning|Notice|Deprecated|Fatal error)(?:<\/b>)?: .{0,300}? on line/s', $res['body'], $m)) {
            self::$phpNoise[] = $res['url'] . ' => ' . strip_tags($m[0]);
        }

        return $res;
    }

    public static function token(string $html): string
    {
        return preg_match('/name="([a-f0-9]{32})" value="1"/', $html, $m) ? $m[1] : '';
    }

    public function adminLogin(string $user, string $pass): bool
    {
        $page  = $this->request('administrator/index.php');
        $token = self::token($page['body']);
        $res   = $this->request('administrator/index.php', [
            'username' => $user, 'passwd' => $pass, 'option' => 'com_login', 'task' => 'login',
            'return'   => base64_encode('index.php'), $token => 1,
        ]);

        return str_contains($res['body'], 'task=logout') || str_contains($res['body'], 'logout');
    }

    public function siteLogin(string $user, string $pass): bool
    {
        $page  = $this->request('index.php?option=com_users&view=login');
        $token = self::token($page['body']);
        $this->request('index.php?option=com_users&task=user.login', [
            'username' => $user, 'password' => $pass, 'return' => base64_encode($this->base . '/index.php'), $token => 1,
        ]);
        $check = $this->request('index.php?option=com_users&view=login');

        return str_contains($check['body'], 'user.logout') || str_contains($check['body'], 'task=user.logout');
    }
}

// --- database --------------------------------------------------------------------------------------
$config = (string) file_get_contents($site . '/configuration.php');
$val    = static fn (string $k): string => preg_match('/public \$' . $k . "\s*=\s*'([^']*)'/", $config, $m) ? $m[1] : '';
$p      = $val('dbprefix');
$db     = new mysqli($val('host'), $val('user'), $val('password'), $val('db'));
$db->set_charset('utf8mb4');
$one    = static fn (string $sql) => ($r = $db->query($sql)) && ($row = $r->fetch_row()) ? $row[0] : null;
$row    = static fn (string $sql) => ($r = $db->query($sql)) ? $r->fetch_assoc() : null;

$cli = static function (string $args) use ($php, $site): array {
    exec(escapeshellarg($php) . ' ' . escapeshellarg($site . '/cli/joomla.php') . ' ' . $args . ' -n 2>&1', $out, $code);

    return [$code, implode("\n", $out)];
};

// --- fixtures ----------------------------------------------------------------------------------------
$suffix = bin2hex(random_bytes(3));
// No ! or %: escapeshellarg() on Windows replaces them with spaces.
$pass   = 'T' . bin2hex(random_bytes(12)) . '-a9';
$users  = ['mgr' => 'Manager', 'adm' => 'Administrator', 'su' => 'Super Users', 'reg' => 'Registered', 'reg2' => 'Registered'];
$ids    = [];

echo "JSM live ACL test on {$url} (run {$suffix})\n";
$liveStarted = gmdate('Y-m-d H:i:s');
step('Fixtures');

foreach ($users as $key => $group) {
    $name = "jsmt_{$key}_{$suffix}";
    [$code, $out] = $cli('user:add --username=' . $name . ' --name=' . escapeshellarg("JSM Test {$key} {$suffix}") . ' --password=' . escapeshellarg($pass)
        . ' --email=' . $name . '@example.test --usergroup=' . escapeshellarg($group));
    $ids[$key] = (int) $one("SELECT id FROM {$p}users WHERE username = '{$name}'");
    check($code === 0 && $ids[$key] > 0, "throwaway {$group} user created", $code === 0 ? '' : $out);
}

$uname = static fn (string $key): string => "jsmt_{$key}_{$suffix}";
$planIds = [];
$p5      = ['articles' => [], 'cat' => 0, 'menu' => 0, 'module' => 0, 'download' => 0, 'pagecache' => null, 'subs' => [], 'rootRgt' => 0, 'menuRgt' => 0];

try {
    // -------------------------------------------------------------------------------------------------
    step('Site: member edits own billing profile');
    $reg = new Browser($url);
    check($reg->siteLogin($uname('reg'), $pass), 'registered user logs in on the site');

    $form = $reg->request('index.php?option=com_jsm&view=profile');
    check($form['status'] === 200 && str_contains($form['body'], 'jform[phone]'), 'profile form shown to the member');
    check((bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $form['headers']), 'profile page is sent with no-store');
    $token = Browser::token($form['body']);

    $reg->request('index.php?option=com_jsm', [
        'task'   => 'profile.save', $token => 1,
        'jform'  => ['phone' => '081-234-5678', 'company' => 'Probe Co', 'country' => 'th', 'status' => 'suspended', 'user_id' => $ids['su'], 'notes' => 'injected'],
        'user_id' => $ids['su'], 'id' => 1,
    ]);
    $m = $row("SELECT * FROM {$p}jsm_members WHERE user_id = {$ids['reg']}");
    check($m !== null && $m['phone'] === '081-234-5678' && $m['company'] === 'Probe Co' && $m['country'] === 'TH', 'whitelisted fields saved for the session user');
    check($m !== null && $m['status'] === 'active' && $m['notes'] === null, 'injected status / notes ignored');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_members WHERE user_id = {$ids['su']}") === 0, 'injected user_id did not create or touch another member');

    $reg->request('index.php?option=com_jsm', ['task' => 'profile.save', 'jform' => ['phone' => '000']]);
    check($one("SELECT phone FROM {$p}jsm_members WHERE user_id = {$ids['reg']}") === '081-234-5678', 'request without CSRF token rejected');

    $form  = $reg->request('index.php?option=com_jsm&view=profile');
    $res   = $reg->request('index.php?option=com_jsm', ['task' => 'profile.save', Browser::token($form['body']) => 1, 'jform' => ['phone' => 'call me']]);
    check(str_contains($res['body'], 'jform[phone]') && $one("SELECT phone FROM {$p}jsm_members WHERE user_id = {$ids['reg']}") === '081-234-5678', 'invalid phone rejected, stored value unchanged');

    $dash = $reg->request('index.php?option=com_jsm&view=member');
    check($dash['status'] === 200 && str_contains($dash['body'], 'view=profile') || str_contains($dash['body'], '/profile'), 'member dashboard links to the profile');
    $memberId = (int) $m['id'];

    // -------------------------------------------------------------------------------------------------
    step('Admin: Manager (no core.manage on com_jsm by default)');
    $manager = new Browser($url);
    check($manager->adminLogin($uname('mgr'), $pass), 'manager logs in to the administrator');
    check($manager->request('administrator/index.php?option=com_jsm&view=members')['status'] === 403, 'JSM admin pages return 403 to a Manager');

    // -------------------------------------------------------------------------------------------------
    step('Admin: Administrator without JSM-specific permissions');
    $mgr = new Browser($url);
    check($mgr->adminLogin($uname('adm'), $pass), 'administrator logs in');
    $list = $mgr->request('administrator/index.php?option=com_jsm&view=members');
    check($list['status'] === 200 && str_contains($list['body'], $uname('reg')), 'administrator can view the member list (core.manage)');
    check(!str_contains($list['body'], 'members.export'), 'export button hidden without jsm.export');

    $token = Browser::token($list['body']);
    $exp   = $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'members.export', $token => 1]);
    check(!str_contains($exp['headers'], 'text/csv'), 'CSV export denied without jsm.export');

    $detail = $mgr->request('administrator/index.php?option=com_jsm&view=member&id=' . $memberId);
    check($detail['status'] === 200 && !str_contains($detail['body'], 'member.suspend'), 'suspend form hidden without jsm.member.manage');
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'member.suspend', 'id' => $memberId, 'suspend_reason' => 'nope', Browser::token($detail['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_members WHERE id = {$memberId}") === 'active', 'forged suspend request denied');
    $edit = $mgr->request('administrator/index.php?option=com_jsm&task=member.edit&id=' . $memberId);
    check(!str_contains($edit['body'], 'jform[notes]'), 'member edit form denied');

    // -------------------------------------------------------------------------------------------------
    step('Admin: Super User');
    $su = new Browser($url);
    check($su->adminLogin($uname('su'), $pass), 'super user logs in to the administrator');
    $list  = $su->request('administrator/index.php?option=com_jsm&view=members&filter[search]=' . urlencode($uname('reg')));
    $exp   = $su->request('administrator/index.php?option=com_jsm', ['task' => 'members.export', Browser::token($list['body']) => 1]);
    check(str_contains($exp['headers'], 'text/csv') && str_contains($exp['body'], $uname('reg')), 'CSV export returns the member');
    check(str_starts_with($exp['body'], "\xEF\xBB\xBF"), 'CSV starts with a UTF-8 BOM');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'member.export' AND actor_id = {$ids['su']}") === 1, 'export audited');

    $detail = $su->request('administrator/index.php?option=com_jsm&view=member&id=' . $memberId);
    check(str_contains($detail['body'], 'Probe Co'), 'member detail shows the billing profile');
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'member.suspend', 'id' => $memberId, 'suspend_reason' => 'Live test', Browser::token($detail['body']) => 1]);
    $m = $row("SELECT status, suspend_reason, suspended_by FROM {$p}jsm_members WHERE id = {$memberId}");
    check($m['status'] === 'suspended' && $m['suspend_reason'] === 'Live test' && (int) $m['suspended_by'] === $ids['su'], 'member suspended with reason and actor');
    $dash = $reg->request('index.php?option=com_jsm&view=member');
    check(str_contains($dash['body'], 'alert-secondary'), 'suspended member sees no active membership');

    $detail = $su->request('administrator/index.php?option=com_jsm&view=member&id=' . $memberId);
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'member.reactivate', 'id' => $memberId, Browser::token($detail['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_members WHERE id = {$memberId}") === 'active', 'member reactivated');

    // Plan create through the real Joomla form workflow.
    $add   = $su->request('administrator/index.php?option=com_jsm&task=plan.add');
    check(str_contains($add['body'], 'jform[plan_type]'), 'plan form opens');
    $title = "Live Plan {$suffix}";
    $su->request('administrator/index.php?option=com_jsm&layout=edit&id=0', [
        'task'  => 'plan.save', Browser::token($add['body']) => 1,
        'jform' => [
            'title' => $title, 'alias' => '', 'plan_type' => 'quarterly', 'price' => '890.50', 'currency' => '', 'state' => 1,
            'access' => 1, 'language' => '*', 'catid' => 0, 'trial_days' => 7, 'allow_auto_renew' => 1, 'description' => '<p>Live</p>',
            'features' => ['features0' => ['title' => 'Live feature A', 'description' => ''], 'features1' => ['title' => 'Live feature B', 'description' => 'x']],
        ],
    ]);
    $plan = $row("SELECT * FROM {$p}jsm_plans WHERE title = '" . $db->real_escape_string($title) . "'");
    $planIds[] = (int) ($plan['id'] ?? 0);
    check($plan !== null && $plan['price'] === '890.50' && $plan['interval_unit'] === 'month' && (int) $plan['interval_count'] === 3 && $plan['currency'] === 'THB', 'plan saved via admin form with preset interval and default currency');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_plan_features WHERE plan_id = " . (int) ($plan['id'] ?? 0)) === 2, 'plan features saved');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'plan.create' AND entity_id = " . (int) ($plan['id'] ?? 0)) === 1, 'plan creation audited');

    $add = $su->request('administrator/index.php?option=com_jsm&task=plan.add');
    $su->request('administrator/index.php?option=com_jsm&layout=edit&id=0', [
        'task' => 'plan.save', Browser::token($add['body']) => 1,
        'jform' => ['title' => "Bad Free {$suffix}", 'plan_type' => 'free', 'price' => '10', 'state' => 1, 'access' => 1, 'language' => '*'],
    ]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_plans WHERE title = 'Bad Free {$suffix}'") === 0, 'invalid plan (free with a price) rejected');
    $su->request('administrator/index.php?option=com_jsm&task=plan.cancel', ['task' => 'plan.cancel', Browser::token($add['body']) => 1]);

    $plans = $su->request('administrator/index.php?option=com_jsm&view=plans&filter[search]=' . urlencode($title));
    check(str_contains($plans['body'], $title) && str_contains($plans['body'], '890.50 THB'), 'plan appears in the searchable admin list');

    // -------------------------------------------------------------------------------------------------
    step('Billing: checkout, ownership and admin permissions');
    // A paid monthly plan without a trial (the admin-created plan above has a 7-day trial).
    $db->query("INSERT INTO {$p}jsm_plans (title, alias, plan_type, price, currency, interval_unit, interval_count, trial_days, allow_auto_renew, state, access, language, created, modified)
        VALUES ('Live Monthly {$suffix}', 'live-monthly-{$suffix}', 'monthly', 299.00, 'THB', 'month', 1, 0, 1, 1, 1, '*', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $paidPlan  = (int) $db->insert_id;
    $planIds[] = $paidPlan;
    $code      = 'LIVE' . strtoupper($suffix);

    $add = $su->request('administrator/index.php?option=com_jsm&task=coupon.add');
    check(str_contains($add['body'], 'jform[discount_type]'), 'coupon form opens');
    $su->request('administrator/index.php?option=com_jsm&layout=edit&id=0', [
        'task' => 'coupon.save', Browser::token($add['body']) => 1,
        'jform' => ['code' => strtolower($code), 'title' => 'Live', 'discount_type' => 'percent', 'discount_value' => '10', 'currency' => '', 'usage_limit' => '5', 'state' => 1],
    ]);
    $coupon = $row("SELECT * FROM {$p}jsm_coupons WHERE code = '{$code}'");
    check($coupon !== null && $coupon['discount_value'] === '10.0000' && (int) $coupon['usage_limit'] === 5, 'coupon saved via admin form, code upper-cased', json_encode($coupon));
    $couponId = (int) ($coupon['id'] ?? 0);

    $checkout = $reg->request('index.php?option=com_jsm&view=checkout&plan_id=' . $paidPlan . '&coupon=' . strtolower($code));
    check($checkout['status'] === 200 && str_contains($checkout['body'], '269.10 THB'), 'checkout shows the coupon price computed on the server');
    check((bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $checkout['headers']), 'checkout is sent with no-store');

    $reg->request('index.php?option=com_jsm', ['task' => 'checkout.place', 'plan_id' => $paidPlan, 'coupon_code' => $code]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_orders WHERE user_id = {$ids['reg']}") === 0, 'order without CSRF token rejected');

    $reg->request('index.php?option=com_jsm', [
        'task' => 'checkout.place', Browser::token($checkout['body']) => 1, 'plan_id' => $paidPlan, 'coupon_code' => $code, 'auto_renew' => 1,
        'total' => '0.00', 'price' => '1.00', 'discount' => '299.00', 'user_id' => $ids['reg2'], 'status' => 'paid',
    ]);
    $order = $row("SELECT * FROM {$p}jsm_orders WHERE user_id = {$ids['reg']} ORDER BY id DESC LIMIT 1");
    check($order !== null && $order['total'] === '269.10' && $order['status'] === 'pending', 'order priced on the server; forged amounts and status ignored', json_encode($order));
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_orders WHERE user_id = {$ids['reg2']}") === 0, 'forged user_id ignored');
    $orderId = (int) ($order['id'] ?? 0);
    $subId   = (int) ($order['subscription_id'] ?? 0);
    check($one("SELECT status FROM {$p}jsm_subscriptions WHERE id = {$subId}") === 'pending', 'subscription stays pending until a verified payment');
    check(str_contains($reg->request('index.php?option=com_jsm&view=member')['body'], 'alert-secondary'), 'unpaid order grants no membership');
    check((int) $one("SELECT usage_count FROM {$p}jsm_coupons WHERE id = {$couponId}") === 1, 'coupon use reserved by the open order');

    $own = $reg->request('index.php?option=com_jsm&view=order&id=' . $orderId);
    check($own['status'] === 200 && str_contains($own['body'], (string) $order['order_number']), 'member sees their own order');

    $other = new Browser($url);
    check($other->siteLogin($uname('reg2'), $pass), 'second member logs in');
    $peek = $other->request('index.php?option=com_jsm&view=order&id=' . $orderId);
    check($peek['status'] === 404 && !str_contains($peek['body'], (string) $order['order_number']), 'another member gets 404 for the order', (string) $peek['status']);
    $tok = Browser::token($other->request('index.php?option=com_jsm&view=orders')['body']);
    $other->request('index.php?option=com_jsm', ['task' => 'order.cancel', 'id' => $orderId, $tok => 1]);
    $other->request('index.php?option=com_jsm', ['task' => 'subscription.cancel', 'id' => $subId, $tok => 1]);
    $other->request('index.php?option=com_jsm', ['task' => 'subscription.renew', 'id' => $subId, $tok => 1]);
    check($one("SELECT status FROM {$p}jsm_orders WHERE id = {$orderId}") === 'pending'
        && (int) $one("SELECT COUNT(*) FROM {$p}jsm_orders WHERE subscription_id = {$subId}") === 1
        && (int) $one("SELECT cancel_at_period_end FROM {$p}jsm_subscriptions WHERE id = {$subId}") === 0, 'another member cannot cancel or renew it');

    $adminSubs = $mgr->request('administrator/index.php?option=com_jsm&view=subscriptions');
    check($adminSubs['status'] === 200 && !str_contains($adminSubs['body'], 'subscriptions.maintenance'), 'administrator sees subscriptions without the maintenance button');
    $subPage = $mgr->request('administrator/index.php?option=com_jsm&view=subscription&id=' . $subId);
    check($subPage['status'] === 200 && !str_contains($subPage['body'], 'subscription.cancel'), 'lifecycle actions hidden without jsm.subscription.manage');
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'subscription.cancel', 'id' => $subId, 'reason' => 'forged', Browser::token($subPage['body']) => 1]);
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'subscriptions.maintenance', Browser::token($subPage['body']) => 1]);
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'order.cancel', 'id' => $orderId, 'reason' => 'forged', Browser::token($subPage['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_subscriptions WHERE id = {$subId}") === 'pending' && $one("SELECT status FROM {$p}jsm_orders WHERE id = {$orderId}") === 'pending', 'forged admin cancel requests denied');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'billing.maintenance' AND actor_id = {$ids['adm']}") === 0, 'forged maintenance run denied');
    $orderPage = $mgr->request('administrator/index.php?option=com_jsm&view=order&id=' . $orderId);
    check($orderPage['status'] === 200 && !preg_match('/value="order\.(?!cancel")/', $orderPage['body']), 'order page offers no task besides cancel (no mark-as-paid)');

    $orders = $su->request('administrator/index.php?option=com_jsm&view=orders&filter[search]=' . urlencode((string) $order['order_number']));
    check(str_contains($orders['body'], (string) $order['order_number']) && str_contains($orders['body'], '269.10 THB'), 'order appears in the searchable admin list');
    $subPage = $su->request('administrator/index.php?option=com_jsm&view=subscription&id=' . $subId);
    check(str_contains($subPage['body'], 'subscription.cancel') && str_contains($subPage['body'], 'name="version"'), 'super user sees lifecycle actions with the stale-screen guard');
    $su->request('administrator/index.php?option=com_jsm&view=subscriptions', ['task' => 'subscriptions.maintenance', Browser::token($subPage['body']) => 1]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'billing.maintenance' AND actor_id = {$ids['su']}") === 1, 'maintenance run audited');

    $own = $reg->request('index.php?option=com_jsm&view=order&id=' . $orderId);
    $reg->request('index.php?option=com_jsm', ['task' => 'order.cancel', 'id' => $orderId, Browser::token($own['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_orders WHERE id = {$orderId}") === 'cancelled' && $one("SELECT status FROM {$p}jsm_subscriptions WHERE id = {$subId}") === 'cancelled', 'member cancels their own unpaid order');
    check((int) $one("SELECT usage_count FROM {$p}jsm_coupons WHERE id = {$couponId}") === 0, 'cancelled order releases the coupon');

    // Free trial: a zero-total order activates at once, without any payment.
    $trialPlan = (int) ($plan['id'] ?? 0);
    $checkout  = $reg->request('index.php?option=com_jsm&view=checkout&plan_id=' . $trialPlan);
    $reg->request('index.php?option=com_jsm', ['task' => 'checkout.place', Browser::token($checkout['body']) => 1, 'plan_id' => $trialPlan, 'auto_renew' => 1]);
    $trial = $row("SELECT * FROM {$p}jsm_subscriptions WHERE user_id = {$ids['reg']} AND plan_id = {$trialPlan}");
    check($trial !== null && $trial['status'] === 'active' && $trial['trial_end'] !== null, 'free trial activates immediately');
    $dash = $reg->request('index.php?option=com_jsm&view=member');
    check(str_contains($dash['body'], 'alert-success') && str_contains($dash['body'], 'subscription.cancel'), 'dashboard shows the membership and its actions');
    $reg->request('index.php?option=com_jsm', ['task' => 'subscription.cancel', 'id' => (int) $trial['id'], Browser::token($dash['body']) => 1]);
    check((int) $one("SELECT cancel_at_period_end FROM {$p}jsm_subscriptions WHERE id = " . (int) $trial['id']) === 1, 'member schedules cancellation at period end');
    $reg->request('index.php?option=com_jsm', ['task' => 'subscription.undoCancel', 'id' => (int) $trial['id'], Browser::token($dash['body']) => 1]);
    check((int) $one("SELECT cancel_at_period_end FROM {$p}jsm_subscriptions WHERE id = " . (int) $trial['id']) === 0, 'member withdraws the cancellation');

    // -------------------------------------------------------------------------------------------------
    step('Payments: bank transfer, slip upload and payment-officer approval');
    $bankParams = (string) $one("SELECT params FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'bank'");
    $bankMethod = (int) $one("SELECT id FROM {$p}jsm_payment_methods WHERE plugin = 'bank'");
    $methods    = $su->request('administrator/index.php?option=com_jsm&view=paymentmethods');
    check($methods['status'] === 200 && str_contains($methods['body'], 'task=webhook.receive&amp;provider=gateway'), 'payment methods page lists the webhook URL');
    $su->request('administrator/index.php?option=com_jsm&view=paymentmethods', ['task' => 'paymentmethod.publish', 'id' => $bankMethod, Browser::token($methods['body']) => 1]);
    check((int) $one("SELECT state FROM {$p}jsm_payment_methods WHERE id = {$bankMethod}") === 0, 'an unconfigured method cannot be published');

    $cfg = json_encode(['bank_name' => 'Live Test Bank', 'account_name' => 'JSM Live', 'account_number' => '111-2-33333-' . $suffix, 'transfer_hours' => 48]);
    $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($cfg) . "' WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'bank'");
    $methods = $su->request('administrator/index.php?option=com_jsm&view=paymentmethods');
    $su->request('administrator/index.php?option=com_jsm&view=paymentmethods', ['task' => 'paymentmethod.publish', 'id' => $bankMethod, Browser::token($methods['body']) => 1]);
    check((int) $one("SELECT state FROM {$p}jsm_payment_methods WHERE id = {$bankMethod}") === 1, 'configured bank method published by the super user');

    $checkout = $reg->request('index.php?option=com_jsm&view=checkout&plan_id=' . $paidPlan);
    $reg->request('index.php?option=com_jsm', ['task' => 'checkout.place', Browser::token($checkout['body']) => 1, 'plan_id' => $paidPlan]);
    $payOrder   = $row("SELECT * FROM {$p}jsm_orders WHERE user_id = {$ids['reg']} AND status = 'pending' ORDER BY id DESC LIMIT 1");
    $payOrderId = (int) ($payOrder['id'] ?? 0);
    $orderPage  = $reg->request('index.php?option=com_jsm&view=order&id=' . $payOrderId);
    check(str_contains($orderPage['body'], 'payment.start') && str_contains($orderPage['body'], 'value="bank"'), 'order page offers the published bank method');
    check(!str_contains($orderPage['body'], 'value="gateway"') && !str_contains($orderPage['body'], 'value="promptpay"'), 'unpublished methods are not offered');

    $reg->request('index.php?option=com_jsm', ['task' => 'payment.start', 'order_id' => $payOrderId, 'method' => 'bank', 'amount' => '1.00', 'status' => 'succeeded', Browser::token($orderPage['body']) => 1]);
    $pay   = $row("SELECT * FROM {$p}jsm_payments WHERE order_id = {$payOrderId}");
    $payId = (int) ($pay['id'] ?? 0);
    check($pay !== null && $pay['amount'] === '299.00' && $pay['status'] === 'pending' && $pay['provider'] === 'bank', 'payment created for the server-side total; forged amount and status ignored', json_encode($pay));

    $payPage = $reg->request('index.php?option=com_jsm&view=payment&id=' . $payId);
    check($payPage['status'] === 200 && str_contains($payPage['body'], '111-2-33333-' . $suffix) && str_contains($payPage['body'], (string) ($pay['payment_number'] ?? '?')), 'payment page shows the bank account and the payment reference');
    check((bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $payPage['headers']), 'payment page is sent with no-store');

    $peek = $other->request('index.php?option=com_jsm&view=payment&id=' . $payId);
    check($peek['status'] === 404 && !str_contains($peek['body'], '111-2-33333'), 'another member gets 404 for the payment', (string) $peek['status']);

    $png = tempnam(sys_get_temp_dir(), 'slip');
    $img = imagecreatetruecolor(8, 8);
    imagestring($img, 1, 0, 0, $suffix, 0xFFFFFF);
    imagepng($img, $png);
    $otherTok = Browser::token($other->request('index.php?option=com_jsm&view=orders')['body']);
    $other->request('index.php?option=com_jsm', ['task' => 'payment.slip', 'id' => $payId, $otherTok => 1, 'slip' => new \CURLFile($png, 'image/png', 'slip.png')]);
    check($one("SELECT status FROM {$p}jsm_payments WHERE id = {$payId}") === 'pending', 'another member cannot upload a slip to it');

    $reg->request('index.php?option=com_jsm', ['task' => 'payment.slip', 'id' => $payId, Browser::token($payPage['body']) => 1, 'slip' => new \CURLFile($png, 'image/png', 'my slip.png')]);
    $pay = $row("SELECT * FROM {$p}jsm_payments WHERE id = {$payId}");
    check($pay['status'] === 'pending_verification' && $pay['slip_mime'] === 'image/png', 'member uploads the slip; payment waits for verification');
    $slipFile = dirname($site) . '/jsm_private/' . $pay['slip_path'];
    check(is_file($slipFile) && !str_starts_with(str_replace('\\', '/', realpath($slipFile) ?: ''), str_replace('\\', '/', realpath($site) ?: '?')), 'slip stored outside the web root');
    check($one("SELECT status FROM {$p}jsm_subscriptions WHERE id = " . (int) $payOrder['subscription_id']) === 'pending', 'a slip alone activates nothing');

    $detail = $mgr->request('administrator/index.php?option=com_jsm&view=payment&id=' . $payId);
    check($detail['status'] === 200 && !str_contains($detail['body'], 'payment.approve') && !str_contains($detail['body'], 'task=payment.slip'), 'administrator without jsm.payment.approve sees no approve form or slip link');
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'payment.approve', 'id' => $payId, 'amount_received' => '299.00', Browser::token($detail['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_payments WHERE id = {$payId}") === 'pending_verification', 'forged approval denied');
    $slip = $mgr->request('administrator/index.php?option=com_jsm&task=payment.slip&id=' . $payId . '&' . Browser::token($detail['body']) . '=1', null, false);
    check(!str_contains($slip['headers'], 'image/png'), 'slip not served without jsm.payment.approve');

    $detail = $su->request('administrator/index.php?option=com_jsm&view=payment&id=' . $payId);
    check(str_contains($detail['body'], 'payment.approve') && str_contains($detail['body'], 'task=payment.slip'), 'super user sees the slip and the verification form');
    $tok  = Browser::token($detail['body']);
    $slip = $su->request('administrator/index.php?option=com_jsm&task=payment.slip&id=' . $payId . '&' . $tok . '=1', null, false);
    check(str_contains($slip['headers'], 'image/png') && (bool) preg_match('/X-Content-Type-Options:\s*nosniff/i', $slip['headers']) && (bool) preg_match('/Content-Security-Policy:[^\r\n]*sandbox/i', $slip['headers']) && $slip['body'] === file_get_contents($png), 'slip streamed to the officer with nosniff and a sandbox CSP');

    $su->request('administrator/index.php?option=com_jsm', ['task' => 'payment.approve', 'id' => $payId, 'amount_received' => '29.90', $tok => 1]);
    check($one("SELECT status FROM {$p}jsm_payments WHERE id = {$payId}") === 'pending_verification', 'approval with a different amount received is refused');
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'payment.approve', 'id' => $payId, 'amount_received' => '299.00', 'note' => 'Seen on statement', $tok => 1]);
    $pay = $row("SELECT * FROM {$p}jsm_payments WHERE id = {$payId}");
    check($pay['status'] === 'succeeded' && (int) $pay['verified_by'] === $ids['su'], 'super user approves; payment succeeded and attributed');
    check($one("SELECT status FROM {$p}jsm_subscriptions WHERE id = " . (int) $payOrder['subscription_id']) === 'active' && $one("SELECT status FROM {$p}jsm_orders WHERE id = {$payOrderId}") === 'paid', 'approval fulfils the order and activates the subscription');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE entity_type = 'payment' AND entity_id = {$payId} AND action IN ('payment.slip_submitted', 'payment.slip_viewed', 'payment.approved')") === 3, 'slip, viewing and approval audited');

    $su->request('administrator/index.php?option=com_jsm', ['task' => 'payment.approve', 'id' => $payId, 'amount_received' => '299.00', $tok => 1]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_subscription_history WHERE action = 'activate' AND subscription_id = " . (int) $payOrder['subscription_id']) === 1, 'second approval does not activate twice');

    // Receipts (1.10.0): one per successful payment, mailed, downloadable by the payer only.
    $receipt   = $row("SELECT * FROM {$p}jsm_receipts WHERE payment_id = {$payId}");
    $receiptId = (int) ($receipt['id'] ?? 0);
    check($receipt !== null && $receipt['amount'] === '299.00' && (int) $one("SELECT COUNT(*) FROM {$p}jsm_receipts WHERE payment_id = {$payId}") === 1, 'approval issues exactly one receipt', json_encode($receipt));
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_notifications WHERE event = 'receipt' AND related_type = 'receipt' AND related_id = {$receiptId}") === 1, 'receipt e-mail queued');
    $payPage = $reg->request('index.php?option=com_jsm&view=payment&id=' . $payId);
    check(str_contains($payPage['body'], 'task=receipt.download'), 'payment page offers the receipt download');
    $pdf = $reg->request('index.php?option=com_jsm&task=receipt.download&id=' . $receiptId . '&' . Browser::token($payPage['body']) . '=1', null, false);
    check($pdf['status'] === 200 && str_contains($pdf['headers'], 'application/pdf') && str_starts_with($pdf['body'], '%PDF-'), 'payer downloads the receipt PDF', (string) $pdf['status']);
    $otherTok = Browser::token($other->request('index.php?option=com_jsm&view=orders')['body']);
    $peek     = $other->request('index.php?option=com_jsm&task=receipt.download&id=' . $receiptId . '&' . $otherTok . '=1', null, false);
    check($peek['status'] === 404 && !str_starts_with($peek['body'], '%PDF-'), 'another member gets 404 for the receipt', (string) $peek['status']);
    $list = $su->request('administrator/index.php?option=com_jsm&view=receipts');
    check($list['status'] === 200 && str_contains($list['body'], (string) $receipt['receipt_number']), 'admin receipts list shows the receipt');

    $detail = $su->request('administrator/index.php?option=com_jsm&view=payment&id=' . $payId);
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'payment.refund', 'id' => $payId, 'amount' => '99.00', 'reason' => 'Live goodwill', 'external_reference' => 'TRF-' . $suffix, Browser::token($detail['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_payments WHERE id = {$payId}") === 'partially_refunded' && $one("SELECT refunded_amount FROM {$p}jsm_payments WHERE id = {$payId}") === '99.00', 'manual refund recorded');
    $history = $reg->request('index.php?option=com_jsm&view=payments');
    check($history['status'] === 200 && str_contains($history['body'], (string) $pay['payment_number']), 'payment appears in the member payment history');
    @unlink($png);

    // -------------------------------------------------------------------------------------------------
    step('2C2P: return bounce, notifications and publishing (1.7.0)');
    // 2C2P posts the payer back cross-site, without the session cookie: the bounce must answer a guest POST with
    // a redirect to the result page, take only the number from the query string and ignore the body.
    $guest  = new Browser($url);
    $number = 'JSM-P261211-AB12CD34';
    $bounce = $guest->request('index.php?option=com_jsm&task=return.receive&number=' . $number, ['paymentResponse' => base64_encode('{"respCode":"0000","invoiceNo":"forged"}')], false);
    check(\in_array($bounce['status'], [302, 303], true) && preg_match('/^Location: .*paymentresult.*number=' . $number . '/mi', $bounce['headers']) === 1, 'guest POST to the return bounce is redirected to the result page', (string) $bounce['status']);
    $bad = $guest->request('index.php?option=com_jsm&task=return.receive&number=' . rawurlencode('<script>'), ['x' => 1], false);
    check(preg_match('/^Location: .*(view=payments|\/payments)\s*$/mi', $bad['headers']) === 1 && !str_contains($bad['headers'], 'script'), 'a malformed number goes to the payment list');

    // The plugin is enabled by the package but unconfigured: notifications are refused and logged.
    $notify = static function (string $body) use ($url): int {
        $ch = curl_init($url . '/index.php?option=com_jsm&task=webhook.receive&provider=twoctwop');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        curl_exec($ch);

        return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    };
    $twoParams = (string) $one("SELECT params FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'twoctwop'");
    check((int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'twoctwop'") === 1, '2C2P plugin installed and enabled');
    check($notify('{"payload":"x.y.z"}') === 400, 'notification to an unconfigured 2C2P plugin is rejected');

    // Dummy sandbox credentials (never used against 2C2P here): a forged signature is still rejected.
    $secret = str_repeat('A1', 32);
    $cfg    = json_encode(['mode' => 'sandbox', 'merchant_id' => 'JSMLIVE', 'secret_key' => $secret, 'currencies' => 'THB', 'api_version' => '4.3']);
    $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($cfg) . "' WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'twoctwop'");
    $b64    = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $jwt    = static function (array $payload, string $key) use ($b64): string {
        $hp = $b64('{"alg":"HS256","typ":"JWT"}') . '.' . $b64(json_encode($payload));

        return $hp . '.' . $b64(hash_hmac('sha256', $hp, $key, true));
    };
    check($notify(json_encode(['payload' => $jwt(['merchantID' => 'JSMLIVE', 'invoiceNo' => 'P261211AB12CD34', 'respCode' => '0000'], 'forged-key-' . $suffix)])) === 400, 'forged 2C2P notification is rejected');
    check($notify(json_encode(['payload' => $jwt(['merchantID' => 'JSMLIVE', 'invoiceNo' => 'P000000NOPAY' . strtoupper($suffix), 'respCode' => '0000', 'tranRef' => $suffix], $secret)])) === 200, 'signed notification for an unknown invoice is accepted and ignored');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_webhook_events WHERE provider = 'twoctwop' AND status = 'rejected' AND received_at >= '{$liveStarted}'") >= 2, 'rejected notifications are logged');

    $twoMethod = (int) $one("SELECT id FROM {$p}jsm_payment_methods WHERE plugin = 'twoctwop'");
    $methods   = $su->request('administrator/index.php?option=com_jsm&view=paymentmethods');
    check(str_contains($methods['body'], 'task=webhook.receive&amp;provider=twoctwop'), 'payment methods page lists the 2C2P notification URL');
    $su->request('administrator/index.php?option=com_jsm&view=paymentmethods', ['task' => 'paymentmethod.publish', 'id' => $twoMethod, Browser::token($methods['body']) => 1]);
    check((int) $one("SELECT state FROM {$p}jsm_payment_methods WHERE id = {$twoMethod}") === 1, 'configured 2C2P method published');
    // The first member already holds the paid plan: the second one checks out and then cancels, so later
    // access steps still see a member without the plan.
    $checkout  = $other->request('index.php?option=com_jsm&view=checkout&plan_id=' . $paidPlan);
    $other->request('index.php?option=com_jsm', ['task' => 'checkout.place', Browser::token($checkout['body']) => 1, 'plan_id' => $paidPlan]);
    $twoOrder  = (int) $one("SELECT id FROM {$p}jsm_orders WHERE user_id = {$ids['reg2']} AND status = 'pending' ORDER BY id DESC LIMIT 1");
    $orderPage = $other->request('index.php?option=com_jsm&view=order&id=' . $twoOrder);
    check($twoOrder > 0 && str_contains($orderPage['body'], 'value="twoctwop"'), 'order page offers 2C2P');
    $other->request('index.php?option=com_jsm', ['task' => 'order.cancel', 'id' => $twoOrder, Browser::token($orderPage['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_orders WHERE id = {$twoOrder}") === 'cancelled'
        && (int) $one("SELECT COUNT(*) FROM {$p}jsm_subscriptions WHERE user_id = {$ids['reg2']} AND status IN ('active', 'trial', 'grace')") === 0, 'the 2C2P test order is cancelled and grants nothing');

    // -------------------------------------------------------------------------------------------------
    step('Renewal and notifications (Phase 6)');
    // Nothing here sends e-mail: the queue is only inspected, and the routine run from the form is the grace check.
    $regEmail = (string) $one("SELECT email FROM {$p}users WHERE id = {$ids['reg']}");
    $events   = array_column($db->query("SELECT event FROM {$p}jsm_notifications WHERE user_id = {$ids['reg']} ORDER BY id")->fetch_all(), 0);
    check(array_intersect(['payment_pending', 'payment_confirmed', 'subscription_activated'], $events) === ['payment_pending', 'payment_confirmed', 'subscription_activated'], 'slip, approval and activation queued member notifications', implode(',', $events));
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_notifications WHERE user_id = {$ids['reg']} AND (recipient <> '" . $db->real_escape_string($regEmail) . "' OR status <> 'queued')") === 0, 'queued for the member address, nothing sent during the request');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_notifications WHERE event = 'subscription_activated' AND related_type = 'subscription' AND related_id = " . (int) $payOrder['subscription_id']) === 1, 'second approval queued no duplicate activation e-mail');

    $notes = $su->request('administrator/index.php?option=com_jsm&view=notifications&filter[search]=' . urlencode($regEmail));
    check($notes['status'] === 200 && str_contains($notes['body'], htmlspecialchars($regEmail)) && str_contains($notes['body'], 'view=templates'), 'notification history lists the member e-mails and links to Mail Templates');
    $noteId = (int) $one("SELECT id FROM {$p}jsm_notifications WHERE user_id = {$ids['reg']} AND event = 'payment_pending'");
    $db->query("UPDATE {$p}jsm_notifications SET status = 'abandoned', attempts = 5, last_error = 'live test' WHERE id = {$noteId}");

    $mgrNotes = $mgr->request('administrator/index.php?option=com_jsm&view=notifications');
    check($mgrNotes['status'] === 200 && !str_contains($mgrNotes['body'], 'notification.requeue'), 'administrator without Manage Subscriptions sees the history without the send-again action');
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'notification.requeue', 'id' => $noteId, Browser::token($mgrNotes['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_notifications WHERE id = {$noteId}") === 'abandoned', 'forged send-again denied');
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'notification.requeue', 'id' => $noteId]);
    check($one("SELECT status FROM {$p}jsm_notifications WHERE id = {$noteId}") === 'abandoned', 'send-again without a CSRF token rejected');
    $notes = $su->request('administrator/index.php?option=com_jsm&view=notifications');
    check(str_contains($notes['body'], 'requeue-' . $noteId), 'super user is offered send-again for the abandoned e-mail');
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'notification.requeue', 'id' => $noteId, Browser::token($notes['body']) => 1]);
    $note = $row("SELECT status, attempts FROM {$p}jsm_notifications WHERE id = {$noteId}");
    check($note['status'] === 'queued' && (int) $note['attempts'] === 0, 'send-again queues it with fresh attempts');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'notification.requeue' AND entity_id = {$noteId} AND actor_id = {$ids['su']}") === 1, 'send-again audited');
    $db->query("UPDATE {$p}jsm_notifications SET status = 'skipped' WHERE user_id = {$ids['reg']}"); // keep them away from any scheduler run

    $runsBefore = (int) $one("SELECT COUNT(*) FROM {$p}jsm_task_runs WHERE trigger_source = 'admin'");
    $mgrAuto    = $mgr->request('administrator/index.php?option=com_jsm&view=automation');
    check($mgrAuto['status'] === 200 && !str_contains($mgrAuto['body'], 'automation.run') && str_contains($mgrAuto['body'], 'jsm.renewals.charge'), 'automation page lists the routines; no run buttons without Manage Subscriptions');
    $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'automation.run', 'routine' => 'jsm.subscriptions.grace', Browser::token($mgrAuto['body']) => 1]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_task_runs WHERE trigger_source = 'admin'") === $runsBefore, 'forged routine run denied');
    $auto = $su->request('administrator/index.php?option=com_jsm&view=automation');
    check($auto['status'] === 200 && substr_count($auto['body'], 'task=automation.run') === 9, 'super user can run each of the 9 routines');
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'automation.run', 'routine' => 'jsm.unknown', Browser::token($auto['body']) => 1]);
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'automation.run', 'routine' => 'jsm.subscriptions.grace', Browser::token($auto['body']) => 1]);
    $run = $row("SELECT routine, status, trigger_source FROM {$p}jsm_task_runs WHERE trigger_source = 'admin' ORDER BY id DESC LIMIT 1");
    check($run !== null && [$run['routine'], $run['status']] === ['jsm.subscriptions.grace', 'ok'] && (int) $one("SELECT COUNT(*) FROM {$p}jsm_task_runs WHERE trigger_source = 'admin'") === $runsBefore + 1, 'routine run from the admin page recorded; unknown routine refused');
    $auto = $su->request('administrator/index.php?option=com_jsm&view=automation');
    check(str_contains($auto['body'], 'com_scheduler'), 'automation page links to Joomla Scheduled Tasks');
    $subView = $su->request('administrator/index.php?option=com_jsm&view=subscription&id=' . (int) $payOrder['subscription_id']);
    check($subView['status'] === 200 && str_contains($subView['body'], htmlspecialchars($regEmail)), 'subscription page shows its notifications');

    // -------------------------------------------------------------------------------------------------
    step('Access control: fixtures (articles, category, menu item, module)');
    $now     = gmdate('Y-m-d H:i:s');
    $past    = gmdate('Y-m-d H:i:s', time() - 86400);
    $insert  = static function (string $table, array $data) use ($db, $p): int {
        $cols = implode(', ', array_map(static fn ($c) => '`' . $c . '`', array_keys($data)));
        $vals = implode(', ', array_map(static fn ($v) => $v === null ? 'NULL' : "'" . $db->real_escape_string((string) $v) . "'", $data));
        $db->query("INSERT INTO {$p}{$table} ({$cols}) VALUES ({$vals})");

        return (int) $db->insert_id;
    };
    $article = static function (string $tag, int $catid, int $featured = 0) use ($insert, $suffix, $now, $past, $ids, $db, $p, &$p5): int {
        $id = $insert('content', [
            'title' => "P5 {$tag} {$suffix}", 'alias' => strtolower("p5-{$tag}-{$suffix}"), 'introtext' => "<p>P5INTRO-{$tag}-{$suffix}</p>",
            'fulltext' => "<p>P5SECRET-{$tag}-{$suffix}</p>", 'state' => 1, 'catid' => $catid, 'created' => $now, 'created_by' => $ids['su'],
            'modified' => $now, 'modified_by' => $ids['su'], 'publish_up' => $past, 'attribs' => '{}', 'metadata' => '{}', 'metadesc' => '',
            'metakey' => '', 'images' => '{}', 'urls' => '{}', 'language' => '*', 'access' => 1, 'featured' => $featured, 'version' => 1, 'note' => '',
        ]);

        if ($featured) {
            $db->query("INSERT INTO {$p}content_frontpage (content_id, ordering) VALUES ({$id}, 0)");
        }

        $p5['articles'][] = $id;

        return $id;
    };

    $rootRgt = (int) $one("SELECT rgt FROM {$p}categories WHERE id = 1");
    $db->query("UPDATE {$p}categories SET rgt = rgt + 2 WHERE id = 1");
    $p5['cat'] = $insert('categories', [
        'parent_id' => 1, 'lft' => $rootRgt, 'rgt' => $rootRgt + 1, 'level' => 1, 'path' => "p5-premium-{$suffix}", 'extension' => 'com_content',
        'title' => "P5 Premium {$suffix}", 'alias' => "p5-premium-{$suffix}", 'description' => '', 'published' => 1, 'access' => 1,
        'params' => '{}', 'metadesc' => '', 'metakey' => '', 'metadata' => '{}', 'created_user_id' => $ids['su'], 'created_time' => $now,
        'modified_user_id' => $ids['su'], 'modified_time' => $now, 'language' => '*', 'note' => '',
    ]);
    $p5['rootRgt'] = $rootRgt;
    $artA = $article('A', 2, 1);   // own rule, preview; featured (home page and feed)
    $artB = $article('B', $p5['cat']); // inherits the category rule (full)
    $artD = $article('D', 2);      // reached through a protected menu item
    $artE = $article('E', 2);      // public control

    $menuRgt = (int) $one("SELECT rgt FROM {$p}menu WHERE id = 1");
    $db->query("UPDATE {$p}menu SET rgt = rgt + 2 WHERE id = 1");
    $p5['menuRgt'] = $menuRgt;
    $menuTitle     = "P5 Members Menu {$suffix}";
    $p5['menu']    = $insert('menu', [
        'menutype' => 'mainmenu', 'title' => $menuTitle, 'alias' => "p5-members-{$suffix}", 'path' => "p5-members-{$suffix}",
        'link' => 'index.php?option=com_content&view=article&id=' . $artD, 'type' => 'component', 'published' => 1, 'parent_id' => 1, 'level' => 1,
        'component_id' => (int) $one("SELECT extension_id FROM {$p}extensions WHERE element = 'com_content' AND type = 'component'"),
        'access' => 1, 'img' => '', 'params' => '{}', 'language' => '*', 'client_id' => 0, 'lft' => $menuRgt, 'rgt' => $menuRgt + 1,
        'home' => 0, 'template_style_id' => 0, 'browserNav' => 0,
    ]);
    $p5['module'] = $insert('modules', [
        'title' => "P5 Members Box {$suffix}", 'content' => "<p>P5MODULE-{$suffix}</p>", 'module' => 'mod_custom', 'position' => 'sidebar-right',
        'published' => 1, 'access' => 1, 'showtitle' => 1, 'params' => '{}', 'language' => '*', 'client_id' => 0, 'ordering' => 99, 'note' => '',
    ]);
    $db->query("INSERT INTO {$p}modules_menu (moduleid, menuid) VALUES ({$p5['module']}, 0)");
    check($artA > 0 && $artB > 0 && $artD > 0 && $p5['cat'] > 0 && $p5['menu'] > 0 && $p5['module'] > 0, 'test content created');

    $guest = new Browser($url);
    $before = $guest->request('index.php?option=com_content&view=article&id=' . $artA . '&catid=2');
    check(str_contains($before['body'], "P5SECRET-A-{$suffix}"), 'without a rule the article is public (control)');

    // -------------------------------------------------------------------------------------------------
    step('Access control: administrator creates the rules');
    $ruleSave = static function (array $fields) use ($su): void {
        $form = $su->request('administrator/index.php?option=com_jsm&task=accessrule.add');
        $su->request('administrator/index.php?option=com_jsm&layout=edit&id=0', ['task' => 'accessrule.save', Browser::token($form['body']) => 1, 'jform' => $fields + ['state' => 1]]);
    };
    $ruleSave(['resource_type' => 'article', 'article_id' => $artA, 'restriction_mode' => 'preview', 'preview_length' => 0, 'plan_ids' => [$paidPlan], 'title' => "P5 {$suffix}"]);
    $ruleSave(['resource_type' => 'category', 'category_id' => $p5['cat'], 'restriction_mode' => 'full', 'plan_ids' => [$paidPlan]]);
    $ruleSave(['resource_type' => 'menu', 'menu_id' => $p5['menu'], 'restriction_mode' => 'hide', 'plan_ids' => [$paidPlan]]);
    $ruleSave(['resource_type' => 'module', 'module_id' => $p5['module'], 'restriction_mode' => 'hide', 'plan_ids' => [$paidPlan]]);
    $ruleSave(['resource_type' => 'article', 'article_id' => $artE, 'restriction_mode' => 'full', 'redirect_url' => 'https://evil.example/', 'plan_ids' => [$paidPlan]]);
    $ruleCount = static fn () => (int) $one("SELECT COUNT(*) FROM {$p}jsm_access_rules WHERE (resource_type = 'article' AND resource_id IN ({$artA}, {$artE})) OR (resource_type = 'category' AND resource_id = {$p5['cat']}) OR (resource_type = 'menu' AND resource_id = {$p5['menu']}) OR (resource_type = 'module' AND resource_id = {$p5['module']})");
    check($ruleCount() === 4, 'four rules saved; the rule redirecting to another site was refused', (string) $ruleCount());
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_plan_access WHERE plan_id = {$paidPlan} AND resource_type IN ('article', 'category', 'menu', 'module')") >= 4, 'rules mapped to the paid plan');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'access_rule.create' AND actor_id = {$ids['su']}") === 4, 'rule creation audited');

    $manager->request('administrator/index.php?option=com_jsm&layout=edit&id=0', ['task' => 'accessrule.save', Browser::token($manager->request('administrator/index.php')['body']) => 1, 'jform' => ['resource_type' => 'article', 'article_id' => $artE, 'restriction_mode' => 'full', 'state' => 1]]);
    check($ruleCount() === 4, 'Manager without access to JSM cannot add a rule');

    // -------------------------------------------------------------------------------------------------
    step('Access control: articles (direct URLs, layouts, formats)');
    $reg2 = $other;
    $urlA = 'index.php?option=com_content&view=article&id=' . $artA . '&catid=2';
    $secretA = "P5SECRET-A-{$suffix}";

    $g = $guest->request($urlA);
    check($g['status'] === 200 && str_contains($g['body'], "P5INTRO-A-{$suffix}") && !str_contains($g['body'], $secretA), 'guest sees the preview, not the full article', (string) $g['status']);
    check(str_contains($g['body'], 'This content is for members') && (bool) preg_match('#href="[^"]*(jsm\/plans|view=plans)#', $g['body']), 'guest gets the members notice with a plans link');
    check((bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $g['headers']), 'protected page is sent with no-store');
    $o = $reg2->request($urlA);
    check(!str_contains($o['body'], $secretA) && str_contains($o['body'], 'This content is included in a membership plan'), 'member without the plan sees only the preview');
    $m = $reg->request($urlA);
    check(str_contains($m['body'], $secretA) && !str_contains($m['body'], 'This content is for members'), 'subscriber reads the full article');

    foreach (['&tmpl=component&print=1', '&layout=edit', '&format=json', '&format=raw', '&format=feed'] as $variant) {
        $v = $guest->request($urlA . $variant);
        check(!str_contains($v['body'], $secretA), 'no leak through ' . ltrim($variant, '&'), (string) $v['status']);
    }

    $home = $guest->request('index.php');
    check(!str_contains($home['body'], $secretA), 'home page (featured) shows no protected body');
    $feed = $guest->request('index.php?option=com_content&view=featured&format=feed&type=rss');
    check($feed['status'] === 200 && !str_contains($feed['body'], $secretA) && !str_contains($feed['body'], "P5INTRO-A-{$suffix}") && str_contains($feed['body'], 'This article is for members.'), 'featured RSS feed carries a locked placeholder instead of the article text', (string) $feed['status']);
    check(!str_contains($feed['body'], 'jsm_locked'), 'feed links carry no internal marker');
    $api = $guest->request('api/index.php/v1/content/articles/' . $artA);
    check($api['status'] !== 200 && !str_contains($api['body'], $secretA), 'Web Services API does not serve the article to a guest', (string) $api['status']);

    $suSite = new Browser($url);
    check($suSite->siteLogin($uname('su'), $pass), 'super user logs in on the site');
    check(str_contains($suSite->request($urlA)['body'], $secretA), 'super user bypasses the restriction');

    // -------------------------------------------------------------------------------------------------
    step('Access control: category (full restriction, inheritance, feed)');
    $catUrl = 'index.php?option=com_content&view=category&id=' . $p5['cat'];
    $g      = $guest->request($catUrl);
    check((str_contains($g['url'], 'com_users') || str_contains($g['url'], 'login')) && !str_contains($g['body'], "P5INTRO-B-{$suffix}"), 'guest is sent to login instead of the category listing', $g['url']);
    $o = $reg2->request($catUrl);
    check(str_contains($o['url'], 'plans') && !str_contains($o['body'], "P5INTRO-B-{$suffix}"), 'member without the plan is sent to the plans page', $o['url']);
    $m = $reg->request($catUrl);
    check($m['status'] === 200 && str_contains($m['body'], "P5INTRO-B-{$suffix}"), 'subscriber sees the category listing');
    foreach (['&layout=blog', '&format=feed&type=rss', '&format=feed&type=atom'] as $variant) {
        $v = $guest->request($catUrl . $variant);
        check(!str_contains($v['body'], "P5INTRO-B-{$suffix}") && !str_contains($v['body'], "P5SECRET-B-{$suffix}"), 'category ' . ltrim($variant, '&') . ' refused to the guest', (string) $v['status']);
    }

    $urlB = 'index.php?option=com_content&view=article&id=' . $artB . '&catid=' . $p5['cat'];
    $g    = $guest->request($urlB);
    check(!str_contains($g['body'], "P5SECRET-B-{$suffix}") && !str_contains($g['body'], "P5INTRO-B-{$suffix}") && str_contains($g['body'], 'This content is for members'), 'article inherits the category rule: guest gets the notice only');
    $g = $guest->request('index.php?option=com_content&view=article&id=' . $artB . '&catid=2');
    check(!str_contains($g['body'], "P5SECRET-B-{$suffix}"), 'a wrong catid in the URL does not bypass the category rule');
    check(str_contains($reg->request($urlB)['body'], "P5SECRET-B-{$suffix}"), 'subscriber reads the article in the protected category');

    // -------------------------------------------------------------------------------------------------
    step('Access control: menu item (hidden, destination still protected)');
    $home = $guest->request('index.php');
    check(!str_contains($home['body'], $menuTitle), 'protected menu item hidden from guests');
    check(!str_contains($reg2->request('index.php')['body'], $menuTitle), 'protected menu item hidden from members without the plan');
    check(str_contains($reg->request('index.php')['body'], $menuTitle), 'subscriber sees the menu item');
    foreach ([
        'index.php?Itemid=' . $p5['menu'],
        'index.php?option=com_content&view=article&id=' . $artD . '&Itemid=' . $p5['menu'],
        'index.php?option=com_content&view=article&id=' . $artD,
        'index.php?option=com_content&view=article&id=' . $artD . '&Itemid=101',
    ] as $direct) {
        $g = $guest->request($direct);
        check(!str_contains($g['body'], "P5SECRET-D-{$suffix}") && (str_contains($g['url'], 'com_users') || str_contains($g['url'], 'login')), 'direct URL to the menu destination refused: ' . $direct, $g['url']);
    }
    $m = $reg->request('index.php?Itemid=' . $p5['menu']);
    check(str_contains($m['body'], "P5SECRET-D-{$suffix}"), 'subscriber opens the menu destination');

    // -------------------------------------------------------------------------------------------------
    step('Access control: module');
    $marker = "P5MODULE-{$suffix}";
    check(!str_contains($guest->request('index.php')['body'], $marker), 'protected module hidden from guests');
    check(!str_contains($reg2->request('index.php')['body'], $marker), 'protected module hidden from members without the plan');
    check(str_contains($reg->request('index.php')['body'], $marker), 'subscriber sees the module');

    // -------------------------------------------------------------------------------------------------
    step('Access control: page cache isolation');
    $p5['pagecache'] = (int) $one("SELECT enabled FROM {$p}extensions WHERE type = 'plugin' AND folder = 'system' AND element = 'cache'");
    $db->query("UPDATE {$p}extensions SET enabled = 1 WHERE type = 'plugin' AND folder = 'system' AND element = 'cache'");
    $guest2 = new Browser($url);
    $guest2->request($urlA);
    $reg->request($urlA);
    $reg->request('index.php');
    $g = $guest2->request($urlA);
    check(!str_contains($g['body'], $secretA), 'with page caching on, a guest after a subscriber still gets the preview');
    $g = $guest2->request('index.php');
    check(!str_contains($g['body'], $marker) && !str_contains($g['body'], $menuTitle), 'with page caching on, the home page never shows member-only module or menu');
    check(str_contains($reg->request($urlA)['body'], $secretA), 'with page caching on, the subscriber still reads the article');

    // -------------------------------------------------------------------------------------------------
    step('Access control: protected download (upload, IDOR, limit)');
    $fileBody = "P5FILE-{$suffix}-" . bin2hex(random_bytes(8));
    $tmpFile  = tempnam(sys_get_temp_dir(), 'jsmdl');
    file_put_contents($tmpFile, $fileBody);
    $form = $su->request('administrator/index.php?option=com_jsm&task=download.add');
    $su->request('administrator/index.php?option=com_jsm&layout=edit&id=0', [
        'task' => 'download.save', Browser::token($form['body']) => '1', 'jform[title]' => "P5 Guide {$suffix}", 'jform[plan_ids][0]' => (string) $paidPlan,
        'jform[download_limit]' => '2', 'jform[state]' => '1', 'jform[file]' => new \CURLFile($tmpFile, 'text/plain', 'members guide.txt'),
    ]);
    @unlink($tmpFile);
    $dl = $row("SELECT * FROM {$p}jsm_downloads WHERE title = 'P5 Guide {$suffix}'");
    $p5['download'] = (int) ($dl['id'] ?? 0);
    check($dl !== null && preg_match('#^downloads/\d{4}/\d{2}/[a-f0-9]{32}\.bin$#', (string) $dl['stored_path']) === 1, 'file stored under a random name');
    $stored = dirname($site) . '/jsm_private/' . ($dl['stored_path'] ?? 'x');
    check(is_file($stored) && file_get_contents($stored) === $fileBody && !str_starts_with(realpath($stored) ?: '', realpath($site)), 'file kept in private storage outside the web root');
    check($dl !== null && $dl['original_name'] === 'members guide.txt' && $dl['sha256'] === hash('sha256', $fileBody), 'original name and checksum recorded');

    $list = $reg->request('index.php?option=com_jsm&view=downloads');
    check($list['status'] === 200 && str_contains($list['body'], "P5 Guide {$suffix}") && (bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $list['headers']), 'subscriber sees the download list (no-store)');
    preg_match('/href="([^"]*download\.file[^"]*' . preg_quote((string) ($dl['file_token'] ?? 'none'), '/') . '[^"]*)"/', $list['body'], $lm);
    $link = html_entity_decode($lm[1] ?? '');
    check($link !== '' && !str_contains($list['body'], (string) ($dl['stored_path'] ?? 'none')), 'download link uses the public token, never the storage path');

    $f = $reg->request($link);
    check($f['status'] === 200 && $f['body'] === $fileBody, 'subscriber downloads the file', (string) $f['status']);
    check((bool) preg_match('/Content-Disposition: attachment;[^\r\n]*members guide\.txt/i', $f['headers']) && (bool) preg_match('/Content-Type: application\/octet-stream/i', $f['headers']), 'sent as an attachment, text sent as octet-stream');
    check((bool) preg_match('/X-Content-Type-Options: nosniff/i', $f['headers']) && (bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $f['headers']), 'nosniff and no-store on the file');

    $noCsrf = preg_replace('/&[a-f0-9]{32}=1/', '', $link);
    check($reg->request($noCsrf)['body'] !== $fileBody, 'link without the session token refused (no cross-site use of the allowance)');
    $own   = Browser::token($reg2->request('index.php?option=com_jsm&view=profile')['body']);
    $idor  = preg_replace('/&[a-f0-9]{32}=1/', '&' . $own . '=1', $link);
    $r2    = $reg2->request($idor);
    check($own !== '' && $r2['body'] !== $fileBody && !str_contains($r2['body'], $fileBody), 'another member with the link is refused (IDOR)');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_download_logs WHERE download_id = {$p5['download']} AND user_id = {$ids['reg2']} AND status = 'denied'") === 1, 'refusal logged');
    $g = $guest->request($link);
    check($g['body'] !== $fileBody && (str_contains($g['url'], 'com_users') || str_contains($g['url'], 'login')), 'guest is sent to login');
    $forged = preg_replace('/token=[a-f0-9]{32}/', 'token=' . str_repeat('f', 32), $link);
    check($reg->request($forged)['body'] !== $fileBody, 'forged token refused');
    $traversal = preg_replace('/token=[a-f0-9]{32}/', 'token=..%2F..%2Fconfiguration.php', $link);
    $t = $reg->request($traversal);
    check(!str_contains($t['body'], 'JConfig') && $t['body'] !== $fileBody, 'path in the token refused');

    // -------------------------------------------------------------------------------------------------
    step('Access control: expired subscription loses access immediately');
    $res = $db->query("SELECT id, status, end_date, grace_end FROM {$p}jsm_subscriptions WHERE user_id = {$ids['reg']} AND status IN ('active', 'grace')");
    $p5['subs'] = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    check($p5['subs'] !== [], 'subscriber has an active subscription before expiry');
    $db->query("UPDATE {$p}jsm_subscriptions SET status = 'active', end_date = '" . gmdate('Y-m-d H:i:s', time() - 40 * 86400) . "' WHERE user_id = {$ids['reg']} AND status IN ('active', 'grace')");
    $e = $reg->request($urlA);
    check(!str_contains($e['body'], $secretA) && str_contains($e['body'], 'This content is included in a membership plan'), 'past end date (status not yet updated by maintenance): article back to preview');
    check(!str_contains($reg->request('index.php')['body'], $marker), 'past end date: module hidden');
    check(!str_contains($reg->request($urlB)['body'], "P5SECRET-B-{$suffix}"), 'past end date: category article locked');
    check($reg->request($link)['body'] !== $fileBody, 'past end date: download refused');
    $db->query("UPDATE {$p}jsm_subscriptions SET status = 'expired' WHERE user_id = {$ids['reg']} AND id IN (" . implode(',', array_map(static fn ($s) => (int) $s['id'], $p5['subs']) ?: [0]) . ')');
    check(!str_contains($reg->request($urlA)['body'], $secretA), 'expired status: article locked');

    foreach ($p5['subs'] as $s) {
        $db->query("UPDATE {$p}jsm_subscriptions SET status = '" . $db->real_escape_string($s['status']) . "', end_date = " . ($s['end_date'] === null ? 'NULL' : "'" . $s['end_date'] . "'") . ' WHERE id = ' . (int) $s['id']);
    }

    $p5['subs'] = [];
    check(str_contains($reg->request($urlA)['body'], $secretA), 'access returns when the subscription is current again');

    $f2 = $reg->request($link);
    check($f2['body'] === $fileBody, 'second download within the limit');
    $f3 = $reg->request($link);
    check($f3['body'] !== $fileBody, 'third download refused (limit 2)');
    check($one("SELECT GROUP_CONCAT(status ORDER BY id) FROM {$p}jsm_download_logs WHERE download_id = {$p5['download']} AND user_id = {$ids['reg']}") === 'served,denied,served,limit', 'every attempt logged', (string) $one("SELECT GROUP_CONCAT(status ORDER BY id) FROM {$p}jsm_download_logs WHERE download_id = {$p5['download']} AND user_id = {$ids['reg']}"));

    $suDl = $su->request('administrator/index.php?option=com_jsm&view=downloads');
    $su->request('administrator/index.php?option=com_jsm&view=downloads', ['task' => 'downloads.delete', 'cid' => [$p5['download']], 'boxchecked' => 1, Browser::token($suDl['body']) => 1]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_downloads WHERE id = {$p5['download']}") === 1 && is_file($stored), 'download with history cannot be deleted');

    // -------------------------------------------------------------------------------------------------
    step('Donations (1.13.0)');
    // Paid by bank transfer here: the live test never talks to 2C2P. The component settings are put back below.
    $jsmParams = (string) $one("SELECT params FROM {$p}extensions WHERE type = 'component' AND element = 'com_jsm'");
    $donParams = json_encode(['donations_enabled' => '1', 'donation_methods' => ['bank']] + (json_decode($jsmParams, true) ?: []));
    $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($donParams) . "' WHERE type = 'component' AND element = 'com_jsm'");

    $anon = (new Browser($url))->request('index.php?option=com_jsm&view=donate');
    check((str_contains($anon['url'], 'login') || str_contains($anon['body'], 'task=user.login')) && !str_contains($anon['body'], 'donation.submit'), 'a guest is sent to the login, not shown the donation form');

    $form = $reg->request('index.php?option=com_jsm&view=donate');
    check($form['status'] === 200 && str_contains($form['body'], 'donation.submit') && str_contains($form['body'], 'value="bank"'), 'a member sees the donation form');
    check((bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $form['headers']), 'donation page is sent with no-store');

    $donor = "Live Donor {$suffix}";
    $gift  = ['task' => 'donation.submit', 'amount' => '25', 'name' => $donor, 'country' => 'US', 'address' => '1 Test Street', 'method' => 'bank'];
    $count = static fn (): int => (int) $one("SELECT COUNT(*) FROM {$p}jsm_donations WHERE user_id = {$ids['reg']}");

    $reg->request('index.php?option=com_jsm', $gift);
    check($count() === 0, 'donation without a CSRF token rejected');

    $token = Browser::token($form['body']);
    $reg->request('index.php?option=com_jsm', [$token => 1, 'country' => 'TH', 'tax_id' => '1234567890123'] + $gift);
    $reg->request('index.php?option=com_jsm', [$token => 1, 'amount' => '1'] + $gift);
    $reg->request('index.php?option=com_jsm', [$token => 1, 'method' => 'gateway'] + $gift);
    check($count() === 0, 'bad tax ID, amount below the minimum and a method not allowed for donations are refused');

    $reg->request('index.php?option=com_jsm', [$token => 1, 'user_id' => $ids['reg2'], 'currency' => 'THB', 'status' => 'paid'] + $gift);
    $don      = $row("SELECT * FROM {$p}jsm_donations WHERE user_id = {$ids['reg']}");
    $donOrder = (int) ($don['order_id'] ?? 0);
    $ord      = $row("SELECT * FROM {$p}jsm_orders WHERE id = {$donOrder}");
    check($don !== null && $ord !== null && $ord['order_type'] === 'donation' && $ord['status'] === 'pending' && $ord['total'] === '25.00' && $ord['currency'] === 'USD' && $ord['member_id'] === null && $ord['subscription_id'] === null, 'donation recorded as an unpaid USD order; forged fields ignored', json_encode($ord));

    $donPay   = $row("SELECT * FROM {$p}jsm_payments WHERE order_id = {$donOrder}");
    $donPayId = (int) ($donPay['id'] ?? 0);
    check($donPay !== null && $donPay['provider'] === 'bank' && $donPay['amount'] === '25.00', 'payment started for the donated amount');
    $peek = $other->request('index.php?option=com_jsm&view=order&id=' . $donOrder);
    check($peek['status'] === 404 && !str_contains($peek['body'], $donor), 'another member gets 404 for the donation order', (string) $peek['status']);

    $png = tempnam(sys_get_temp_dir(), 'slip');
    $img = imagecreatetruecolor(8, 8);
    imagestring($img, 1, 0, 0, $suffix, 0xFF00FF);
    imagepng($img, $png);
    $payPage = $reg->request('index.php?option=com_jsm&view=payment&id=' . $donPayId);
    $reg->request('index.php?option=com_jsm', ['task' => 'payment.slip', 'id' => $donPayId, Browser::token($payPage['body']) => 1, 'slip' => new \CURLFile($png, 'image/png', 'gift.png')]);
    @unlink($png);
    $detail = $su->request('administrator/index.php?option=com_jsm&view=payment&id=' . $donPayId);
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'payment.approve', 'id' => $donPayId, 'amount_received' => '25.00', Browser::token($detail['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_orders WHERE id = {$donOrder}") === 'paid' && (int) $one("SELECT payment_id FROM {$p}jsm_donations WHERE order_id = {$donOrder}") === $donPayId, 'approval marks the donation paid');

    $donReceipt = $row("SELECT * FROM {$p}jsm_receipts WHERE payment_id = {$donPayId}");
    $donRcId    = (int) ($donReceipt['id'] ?? 0);
    check($donReceipt !== null && $donReceipt['series'] === 'donation' && str_starts_with((string) $donReceipt['receipt_number'], 'D') && $donReceipt['payer_name'] === $donor, 'a donation receipt is issued in its own series', json_encode($donReceipt));

    $payPage = $reg->request('index.php?option=com_jsm&view=payment&id=' . $donPayId);
    $pdf     = $reg->request('index.php?option=com_jsm&task=receipt.download&id=' . $donRcId . '&' . Browser::token($payPage['body']) . '=1', null, false);
    check($pdf['status'] === 200 && str_starts_with($pdf['body'], '%PDF-'), 'donor downloads the donation receipt', (string) $pdf['status']);
    $otherTok = Browser::token($other->request('index.php?option=com_jsm&view=orders')['body']);
    $peek     = $other->request('index.php?option=com_jsm&task=receipt.download&id=' . $donRcId . '&' . $otherTok . '=1', null, false);
    check($peek['status'] === 404 && !str_starts_with($peek['body'], '%PDF-'), 'another member gets 404 for the donation receipt', (string) $peek['status']);

    check($manager->request('administrator/index.php?option=com_jsm&view=donations')['status'] === 403, 'donations page returns 403 to a Manager');
    $admDon = $mgr->request('administrator/index.php?option=com_jsm&view=donations&filter[search]=' . urlencode($donor));
    check($admDon['status'] === 200 && str_contains($admDon['body'], $donor) && !str_contains($admDon['body'], 'donations.export'), 'administrator sees the donation list without the export button');
    $exp = $mgr->request('administrator/index.php?option=com_jsm', ['task' => 'donations.export', Browser::token($admDon['body']) => 1]);
    check(!str_contains($exp['headers'], 'text/csv'), 'donation CSV export denied without jsm.export');
    $suDon = $su->request('administrator/index.php?option=com_jsm&view=donations&filter[search]=' . urlencode($donor));
    $exp   = $su->request('administrator/index.php?option=com_jsm', ['task' => 'donations.export', Browser::token($suDon['body']) => 1]);
    check(str_contains($exp['headers'], 'text/csv') && str_contains($exp['body'], $donor), 'donation CSV export returns the donor');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'donation.export' AND actor_id = {$ids['su']}") === 1, 'donation export audited');

    $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($jsmParams) . "' WHERE type = 'component' AND element = 'com_jsm'");
    $db->query("UPDATE {$p}jsm_notifications SET status = 'skipped' WHERE user_id = {$ids['reg']}"); // keep them away from any scheduler run

    // -------------------------------------------------------------------------------------------------
    step('Reports and CSV exports (Phase 7)');
    // A few days either side of today, so the range holds this run's payments whatever the site time zone is.
    $from    = gmdate('Y-m-d', time() - 2 * 86400);
    $to      = gmdate('Y-m-d', time() + 2 * 86400);
    $reports = $su->request('administrator/index.php?option=com_jsm&view=reports&from=' . $from . '&to=' . $to . '&granularity=day');
    check($reports['status'] === 200 && str_contains($reports['body'], 'Net revenue') && str_contains($reports['body'], 'task=reports.export'), 'super user sees the reports page with export buttons');
    check(str_contains($reports['body'], 'Members by country and type') && str_contains($reports['body'], 'value="member-list"'), 'reports page shows the members by country and type card with its exports');
    $paidNet = (string) $one("SELECT SUM(amount - refunded_amount) FROM {$p}jsm_payments WHERE status IN ('succeeded', 'partially_refunded', 'refunded') AND paid_at >= '{$from} 00:00:00' - INTERVAL 1 DAY");
    check($paidNet !== '' && $paidNet !== '0.00', 'this run produced paid revenue', $paidNet);

    $repToken = Browser::token($reports['body']);
    $export   = static fn (Browser $b, array $post): array => $b->request('administrator/index.php?option=com_jsm', ['task' => 'reports.export'] + $post);
    $csv      = $export($su, ['type' => 'payments', 'from' => $from, 'to' => $to, 'granularity' => 'day', $repToken => 1]);
    check(str_contains($csv['headers'], 'text/csv') && str_starts_with($csv['body'], "\xEF\xBB\xBFpayment_number,"), 'payments CSV export with BOM and header');
    check(str_contains($csv['body'], (string) ($pay['payment_number'] ?? '?')), 'the approved payment of this run is in the export');
    check((bool) preg_match('/Content-Disposition:[^\r\n]*attachment; filename="jsm-payments-/i', $csv['headers']) && (bool) preg_match('/Cache-Control:[^\r\n]*no-store/i', $csv['headers']), 'export is an attachment sent with no-store');
    check(!str_contains($csv['body'], 'tok_') && !str_contains(strtolower($csv['body']), 'provider_token_ref'), 'no saved-method token column in the export');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'report.export' AND actor_id = {$ids['su']}") === 1, 'report export audited');

    foreach (['revenue', 'plans', 'methods', 'refunds', 'orders', 'subscriptions', 'donations', 'donations-by-period', 'members-by-country', 'member-list'] as $type) {
        $r = $export($su, ['type' => $type, 'from' => $from, 'to' => $to, 'granularity' => 'month', $repToken => 1]);
        check(str_contains($r['headers'], 'text/csv') && substr_count($r['body'], "\n") >= 1, $type . ' CSV export works');
    }

    $list = $export($su, ['type' => 'member-list', 'from' => $from, 'to' => $to, $repToken => 1]);
    check(str_starts_with($list['body'], "\xEF\xBB\xBFmember_id,") && (bool) preg_match('/Content-Disposition:[^\r\n]*filename="jsm-member-list-current-\d{8}\.csv/i', $list['headers']), 'member list export has a header and is named after the scope');
    $list = $export($su, ['type' => 'member-list', 'scope' => 'all', 'from' => $from, 'to' => $to, $repToken => 1]);
    check(str_starts_with($list['body'], "\xEF\xBB\xBFmember_id,") && str_contains($list['headers'], 'jsm-member-list-all-'), 'member list export of all members works');
    $allPage = $su->request('administrator/index.php?option=com_jsm&view=reports&scope=all');
    check($allPage['status'] === 200 && str_contains($allPage['body'], '<option value="all" selected>'), 'reports page shows all members when asked');

    $before = (int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'report.export'");
    check(!str_contains($export($su, ['type' => 'payments', 'from' => $from, 'to' => $to])['headers'], 'text/csv'), 'export without CSRF token refused');
    check(!str_contains($export($su, ['type' => 'users', 'from' => $from, 'to' => $to, $repToken => 1])['headers'], 'text/csv'), 'unknown export type refused');
    check(!str_contains($export($su, ['type' => 'payments', 'from' => "{$from}' OR '1'='1", 'to' => $to, $repToken => 1])['headers'], 'text/csv'), 'malformed date refused');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'report.export'") === $before, 'refused exports leave no audit record');

    $bad = $su->request('administrator/index.php?option=com_jsm&view=reports&from=2026-02-30&to=' . $to);
    check($bad['status'] === 200 && str_contains($bad['body'], 'YYYY-MM-DD'), 'invalid report date shows a warning and the default period');

    check($mgr->request('administrator/index.php?option=com_jsm&view=reports')['status'] === 403, 'reports page returns 403 without jsm.reports.view');
    $admList = $mgr->request('administrator/index.php?option=com_jsm&view=members');
    $denied  = $export($mgr, ['type' => 'payments', 'from' => $from, 'to' => $to, Browser::token($admList['body']) => 1]);
    check(!str_contains($denied['headers'], 'text/csv') && (int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'report.export' AND actor_id = {$ids['adm']}") === 0, 'forged export denied without jsm.reports.view / jsm.export');

    // -------------------------------------------------------------------------------------------------
    step('Grant a membership by hand (1.11.0)');
    $db->query("INSERT INTO {$p}jsm_plans (title, alias, plan_type, price, currency, interval_unit, interval_count, trial_days, allow_auto_renew, fixed_end_month, fixed_end_day, state, access, language, created, modified)
        VALUES ('Live Grant {$suffix}', 'live-grant-{$suffix}', 'annual', 500.00, 'THB', 'year', 1, 0, 0, 12, 31, 1, 1, '*', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $grantPlan = (int) $db->insert_id;
    $planIds[] = $grantPlan;
    $target    = $ids['reg2'];
    $grantUrl  = 'administrator/index.php?option=com_jsm&view=grant&user_id=' . $target;
    $grantRows = fn (): string => (int) $one("SELECT COUNT(*) FROM {$p}jsm_orders WHERE user_id = {$target} AND subscription_id IN (SELECT id FROM {$p}jsm_subscriptions WHERE plan_id = {$grantPlan})")
        . '/' . (int) $one("SELECT COUNT(*) FROM {$p}jsm_payments WHERE user_id = {$target} AND provider = 'offline'");
    $post = fn (Browser $b, string $token, array $jform): array => $b->request('administrator/index.php?option=com_jsm', ['task' => 'grant.save', $token => 1, 'jform' => ['user_id' => $target, 'plan_id' => $grantPlan] + $jform]);
    check($mgr->request($grantUrl)['status'] === 403, 'grant form returns 403 without jsm.subscription.manage and jsm.payment.approve');
    $mgrList = $mgr->request('administrator/index.php?option=com_jsm&view=members');
    check(!str_contains($mgrList['body'], 'view=grant'), 'no grant button without either permission');
    $post($mgr, Browser::token($mgrList['body']), ['mode' => 'complimentary', 'note' => 'forged']);
    $post($mgr, Browser::token($mgrList['body']), ['mode' => 'offline', 'amount_received' => '500.00']);
    check($grantRows() === '0/0', 'forged grants denied without the permissions', $grantRows());

    $form = $su->request($grantUrl);
    $tok  = Browser::token($form['body']);
    check($form['status'] === 200 && str_contains($form['body'], 'name="jform[plan_id]"') && str_contains($form['body'], 'name="jform[mode]"') && str_contains($form['body'], 'Live Grant ' . $suffix), 'super user sees the grant form with the plan list');
    check(str_contains($form['body'], 'value="' . $target . '"'), 'user chosen on the way in is prefilled');
    check(str_contains($su->request('administrator/index.php?option=com_jsm&view=members')['body'], 'view=grant') && str_contains($su->request('administrator/index.php?option=com_jsm&view=subscriptions')['body'], 'view=grant'), 'Members and Subscriptions offer the grant button');

    $su->request('administrator/index.php?option=com_jsm', ['task' => 'grant.save', 'jform' => ['user_id' => $target, 'plan_id' => $grantPlan, 'mode' => 'complimentary', 'note' => 'no token']]);
    check($grantRows() === '0/0', 'grant without a CSRF token rejected');
    $post($su, $tok, ['mode' => 'complimentary', 'note' => '  ']);
    check($grantRows() === '0/0', 'complimentary grant without a reason refused');
    $post($su, $tok, ['mode' => 'offline', 'amount_received' => '499.99', 'reference' => 'LIVE-' . $suffix]);
    check($grantRows() === '0/0', 'offline grant with a different amount refused, nothing left behind');
    $post($su, $tok, ['mode' => 'gift']);
    check($grantRows() === '0/0', 'unknown grant mode refused');

    $post($su, $tok, ['mode' => 'complimentary', 'note' => 'Live honorary']);
    $gSub = $row("SELECT * FROM {$p}jsm_subscriptions WHERE user_id = {$target} AND plan_id = {$grantPlan}");
    $gOrd = $row("SELECT * FROM {$p}jsm_orders WHERE subscription_id = " . (int) ($gSub['id'] ?? 0));
    check($gSub !== null && $gSub['status'] === 'active' && preg_match('/-12-31 /', (string) $gSub['end_date']) === 1, 'complimentary grant activates the subscription with the fixed 31 December end', json_encode($gSub));
    check($gOrd !== null && $gOrd['status'] === 'paid' && $gOrd['total'] === '0.00' && $gOrd['discount_total'] === '500.00' && str_contains((string) $gOrd['notes'], 'Live honorary'), 'complimentary order is a zero-total paid order that keeps the reason', json_encode($gOrd));
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_payments WHERE order_id = " . (int) ($gOrd['id'] ?? 0)) === 0 && (int) $one("SELECT COUNT(*) FROM {$p}jsm_receipts WHERE order_id = " . (int) ($gOrd['id'] ?? 0)) === 0, 'complimentary grant records no payment and no receipt');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'subscription.admin_grant' AND entity_id = " . (int) ($gSub['id'] ?? 0) . " AND actor_id = {$ids['su']}") === 1, 'grant audited with the staff member');
    check($one("SELECT status FROM {$p}jsm_members WHERE user_id = {$target}") === 'active', 'member row exists for the granted user');

    // The same plan again, paid outside the system: a renewal that adds a whole year.
    $firstEnd = (string) $gSub['end_date'];
    $form     = $su->request($grantUrl);
    check(str_contains($form['body'], 'Live Grant ' . $suffix) && preg_match('/view=subscription&(?:amp;)?id=' . (int) $gSub['id'] . '\b/', $form['body']) === 1, 'the form lists the user\'s current subscriptions');
    $tok = Browser::token($form['body']);
    $post($su, $tok, ['mode' => 'offline', 'amount_received' => '500', 'reference' => 'LIVE-' . $suffix, 'note' => 'Cash at the desk']);
    $offPay = $row("SELECT * FROM {$p}jsm_payments WHERE user_id = {$target} AND provider = 'offline'");
    check($offPay !== null && $offPay['status'] === 'succeeded' && $offPay['amount'] === '500.00' && $offPay['provider_reference'] === 'LIVE-' . $suffix && (int) $offPay['verified_by'] === $ids['su'], 'offline grant records a succeeded payment by the staff member', json_encode($offPay));
    $newEnd = (string) $one("SELECT end_date FROM {$p}jsm_subscriptions WHERE id = " . (int) $gSub['id']);
    check($newEnd !== '' && substr($newEnd, 0, 4) === (string) ((int) substr($firstEnd, 0, 4) + 1) && substr($newEnd, 4) === substr($firstEnd, 4), 'renewal added one whole year to the fixed end date', $firstEnd . ' -> ' . $newEnd);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_receipts WHERE payment_id = " . (int) ($offPay['id'] ?? 0)) === 1 && (int) $one("SELECT COUNT(*) FROM {$p}jsm_notifications WHERE event = 'receipt' AND status = 'queued' AND user_id = {$target}") === 1, 'a receipt was issued and its e-mail queued (not sent)');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_notifications WHERE event = 'order_created' AND related_type = 'order' AND related_id IN (SELECT id FROM {$p}jsm_orders WHERE subscription_id = " . (int) $gSub['id'] . ")") === 0, 'no "please pay" e-mail for a staff grant');

    $post($su, $tok, ['mode' => 'offline', 'amount_received' => '500', 'reference' => 'LIVE-' . $suffix]);
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_payments WHERE user_id = {$target} AND provider = 'offline'") === 1 && $newEnd === (string) $one("SELECT end_date FROM {$p}jsm_subscriptions WHERE id = " . (int) $gSub['id']), 'a reference already used is refused and changes nothing');

    $payPage = $su->request('administrator/index.php?option=com_jsm&view=payment&id=' . (int) $offPay['id']);
    check($payPage['status'] === 200 && str_contains($payPage['body'], 'Recorded by staff (offline)') && str_contains($payPage['body'], 'Cash at the desk') && str_contains($payPage['body'], 'task=receipt.download'), 'payment page shows the method title, the note and the receipt');

    $methods = $su->request('administrator/index.php?option=com_jsm&view=paymentmethods');
    check($methods['status'] === 200 && !str_contains($methods['body'], 'Recorded by staff'), 'the offline method is not listed under Payment Methods');
    $offMethod = (int) $one("SELECT id FROM {$p}jsm_payment_methods WHERE plugin = 'offline'");
    $su->request('administrator/index.php?option=com_jsm&view=paymentmethods', ['task' => 'paymentmethod.publish', 'id' => $offMethod, Browser::token($methods['body']) => 1]);
    check($offMethod > 0 && (int) $one("SELECT state FROM {$p}jsm_payment_methods WHERE id = {$offMethod}") === 0, 'forged publish of the offline method refused');
    $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'payment_method' AND entity_id = {$offMethod}");

    // -------------------------------------------------------------------------------------------------
    step('Choose a plan while registering (1.12.0)');
    // Joomla sends its registration and activation mails itself, synchronously. Registering is only done when the
    // site cannot deliver mail anywhere real: mail off, or SMTP into the local sink (127.0.0.1/localhost:2525).
    $mailOnline = preg_match('/public \$mailonline\s*=\s*(true|false|1|0)\b/i', $config, $mm) ? in_array(strtolower($mm[1]), ['true', '1'], true) : true;
    $smtpPort   = preg_match('/public \$smtpport\s*=\s*\'?(\d+)/', $config, $mm) ? (int) $mm[1] : 0;
    $mailSafe   = !$mailOnline || ($val('mailer') === 'smtp' && in_array($val('smtphost'), ['127.0.0.1', 'localhost'], true) && $smtpPort === 2525);
    echo '  mail: mailonline=' . ($mailOnline ? 'true' : 'false') . ' mailer=' . $val('mailer') . ' smtp=' . $val('smtphost') . ':' . $smtpPort . ' -> ' . ($mailSafe ? 'safe, registering users' : 'NOT SAFE, registration sub-steps skipped') . "\n";

    $usersRow    = $row("SELECT params FROM {$p}extensions WHERE type = 'component' AND element = 'com_users'");
    $usersParams = (string) ($usersRow['params'] ?? '');
    $setUsers    = static function (int $allow, int $activation) use ($db, $p, $usersParams): void {
        $cur                          = json_decode($usersParams !== '' ? $usersParams : '{}', true);
        $cur                          = is_array($cur) ? $cur : [];
        $cur['allowUserRegistration'] = $allow;
        $cur['useractivation']        = $activation;
        $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string((string) json_encode($cur)) . "' WHERE type = 'component' AND element = 'com_users'");
    };

    $mkPlan = static function (string $label, int $state, int $access) use ($db, $p, $suffix, &$planIds): int {
        $db->query("INSERT INTO {$p}jsm_plans (title, alias, plan_type, price, currency, interval_unit, interval_count, trial_days, allow_auto_renew, state, access, language, created, modified)
            VALUES ('Signup {$label} {$suffix}', 'signup-{$label}-{$suffix}', 'monthly', 120.00, 'THB', 'month', 1, 0, 0, {$state}, {$access}, '*', UTC_TIMESTAMP(), UTC_TIMESTAMP())");

        return $planIds[] = (int) $db->insert_id;
    };
    $sgPlan     = $mkPlan('visible', 1, 1);
    $sgHidden   = $mkPlan('hidden', 1, 2);
    $sgArchived = $mkPlan('archived', 2, 1);
    $sgTitle    = "Signup visible {$suffix}";
    $selected   = static fn (string $html, int $planId): bool => preg_match('/<option value="' . $planId . '"[^>]*\bselected\b/', $html) === 1;
    $register   = static function (Browser $b, string $key, int $planId) use ($suffix, $pass): array {
        $page = $b->request('index.php?option=com_users&view=registration');
        $name = "jsmt_{$key}_{$suffix}";

        return $b->request('index.php?option=com_users&task=registration.register', [
            Browser::token($page['body']) => 1,
            'jform' => [
                'name' => "JSM Signup {$key}", 'username' => $name, 'password1' => $pass, 'password2' => $pass,
                'email1' => $name . '@example.invalid', 'email2' => $name . '@example.invalid', 'jsm' => ['plan_id' => (string) $planId],
            ],
        ]);
    };
    $userRow    = static fn (string $key): ?array => $row("SELECT id, block FROM {$p}users WHERE username = 'jsmt_{$key}_{$suffix}'");
    $signupPlan = static fn (string $key): ?string => $one("SELECT signup_plan_id FROM {$p}jsm_members WHERE user_id = (SELECT id FROM {$p}users WHERE username = 'jsmt_{$key}_{$suffix}')");
    $signedIn   = static fn (Browser $b): bool => str_contains($b->request('index.php?option=com_users&view=login')['body'], 'user.logout');

    $setUsers(1, 0);

    // The plan page offers registration only when Joomla allows it (no mail involved).
    $guest = new Browser($url);
    $page  = $guest->request('index.php?option=com_jsm&view=plan&id=' . $sgPlan);
    check($page['status'] === 200 && str_contains($page['body'], 'jsm-register-to-subscribe') && preg_match('#(view=registration|/users/registration)[^"]*plan_id=' . $sgPlan . '\b#', $page['body']) === 1, 'plan page shows "Register to subscribe" to a guest when registration is allowed');
    $member = new Browser($url);
    check($member->siteLogin($uname('reg2'), $pass) && !str_contains($member->request('index.php?option=com_jsm&view=plan&id=' . $sgPlan)['body'], 'jsm-register-to-subscribe'), 'plan page hides it from a signed-in user');
    $setUsers(0, 0);
    check(!str_contains($guest->request('index.php?option=com_jsm&view=plan&id=' . $sgPlan)['body'], 'jsm-register-to-subscribe'), 'plan page hides it when registration is off');
    $setUsers(1, 0);

    // The registration form lists only what the public may buy, and preselects.
    $form = $guest->request('index.php?option=com_users&view=registration');
    check(str_contains($form['body'], 'name="jform[jsm][plan_id]"') && str_contains($form['body'], $sgTitle) && str_contains($form['body'], 'No membership now'), 'registration form lists the public plan and "No membership now"');
    check(!str_contains($form['body'], "Signup hidden {$suffix}") && !str_contains($form['body'], "Signup archived {$suffix}"), 'members-only and archived plans are not listed');
    check(!$selected($form['body'], $sgPlan), 'nothing preselected by default');
    check($selected($guest->request('index.php?option=com_users&view=registration&plan_id=' . $sgPlan)['body'], $sgPlan), '?plan_id= preselects the plan');
    check(!$selected($guest->request('index.php?option=com_users&view=registration&plan_id=' . $sgHidden)['body'], $sgHidden), 'a hidden plan id in the URL is not selectable');

    // A guest posting checkout.place goes to login with a return to that checkout, and the form remembers the plan.
    $g2   = new Browser($url);
    $post = $g2->request('index.php?option=com_jsm&task=checkout.place', ['plan_id' => $sgPlan], false);
    $loc  = preg_match('/^Location:\s*(\S+)/mi', $post['headers'], $mm) ? $mm[1] : '';
    parse_str((string) parse_url($loc, PHP_URL_QUERY), $q);
    $ret  = base64_decode(urldecode((string) ($q['return'] ?? '')), true) ?: '';
    check(str_contains($loc, 'login') && $ret !== '' && str_contains($ret, 'checkout') && str_contains($ret, 'plan_id=' . $sgPlan), 'guest POST to checkout.place lands on login with a return to that checkout', $loc);
    check($selected($g2->request('index.php?option=com_users&view=registration')['body'], $sgPlan), 'registering after being sent to login preselects the plan');

    if (!$mailSafe) {
        echo "  [SKIP] registration sub-steps (register with a plan, activation none/admin, no plan, forged plan): this site could send real mail; point mailer at the local SMTP sink on port 2525 or switch mail off to run them\n";
    } else {
        // 1. Activation none: signed in at once, then sent to checkout once.
        $b1  = new Browser($url);
        $res = $register($b1, 'sg1', $sgPlan);
        $u1  = $userRow('sg1');
        check($u1 !== null && (int) $u1['block'] === 0, 'user registered with a plan (activation none)');
        check(str_contains($res['url'], 'checkout') && str_contains($res['body'], $sgTitle), 'registering with a plan lands on checkout for it', $res['url']);
        check($signedIn($b1) && !str_contains($b1->request('index.php?option=com_users&view=login')['url'], 'checkout'), 'the new user is signed in and the redirect happens only once');
        check($signupPlan('sg1') === null && (int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'member.signup_plan' AND actor_id = " . (int) ($u1['id'] ?? 0)) === 1, 'remembered plan used up and the choice audited');

        // 2. Admin activation: remembered, not signed in, redirected after the first login only.
        $setUsers(1, 2);
        $b2  = new Browser($url);
        $register($b2, 'sg2', $sgPlan);
        $u2  = $userRow('sg2');
        check($u2 !== null && (int) $u2['block'] === 1 && $signupPlan('sg2') === (string) $sgPlan && !$signedIn($b2), 'admin activation: plan remembered, user blocked and not signed in');
        $db->query("UPDATE {$p}users SET block = 0, activation = '' WHERE id = " . (int) $u2['id']);
        $login = $b2->request('index.php?option=com_users&view=login');
        $r     = $b2->request('index.php?option=com_users&task=user.login', ['username' => $uname('sg2'), 'password' => $pass, 'return' => base64_encode($url . '/index.php'), Browser::token($login['body']) => 1]);
        check(str_contains($r['url'], 'checkout') && str_contains($r['body'], $sgTitle), 'first login after activation goes to checkout for the plan', $r['url']);
        check(!str_contains($b2->request('index.php?option=com_users&view=login')['url'], 'checkout') && $signupPlan('sg2') === null, 'the second page view is not redirected and the plan is gone');
        $setUsers(1, 0);

        // 3. No membership now.
        $b3 = new Browser($url);
        $register($b3, 'sg3', 0);
        check($userRow('sg3') !== null && $signupPlan('sg3') === null && !$signedIn($b3), 'registering with "No membership now" remembers nothing and does not sign in');
        check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'member.signup_plan' AND actor_id = " . (int) ($userRow('sg3')['id'] ?? 0)) === 0, 'and writes no signup audit row');

        // 4. Forged plan ids are ignored; registration still succeeds.
        foreach (['sg4' => $sgHidden, 'sg5' => $sgArchived, 'sg6' => 99999999] as $key => $forged) {
            $bx = new Browser($url);
            $register($bx, $key, $forged);
            check($userRow($key) !== null && $signupPlan($key) === null && !$signedIn($bx), 'forged plan id ' . $forged . ' ignored, account still created');
        }
    }

    // -------------------------------------------------------------------------------------------------
    step('Joomla user deletion (plg_system_jsm)');
    $userList = $su->request('administrator/index.php?option=com_users&view=users');
    $su->request('administrator/index.php?option=com_users&view=users', ['task' => 'users.delete', 'cid' => [$ids['reg']], 'boxchecked' => 1, Browser::token($userList['body']) => 1]);
    check((int) $one("SELECT COUNT(*) FROM {$p}users WHERE id = {$ids['reg']}") === 0, 'Joomla user deleted through com_users');
    $m = $row("SELECT status FROM {$p}jsm_members WHERE id = {$memberId}");
    check($m !== null && $m['status'] === 'user_deleted', 'member row kept and flagged user_deleted');
    check((int) $one("SELECT COUNT(*) FROM {$p}jsm_audit_logs WHERE action = 'member.user_deleted' AND entity_id = {$memberId}") === 1, 'user deletion audited');
} finally {
    step('Cleanup');
    check(Browser::$phpNoise === [], 'no PHP warnings, notices or deprecations on any page', implode(' | ', Browser::$phpNoise));

    // Phase 5 fixtures (children first; test site only).
    foreach ($p5['subs'] as $s) {
        $db->query("UPDATE {$p}jsm_subscriptions SET status = '" . $db->real_escape_string($s['status']) . "', end_date = " . ($s['end_date'] === null ? 'NULL' : "'" . $s['end_date'] . "'") . ' WHERE id = ' . (int) $s['id']);
    }

    if ($p5['pagecache'] !== null) {
        $db->query("UPDATE {$p}extensions SET enabled = " . (int) $p5['pagecache'] . " WHERE type = 'plugin' AND folder = 'system' AND element = 'cache'");
    }

    $res = $db->query("SELECT id, stored_path FROM {$p}jsm_downloads WHERE title LIKE 'P5 Guide {$suffix}'");

    foreach ($res ? $res->fetch_all() : [] as [$dlId, $dlPath]) {
        @unlink(dirname($site) . '/jsm_private/' . $dlPath);
        $db->query("DELETE FROM {$p}jsm_download_logs WHERE download_id = " . (int) $dlId);
        $db->query("DELETE FROM {$p}jsm_plan_access WHERE resource_type = 'download' AND resource_id = " . (int) $dlId);
        $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'download' AND entity_id = " . (int) $dlId);
        $db->query("DELETE FROM {$p}jsm_downloads WHERE id = " . (int) $dlId);
    }

    $resources = ['article' => $p5['articles'], 'category' => [$p5['cat']], 'menu' => [$p5['menu']], 'module' => [$p5['module']]];

    foreach ($resources as $type => $rids) {
        $in  = implode(',', array_map('intval', $rids) ?: [0]);
        $res = $db->query("SELECT id FROM {$p}jsm_access_rules WHERE resource_type = '{$type}' AND resource_id IN ({$in})");

        foreach ($res ? $res->fetch_all() : [] as [$ruleId]) {
            $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'access_rule' AND entity_id = " . (int) $ruleId);
        }

        $db->query("DELETE FROM {$p}jsm_access_rules WHERE resource_type = '{$type}' AND resource_id IN ({$in})");
        $db->query("DELETE FROM {$p}jsm_plan_access WHERE resource_type = '{$type}' AND resource_id IN ({$in})");
    }

    if ($p5['articles'] !== []) {
        $in = implode(',', array_map('intval', $p5['articles']));
        $db->query("DELETE FROM {$p}content_frontpage WHERE content_id IN ({$in})");
        $db->query("DELETE FROM {$p}content WHERE id IN ({$in})");
    }

    if ($p5['cat'] > 0) {
        $db->query("DELETE FROM {$p}categories WHERE id = {$p5['cat']}");
        $db->query("UPDATE {$p}categories SET rgt = rgt - 2 WHERE id = 1 AND rgt = " . ($p5['rootRgt'] + 2));
    }

    if ($p5['menu'] > 0) {
        $db->query("DELETE FROM {$p}menu WHERE id = {$p5['menu']}");
        $db->query("UPDATE {$p}menu SET rgt = rgt - 2 WHERE id = 1 AND rgt = " . ($p5['menuRgt'] + 2));
    }

    if ($p5['module'] > 0) {
        $db->query("DELETE FROM {$p}modules_menu WHERE moduleid = {$p5['module']}");
        $db->query("DELETE FROM {$p}modules WHERE id = {$p5['module']}");
    }

    check((int) $one("SELECT COUNT(*) FROM {$p}content WHERE alias LIKE 'p5-%-{$suffix}'") === 0 && (int) $one("SELECT COUNT(*) FROM {$p}jsm_downloads WHERE title LIKE 'P5 Guide {$suffix}'") === 0, 'access-control fixtures removed');

    foreach (array_keys($users) as $key) {
        if ((int) $one("SELECT COUNT(*) FROM {$p}users WHERE id = " . $ids[$key]) > 0) {
            $cli('user:delete --username=' . $uname($key));
        }
    }

    // Registration step: put the com_users options back whatever happened, then remove the users it registered.
    if (isset($usersParams)) {
        $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($usersParams) . "' WHERE type = 'component' AND element = 'com_users'");
    }

    $res = $db->query("SELECT id, username FROM {$p}users WHERE username LIKE 'jsmt\\_sg%\\_{$suffix}'");

    foreach ($res ? $res->fetch_all() : [] as [$sgId, $sgName]) {
        $ids['sg' . $sgId] = (int) $sgId;
        $cli('user:delete --username=' . escapeshellarg((string) $sgName));
    }

    $idList = implode(',', $ids);
    $mIds   = [];
    $res    = $db->query("SELECT id FROM {$p}jsm_members WHERE user_id IN ({$idList})");

    foreach ($res ? $res->fetch_all() : [] as [$mid]) {
        $mIds[] = (int) $mid;
    }

    $planList = implode(',', array_filter($planIds) ?: [0]);
    $mList    = implode(',', $mIds ?: [0]);
    // Billing rows of the throwaway users (test site only; children first).
    if (isset($jsmParams)) {
        $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($jsmParams) . "' WHERE type = 'component' AND element = 'com_jsm'");
    }

    $db->query("DELETE FROM {$p}jsm_donations WHERE user_id IN ({$idList})");
    $db->query("DELETE h FROM {$p}jsm_subscription_history h JOIN {$p}jsm_subscriptions s ON s.id = h.subscription_id WHERE s.user_id IN ({$idList})");
    $db->query("DELETE u FROM {$p}jsm_coupon_usages u JOIN {$p}jsm_orders o ON o.id = u.order_id WHERE o.user_id IN ({$idList})");
    $db->query("DELETE i FROM {$p}jsm_order_items i JOIN {$p}jsm_orders o ON o.id = i.order_id WHERE o.user_id IN ({$idList})");
    $res = $db->query("SELECT slip_path FROM {$p}jsm_payments WHERE user_id IN ({$idList}) AND slip_path IS NOT NULL");

    foreach ($res ? $res->fetch_all() : [] as [$slipPath]) {
        @unlink(dirname($site) . '/jsm_private/' . $slipPath);
    }

    $db->query("DELETE FROM {$p}jsm_notifications WHERE related_type = 'receipt' AND related_id IN (SELECT id FROM {$p}jsm_receipts WHERE user_id IN ({$idList}))");
    $db->query("DELETE FROM {$p}jsm_receipts WHERE user_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_notifications WHERE user_id IN ({$idList})
        OR (related_type = 'subscription' AND related_id IN (SELECT id FROM {$p}jsm_subscriptions WHERE user_id IN ({$idList})))
        OR (related_type = 'order' AND related_id IN (SELECT id FROM {$p}jsm_orders WHERE user_id IN ({$idList})))
        OR (related_type = 'payment' AND related_id IN (SELECT id FROM {$p}jsm_payments WHERE user_id IN ({$idList})))");
    $db->query("DELETE FROM {$p}jsm_audit_logs WHERE action = 'notification.requeue' AND actor_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_task_runs WHERE trigger_source = 'admin' AND routine = 'jsm.subscriptions.grace' AND started >= '" . $liveStarted . "'");
    $db->query("DELETE t FROM {$p}jsm_transactions t JOIN {$p}jsm_payments y ON y.id = t.payment_id WHERE y.user_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'payment' AND entity_id IN (SELECT id FROM {$p}jsm_payments WHERE user_id IN ({$idList}))");
    $db->query("DELETE FROM {$p}jsm_payments WHERE user_id IN ({$idList})");

    if (isset($bankParams)) {
        $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($bankParams) . "' WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'bank'");
        $db->query("UPDATE {$p}jsm_payment_methods SET state = 0 WHERE plugin = 'bank'");
        $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'payment_method'");
    }

    if (isset($twoParams)) {
        $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($twoParams) . "' WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'twoctwop'");
        $db->query("UPDATE {$p}jsm_payment_methods SET state = 0 WHERE plugin = 'twoctwop'");
        $db->query("DELETE FROM {$p}jsm_webhook_events WHERE provider = 'twoctwop' AND received_at >= '{$liveStarted}'");
    }

    $db->query("DELETE FROM {$p}jsm_orders WHERE user_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_subscriptions WHERE user_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_coupons WHERE code LIKE 'LIVE" . strtoupper($suffix) . "'");
    $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type IN ('order', 'subscription', 'coupon') AND actor_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_plans WHERE id IN ({$planList}) OR title LIKE '%{$suffix}%'");
    $db->query("DELETE FROM {$p}jsm_members WHERE id IN ({$mList})");
    $db->query("DELETE FROM {$p}jsm_audit_logs WHERE (entity_type = 'member' AND entity_id IN ({$mList})) OR (entity_type = 'plan' AND entity_id IN ({$planList})) OR actor_id IN ({$idList})");
    check((int) $one("SELECT COUNT(*) FROM {$p}users WHERE username LIKE 'jsmt\\_%\\_{$suffix}'") === 0, 'throwaway users removed');
}

echo "\nResult: " . Tally::$passed . ' passed, ' . Tally::$failed . " failed\n";
exit(Tally::$failed === 0 ? 0 : 1);
