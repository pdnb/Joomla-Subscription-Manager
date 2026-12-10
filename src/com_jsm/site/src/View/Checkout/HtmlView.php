<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Checkout;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Site\View\MemberPage;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Order summary for one plan: price, trial, coupon preview. Placing the order is CheckoutController::place. */
class HtmlView extends MemberPage
{
    /** @var array{plan: object, terms: \Jsm\Component\Jsm\Administrator\Domain\PlanTerms, subtotal: \Jsm\Component\Jsm\Administrator\Domain\Money, discount: \Jsm\Component\Jsm\Administrator\Domain\Money, total: \Jsm\Component\Jsm\Administrator\Domain\Money, trial_days: int}|null */
    protected ?array $quote = null;

    protected string $coupon = '';

    protected ?string $couponError = null;

    public function display($tpl = null): void
    {
        $this->prepare('checkout', 'COM_JSM_CHECKOUT_TITLE');

        $input        = $this->app->getInput();
        $planId       = $input->getInt('plan_id', $input->getInt('id'));
        $this->coupon = mb_substr(trim($input->getString('coupon', '')), 0, 64);
        $checkout     = Services::get()->checkout();

        try {
            try {
                $this->quote = $checkout->quote($this->buyer, $planId, $this->coupon);
            } catch (ValidationException $e) {
                // A bad coupon must not hide the plan: show the undiscounted price and the reason.
                $this->couponError = implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors));
                $this->quote       = $checkout->quote($this->buyer, $planId);
            }
        } catch (NotFoundException) {
            throw new \RuntimeException(Text::_('COM_JSM_ERROR_PLAN_NOT_FOUND'), 404);
        }

        parent::display($tpl);
    }
}
