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

    $detail = $su->request('administrator/index.php?option=com_jsm&view=payment&id=' . $payId);
    $su->request('administrator/index.php?option=com_jsm', ['task' => 'payment.refund', 'id' => $payId, 'amount' => '99.00', 'reason' => 'Live goodwill', 'external_reference' => 'TRF-' . $suffix, Browser::token($detail['body']) => 1]);
    check($one("SELECT status FROM {$p}jsm_payments WHERE id = {$payId}") === 'partially_refunded' && $one("SELECT refunded_amount FROM {$p}jsm_payments WHERE id = {$payId}") === '99.00', 'manual refund recorded');
    $history = $reg->request('index.php?option=com_jsm&view=payments');
    check($history['status'] === 200 && str_contains($history['body'], (string) $pay['payment_number']), 'payment appears in the member payment history');
    @unlink($png);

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

    foreach (array_keys($users) as $key) {
        if ((int) $one("SELECT COUNT(*) FROM {$p}users WHERE id = " . $ids[$key]) > 0) {
            $cli('user:delete --username=' . $uname($key));
        }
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
    $db->query("DELETE h FROM {$p}jsm_subscription_history h JOIN {$p}jsm_subscriptions s ON s.id = h.subscription_id WHERE s.user_id IN ({$idList})");
    $db->query("DELETE u FROM {$p}jsm_coupon_usages u JOIN {$p}jsm_orders o ON o.id = u.order_id WHERE o.user_id IN ({$idList})");
    $db->query("DELETE i FROM {$p}jsm_order_items i JOIN {$p}jsm_orders o ON o.id = i.order_id WHERE o.user_id IN ({$idList})");
    $res = $db->query("SELECT slip_path FROM {$p}jsm_payments WHERE user_id IN ({$idList}) AND slip_path IS NOT NULL");

    foreach ($res ? $res->fetch_all() : [] as [$slipPath]) {
        @unlink(dirname($site) . '/jsm_private/' . $slipPath);
    }

    $db->query("DELETE t FROM {$p}jsm_transactions t JOIN {$p}jsm_payments y ON y.id = t.payment_id WHERE y.user_id IN ({$idList})");
    $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'payment' AND entity_id IN (SELECT id FROM {$p}jsm_payments WHERE user_id IN ({$idList}))");
    $db->query("DELETE FROM {$p}jsm_payments WHERE user_id IN ({$idList})");

    if (isset($bankParams)) {
        $db->query("UPDATE {$p}extensions SET params = '" . $db->real_escape_string($bankParams) . "' WHERE type = 'plugin' AND folder = 'jsmpayment' AND element = 'bank'");
        $db->query("UPDATE {$p}jsm_payment_methods SET state = 0 WHERE plugin = 'bank'");
        $db->query("DELETE FROM {$p}jsm_audit_logs WHERE entity_type = 'payment_method'");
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
