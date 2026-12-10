<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Administrator\View\Webhookevents\HtmlView $this */
$listOrder = $this->escape((string) $this->state->get('list.ordering'));
$listDirn  = $this->escape((string) $this->state->get('list.direction'));
$date      = static fn (?string $v): string => $v ? HTMLHelper::_('date', $v, Text::_('DATE_FORMAT_LC5')) : '—';
?>
<form action="<?php echo Route::_('index.php?option=com_jsm&view=webhookevents'); ?>" method="post" name="adminForm" id="adminForm">
    <div id="j-main-container" class="j-main-container">
        <p class="text-muted"><?php echo Text::_('COM_JSM_WEBHOOKS_INTRO'); ?></p>
        <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>
        <?php if ($this->items === []) : ?>
            <div class="alert alert-info"><span class="icon-info-circle" aria-hidden="true"></span> <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?></div>
        <?php else : ?>
            <table class="table" id="webhookList">
                <caption class="visually-hidden"><?php echo Text::_('COM_JSM_WEBHOOKS_TITLE'); ?></caption>
                <thead>
                    <tr>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_EVENT'); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_METHOD', 'w.provider', $listDirn, $listOrder); ?></th>
                        <th scope="col" class="text-center"><?php echo Text::_('COM_JSM_HEADING_SIGNATURE'); ?></th>
                        <th scope="col" class="text-center"><?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'w.status', $listDirn, $listOrder); ?></th>
                        <th scope="col"><?php echo Text::_('COM_JSM_HEADING_PAYMENT'); ?></th>
                        <th scope="col"><?php echo HTMLHelper::_('searchtools.sort', 'COM_JSM_HEADING_DATE', 'w.received_at', $listDirn, $listOrder); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($this->items as $item) : ?>
                    <tr>
                        <th scope="row">
                            <code class="small"><?php echo $this->escape((string) $item->event_id); ?></code>
                            <div class="small"><?php echo $this->escape((string) $item->event_type); ?></div>
                            <?php if ($item->error) : ?><div class="small text-danger"><?php echo $this->escape((string) $item->error); ?></div><?php endif; ?>
                        </th>
                        <td><?php echo $this->escape((string) $item->provider); ?></td>
                        <td class="text-center"><?php echo (int) $item->signature_valid ? '<span class="icon-check text-success" aria-hidden="true"></span><span class="visually-hidden">' . Text::_('JYES') . '</span>' : '<span class="icon-times text-danger" aria-hidden="true"></span><span class="visually-hidden">' . Text::_('JNO') . '</span>'; ?></td>
                        <td class="text-center">
                            <?php echo JsmHtml::statusBadge((string) $item->status, Text::_('COM_JSM_WEBHOOK_STATUS_' . strtoupper((string) $item->status))); ?>
                            <?php if ((int) $item->attempts > 1) : ?><div class="small text-muted"><?php echo Text::sprintf('COM_JSM_WEBHOOK_ATTEMPTS', (int) $item->attempts); ?></div><?php endif; ?>
                        </td>
                        <td><?php if ($item->payment_id) : ?><a href="<?php echo Route::_('index.php?option=com_jsm&view=payment&id=' . (int) $item->payment_id); ?>"><?php echo $this->escape((string) $item->payment_number); ?></a><?php else : ?>—<?php endif; ?></td>
                        <td><?php echo $date($item->received_at); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php echo $this->pagination->getListFooter(); ?>
        <?php endif; ?>
        <?php echo $this->filterForm->renderControlFields(); ?>
    </div>
</form>
