<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

/** @var \Jsm\Component\Jsm\Site\View\Donate\HtmlView $this */
$d     = $this->data;
$min   = $this->limits->min;
$max   = $this->limits->max;
$money = static fn (Money $m): string => JsmHtml::money($m->toDecimal(), $m->currency);
?>
<div class="com-jsm jsm-donate">
    <?php if ($this->params?->get('show_page_heading', 1)) : ?>
        <h1><?php echo $this->escape($this->heading('COM_JSM_DONATE_TITLE')); ?></h1>
    <?php endif; ?>

    <?php if (trim($this->intro) !== '') : ?>
        <p><?php echo nl2br($this->escape($this->intro)); ?></p>
    <?php endif; ?>

    <?php if ($this->methods === []) : ?>
        <div class="alert alert-secondary" role="status"><?php echo Text::_('COM_JSM_ERROR_DONATIONS_UNAVAILABLE'); ?></div>
    <?php else : ?>
        <form action="<?php echo Route::_('index.php?option=com_jsm'); ?>" method="post" class="card mb-3" data-jsm-donate>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="jsm-amount"><?php echo Text::sprintf('COM_JSM_DONATE_AMOUNT', $this->escape($min->currency)); ?></label>
                    <?php if ($this->limits->presets !== []) : ?>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <?php foreach ($this->limits->presets as $preset) : ?>
                                <button type="button" class="btn btn-outline-primary" data-jsm-amount="<?php echo $this->escape($preset->toDecimal()); ?>"><?php echo $money($preset); ?></button>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <input type="number" class="form-control" name="amount" id="jsm-amount" inputmode="decimal" step="0.01"
                        min="<?php echo $this->escape($min->toDecimal()); ?>" max="<?php echo $this->escape($max->toDecimal()); ?>"
                        value="<?php echo $this->escape($d['amount']); ?>" aria-describedby="jsm-amount-help" required>
                    <div class="form-text" id="jsm-amount-help"><?php echo Text::sprintf('COM_JSM_DONATE_AMOUNT_HELP', $money($min), $money($max)); ?></div>
                </div>

                <p class="small text-muted"><?php echo Text::_('COM_JSM_DONATE_RECEIPT_NOTE'); ?></p>

                <div class="mb-3">
                    <label class="form-label" for="jsm-name"><?php echo Text::_('COM_JSM_DONATE_NAME'); ?></label>
                    <input type="text" class="form-control" name="name" id="jsm-name" maxlength="255" autocomplete="name" value="<?php echo $this->escape($d['name']); ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="jsm-country"><?php echo Text::_('COM_JSM_DONATE_COUNTRY'); ?></label>
                    <select class="form-select" name="country" id="jsm-country" required>
                        <option value=""><?php echo Text::_('COM_JSM_DONATE_COUNTRY_SELECT'); ?></option>
                        <?php foreach (Countries::NAMES as $code => $country) : ?>
                            <option value="<?php echo $code; ?>" <?php echo $d['country'] === $code ? 'selected' : ''; ?>><?php echo $this->escape($country); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3" data-jsm-tax>
                    <label class="form-label" for="jsm-tax-id"><?php echo Text::_('COM_JSM_DONATE_TAX_ID'); ?></label>
                    <input type="text" class="form-control" name="tax_id" id="jsm-tax-id" inputmode="numeric" maxlength="20" value="<?php echo $this->escape($d['tax_id']); ?>" aria-describedby="jsm-tax-id-help">
                    <div class="form-text" id="jsm-tax-id-help"><?php echo Text::_('COM_JSM_DONATE_TAX_ID_HELP'); ?></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="jsm-address"><?php echo Text::_('COM_JSM_DONATE_ADDRESS'); ?></label>
                    <textarea class="form-control" name="address" id="jsm-address" rows="3" maxlength="500" autocomplete="street-address" required><?php echo $this->escape($d['address']); ?></textarea>
                </div>

                <?php if (count($this->methods) === 1) : ?>
                    <input type="hidden" name="method" value="<?php echo $this->escape((string) $this->methods[0]->plugin); ?>">
                <?php else : ?>
                    <fieldset class="mb-3">
                        <legend class="h6"><?php echo Text::_('COM_JSM_PAYMENT_CHOOSE_METHOD'); ?></legend>
                        <?php foreach ($this->methods as $method) : ?>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="radio" name="method" id="method-<?php echo (int) $method->id; ?>" value="<?php echo $this->escape((string) $method->plugin); ?>" <?php echo $d['method'] === $method->plugin ? 'checked' : ''; ?> required>
                                <label class="form-check-label" for="method-<?php echo (int) $method->id; ?>">
                                    <strong><?php echo $this->escape((string) $method->title); ?></strong>
                                    <?php if (trim((string) $method->description) !== '') : ?><span class="d-block small text-muted"><?php echo $this->escape((string) $method->description); ?></span><?php endif; ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JSM_DONATE_SUBMIT'); ?></button>
                <input type="hidden" name="task" value="donation.submit">
                <?php echo HTMLHelper::_('form.token'); ?>
            </div>
        </form>
    <?php endif; ?>
</div>
