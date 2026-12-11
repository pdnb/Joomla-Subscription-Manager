<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Payment;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\PaymentService;
use Jsm\Component\Jsm\Site\View\MemberPage;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** One of the member's own payments: instructions or QR, slip upload, status. Others' ids are a 404. */
class HtmlView extends MemberPage
{
    protected object $payment;

    protected object $order;

    protected ?object $method = null;

    /** @var array<string, string> */
    protected array $instructions = [];

    protected ?string $type = null;

    protected bool $manual = true;

    /** The payer can still act (transfer window or QR shown; slip window not over). */
    protected bool $open = false;

    /** The QR / transfer window itself is still running. */
    protected bool $windowOpen = false;

    protected bool $canUpload = false;

    protected int $maxKb = 5120;

    protected ?object $receipt = null;

    public function display($tpl = null): void
    {
        $this->prepare('payment', 'COM_JSM_PAYMENT_TITLE');
        $services = Services::get();
        $payments = $services->payments();

        try {
            $this->payment = $payments->getForUser($this->app->getInput()->getInt('id'), $this->buyer->userId);
            $this->order   = $services->orders()->get((int) $this->payment->order_id);
            $this->method  = $payments->method((int) $this->payment->payment_method_id);
        } catch (NotFoundException) {
            throw new \RuntimeException(Text::_('COM_JSM_ERROR_PAYMENT_NOT_FOUND'), 404);
        }

        $this->instructions = PaymentService::instructions($this->payment);
        $this->type         = PaymentService::instructionType($this->payment);
        $this->manual       = $payments->isManual($this->payment);
        $this->open         = $this->payment->status === 'pending' && !$payments->isPastExpiry($this->payment);
        $this->windowOpen   = $this->open && (empty($this->payment->expires_at)
            || new \DateTimeImmutable((string) $this->payment->expires_at, new \DateTimeZone('UTC')) > $services->clock()->now());
        $this->canUpload    = $this->open && ($payments->registry()->get((string) $this->payment->provider)?->capabilities()->slipUpload ?? false);
        $this->maxKb        = $services->settings()->slipMaxKb;
        $this->receipt      = $services->receipts()->byPayments([(int) $this->payment->id])[(int) $this->payment->id] ?? null;

        if ($this->type === 'qr' && $this->windowOpen) {
            $this->getDocument()->getWebAssetManager()->useScript('com_jsm.qr');
        }

        parent::display($tpl);
    }
}
