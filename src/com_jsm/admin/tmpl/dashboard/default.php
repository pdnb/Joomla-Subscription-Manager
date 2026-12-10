<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

/** @var \Jsm\Component\Jsm\Administrator\View\Dashboard\HtmlView $this */
$s   = $this->stats;
$esc = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$currency    = $this->defaultCurrency;
$revenueList = static function (array $byCurrency) use ($currency): string {
    if ($byCurrency === []) {
        return JsmHtml::money('0.00', $currency);
    }

    $out = [];

    foreach ($byCurrency as $currency => $amount) {
        $out[] = JsmHtml::money((string) $amount, (string) $currency);
    }

    return implode('<br>', $out);
};

$cards = [
    ['COM_JSM_STAT_TOTAL_MEMBERS', (int) $s['totalMembers'], 'icon-users'],
    ['COM_JSM_STAT_ACTIVE_MEMBERS', (int) $s['activeMembers'], 'icon-check'],
    ['COM_JSM_STAT_PENDING_PAYMENTS', (int) $s['pendingPayments'], 'icon-clock'],
    ['COM_JSM_STAT_EXPIRED_MEMBERS', (int) $s['expiredMembers'], 'icon-times'],
    ['COM_JSM_STAT_NEW_SUBSCRIPTIONS', (int) $s['newSubscriptions'], 'icon-plus'],
];
?>
<div class="jsm-dashboard" id="jsm-dashboard">
    <div class="row g-3 mb-3">
        <?php foreach ($cards as [$label, $value, $icon]) : ?>
            <div class="col-6 col-md-4 col-xl">
                <div class="card h-100 jsm-stat">
                    <div class="card-body">
                        <div class="text-muted small"><span class="<?php echo $icon; ?>" aria-hidden="true"></span> <?php echo Text::_($label); ?></div>
                        <div class="fs-3 fw-bold"><?php echo $value; ?></div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-md-4">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small"><?php echo Text::_('COM_JSM_STAT_TOTAL_REVENUE'); ?></div>
                <div class="fs-4 fw-bold"><?php echo $revenueList($s['totalRevenue']); ?></div>
            </div></div>
        </div>
        <div class="col-md-4">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small"><?php echo Text::_('COM_JSM_STAT_MONTHLY_REVENUE'); ?></div>
                <div class="fs-4 fw-bold"><?php echo $revenueList($s['monthlyRevenue']); ?></div>
            </div></div>
        </div>
        <div class="col-md-4">
            <div class="card h-100"><div class="card-body">
                <div class="text-muted small"><?php echo Text::_('COM_JSM_STAT_RENEWALS'); ?></div>
                <div class="fs-4 fw-bold">
                    <?php echo Text::sprintf('COM_JSM_STAT_RENEWALS_VALUE', (int) $s['renewals']['paid'], (int) $s['renewals']['created']); ?>
                </div>
            </div></div>
        </div>
    </div>
    <p class="small text-muted"><?php echo Text::_('COM_JSM_REVENUE_DEFINITION'); ?></p>

    <div class="row g-3">
        <div class="col-lg-6">
            <div class="card">
                <h2 class="card-header h5"><?php echo Text::_('COM_JSM_RECENT_TRANSACTIONS'); ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <caption class="visually-hidden"><?php echo Text::_('COM_JSM_RECENT_TRANSACTIONS'); ?></caption>
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('JDATE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_ORDER'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_MEMBER'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_TYPE'); ?></th>
                            <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_AMOUNT'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php if ($s['recentTransactions'] === []) : ?>
                            <tr><td colspan="5" class="text-muted"><?php echo Text::_('COM_JSM_NO_DATA'); ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($s['recentTransactions'] as $t) : ?>
                            <tr>
                                <td><?php echo HTMLHelper::_('date', $t->created, Text::_('DATE_FORMAT_LC5')); ?></td>
                                <td><?php echo $esc($t->order_number); ?></td>
                                <td><?php echo $esc($t->user_name ?? Text::_('COM_JSM_DELETED_USER')); ?></td>
                                <td><?php echo JsmHtml::statusBadge((string) $t->type); ?> <?php echo JsmHtml::statusBadge((string) $t->status); ?></td>
                                <td class="text-end"><?php echo JsmHtml::money((string) $t->amount, (string) $t->currency); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card">
                <h2 class="card-header h5"><?php echo Text::_('COM_JSM_UPCOMING_EXPIRATIONS'); ?></h2>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <caption class="visually-hidden"><?php echo Text::_('COM_JSM_UPCOMING_EXPIRATIONS'); ?></caption>
                        <thead><tr>
                            <th scope="col"><?php echo Text::_('COM_JSM_END_DATE'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_MEMBER'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_PLAN'); ?></th>
                            <th scope="col"><?php echo Text::_('COM_JSM_AUTO_RENEW'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php if ($s['upcomingExpirations'] === []) : ?>
                            <tr><td colspan="4" class="text-muted"><?php echo Text::_('COM_JSM_NO_DATA'); ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($s['upcomingExpirations'] as $e) : ?>
                            <tr>
                                <td><?php echo HTMLHelper::_('date', $e->end_date, Text::_('DATE_FORMAT_LC4')); ?></td>
                                <td><?php echo $esc($e->user_name ?? Text::_('COM_JSM_DELETED_USER')); ?></td>
                                <td><?php echo $esc($e->plan_title); ?></td>
                                <td><?php echo JsmHtml::statusBadge((string) $e->auto_renew_status); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
