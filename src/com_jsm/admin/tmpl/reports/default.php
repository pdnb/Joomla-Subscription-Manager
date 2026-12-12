<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Jsm\Component\Jsm\Administrator\Service\ReportService;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Reports\HtmlView $this */
$r      = $this->report;
$money  = static fn (string $amount, string $currency): string => JsmHtml::money($amount, $currency);
$export = function (string $type): string {
    if (!$this->canExport) {
        return '';
    }

    return '<form action="' . Route::_('index.php?option=com_jsm&task=reports.export') . '" method="post" class="d-inline">'
        . '<input type="hidden" name="type" value="' . $this->escape($type) . '">'
        . '<input type="hidden" name="from" value="' . $this->escape($this->from) . '">'
        . '<input type="hidden" name="to" value="' . $this->escape($this->to) . '">'
        . '<input type="hidden" name="granularity" value="' . $this->escape($this->granularity) . '">'
        . HTMLHelper::_('form.token')
        . '<button type="submit" class="btn btn-sm btn-outline-secondary"><span class="icon-download" aria-hidden="true"></span> '
        . Text::_('COM_JSM_REPORTS_EXPORT_CSV') . '</button></form>';
};
$moneyTable = function (array $rows, array $lead) use ($money): string {
    if ($rows === []) {
        return '<p class="text-muted">' . Text::_('COM_JSM_REPORTS_NO_DATA') . '</p>';
    }

    $html = '<table class="table table-sm"><thead><tr>';

    foreach ($lead as $key => $label) {
        $html .= '<th scope="col">' . Text::_($label) . '</th>';
    }

    $html .= '<th scope="col" class="text-end">' . Text::_('COM_JSM_REPORTS_PAYMENTS') . '</th><th scope="col" class="text-end">' . Text::_('COM_JSM_REPORTS_GROSS')
        . '</th><th scope="col" class="text-end">' . Text::_('COM_JSM_REPORTS_REFUNDED') . '</th><th scope="col" class="text-end">' . Text::_('COM_JSM_REPORTS_NET') . '</th></tr></thead><tbody>';

    foreach ($rows as $row) {
        $html .= '<tr>';

        foreach (array_keys($lead) as $key) {
            $html .= '<td>' . $this->escape((string) $row[$key]) . '</td>';
        }

        $html .= '<td class="text-end">' . (int) $row['payments'] . '</td><td class="text-end">' . $money($row['gross'], $row['currency'])
            . '</td><td class="text-end">' . $money($row['refunded'], $row['currency']) . '</td><td class="text-end fw-bold">' . $money($row['net'], $row['currency']) . '</td></tr>';
    }

    return $html . '</tbody></table>';
};
?>
<div id="j-main-container" class="j-main-container">
    <form action="<?php echo Route::_('index.php?option=com_jsm&view=reports'); ?>" method="get" class="row g-2 align-items-end mb-3">
        <input type="hidden" name="option" value="com_jsm">
        <input type="hidden" name="view" value="reports">
        <div class="col-auto">
            <label for="report-from" class="form-label"><?php echo Text::_('COM_JSM_REPORTS_FROM'); ?></label>
            <input type="date" id="report-from" name="from" class="form-control" value="<?php echo $this->escape($this->from); ?>" required>
        </div>
        <div class="col-auto">
            <label for="report-to" class="form-label"><?php echo Text::_('COM_JSM_REPORTS_TO'); ?></label>
            <input type="date" id="report-to" name="to" class="form-control" value="<?php echo $this->escape($this->to); ?>" required>
        </div>
        <div class="col-auto">
            <label for="report-granularity" class="form-label"><?php echo Text::_('COM_JSM_REPORTS_GROUP_BY'); ?></label>
            <select id="report-granularity" name="granularity" class="form-select">
                <?php foreach (ReportService::GRANULARITIES as $g) : ?>
                    <option value="<?php echo $g; ?>"<?php echo $g === $this->granularity ? ' selected' : ''; ?>><?php echo Text::_('COM_JSM_REPORTS_BY_' . strtoupper($g)); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JSM_REPORTS_SHOW'); ?></button></div>
        <div class="col-12 small text-muted"><?php echo Text::sprintf('COM_JSM_REPORTS_DEFINITION', $this->escape($this->zoneName)); ?></div>
    </form>

    <section class="card mb-3"><div class="card-body">
        <h2 class="h4 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_REVENUE'); ?> <?php echo $export('revenue'); ?></h2>
        <?php echo $moneyTable($r['revenue'], ['currency' => 'COM_JSM_FIELD_CURRENCY']); ?>
        <?php if ($r['refunds'] !== []) : ?>
            <p class="small"><?php echo Text::_('COM_JSM_REPORTS_REFUNDS_MADE'); ?>
                <?php echo implode(', ', array_map(static fn (array $f): string => (int) $f['refunds'] . ' × ' . $money($f['amount'], $f['currency']), $r['refunds'])); ?>
                <?php echo $export('refunds'); ?></p>
        <?php endif; ?>
        <h3 class="h5"><?php echo Text::_('COM_JSM_REPORTS_BY_PERIOD'); ?></h3>
        <?php echo $moneyTable($r['periods'], ['period' => 'COM_JSM_REPORTS_PERIOD', 'currency' => 'COM_JSM_FIELD_CURRENCY']); ?>
    </div></section>

    <section class="card mb-3"><div class="card-body">
        <h2 class="h4 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_DONATIONS'); ?> <?php echo $export('donations'); ?></h2>
        <dl class="row mb-2">
            <?php foreach (['count', 'donors'] as $key) : ?>
                <dt class="col-sm-3"><?php echo Text::_('COM_JSM_REPORTS_DONATIONS_' . strtoupper($key)); ?></dt><dd class="col-sm-3"><?php echo (int) $r['donations'][$key]; ?></dd>
            <?php endforeach; ?>
            <?php foreach (['gross', 'refunded', 'net', 'average'] as $key) : ?>
                <dt class="col-sm-3"><?php echo Text::_('COM_JSM_REPORTS_DONATIONS_' . strtoupper($key)); ?></dt><dd class="col-sm-3"><?php echo $money($r['donations'][$key], $r['donations']['currency']); ?></dd>
            <?php endforeach; ?>
        </dl>
        <h3 class="h5 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_DONATIONS_BY_PERIOD'); ?> <?php echo $export('donations-by-period'); ?></h3>
        <?php echo $moneyTable($r['donationPeriods'], ['period' => 'COM_JSM_REPORTS_PERIOD', 'currency' => 'COM_JSM_FIELD_CURRENCY']); ?>
    </div></section>

    <div class="row">
        <section class="col-lg-6"><div class="card mb-3"><div class="card-body">
            <h2 class="h4 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_BY_PLAN'); ?> <?php echo $export('plans'); ?></h2>
            <?php echo $moneyTable($r['plans'], ['plan' => 'COM_JSM_HEADING_PLAN', 'currency' => 'COM_JSM_FIELD_CURRENCY']); ?>
        </div></div></section>
        <section class="col-lg-6"><div class="card mb-3"><div class="card-body">
            <h2 class="h4 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_BY_METHOD'); ?> <?php echo $export('methods'); ?></h2>
            <?php echo $moneyTable($r['methods'], ['method' => 'COM_JSM_REPORTS_METHOD', 'currency' => 'COM_JSM_FIELD_CURRENCY']); ?>
        </div></div></section>
    </div>

    <div class="row">
        <section class="col-lg-6"><div class="card mb-3"><div class="card-body">
            <h2 class="h4 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_PAYMENTS_TITLE'); ?> <?php echo $export('payments'); ?></h2>
            <?php if ($r['statuses'] === []) : ?>
                <p class="text-muted"><?php echo Text::_('COM_JSM_REPORTS_NO_DATA'); ?></p>
            <?php else : ?>
                <table class="table table-sm">
                    <thead><tr><th scope="col"><?php echo Text::_('JSTATUS'); ?></th><th scope="col" class="text-end"><?php echo Text::_('COM_JSM_REPORTS_PAYMENTS'); ?></th><th scope="col" class="text-end"><?php echo Text::_('COM_JSM_HEADING_AMOUNT'); ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($r['statuses'] as $row) : ?>
                        <tr>
                            <td><?php echo JsmHtml::statusBadge($row['status'], Text::_('COM_JSM_PAYMENT_STATUS_' . strtoupper($row['status']))); ?></td>
                            <td class="text-end"><?php echo (int) $row['payments']; ?></td>
                            <td class="text-end"><?php echo $money($row['amount'], $row['currency']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <p class="small text-muted mb-0"><?php echo Text::_('COM_JSM_REPORTS_PAYMENTS_NOTE'); ?></p>
            <?php echo $export('orders'); ?>
        </div></div></section>
        <section class="col-lg-6"><div class="card mb-3"><div class="card-body">
            <h2 class="h4"><?php echo Text::_('COM_JSM_REPORTS_MEMBERS'); ?></h2>
            <dl class="row mb-0">
                <?php foreach (['total', 'entitled', 'suspended', 'new', 'paying'] as $key) : ?>
                    <dt class="col-8"><?php echo Text::_('COM_JSM_REPORTS_MEMBERS_' . strtoupper($key)); ?></dt>
                    <dd class="col-4 text-end"><?php echo (int) $r['members'][$key]; ?></dd>
                <?php endforeach; ?>
            </dl>
        </div></div></section>
    </div>

    <section class="card mb-3"><div class="card-body">
        <h2 class="h4 d-flex justify-content-between"><?php echo Text::_('COM_JSM_REPORTS_SUBSCRIPTIONS'); ?> <?php echo $export('subscriptions'); ?></h2>
        <ul class="list-inline">
            <?php foreach ($r['movement'] as $key => $count) : ?>
                <li class="list-inline-item me-3"><?php echo Text::_('COM_JSM_REPORTS_MOVE_' . strtoupper($key)); ?>: <strong><?php echo (int) $count; ?></strong></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($r['byPlan'] !== []) : ?>
            <table class="table table-sm">
                <caption><?php echo Text::_('COM_JSM_REPORTS_CURRENT_BY_PLAN'); ?></caption>
                <thead><tr>
                    <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PLAN'); ?></th>
                    <?php foreach (['active', 'grace', 'auto_renew', 'automatic', 'pending'] as $key) : ?>
                        <th scope="col" class="text-end"><?php echo Text::_('COM_JSM_REPORTS_SUBS_' . strtoupper($key)); ?></th>
                    <?php endforeach; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($r['byPlan'] as $row) : ?>
                    <tr>
                        <td><?php echo $this->escape($row['plan']); ?></td>
                        <?php foreach (['active', 'grace', 'auto_renew', 'automatic', 'pending'] as $key) : ?>
                            <td class="text-end"><?php echo (int) $row[$key]; ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div></section>
</div>
