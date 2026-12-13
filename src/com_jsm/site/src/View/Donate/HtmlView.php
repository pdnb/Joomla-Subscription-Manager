<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Donate;

use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\DonationLimits;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Pdf\PdfDocument;
use Jsm\Component\Jsm\Site\Controller\DonationController;
use Jsm\Component\Jsm\Site\View\MemberPage;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** The donation form. Nothing here is trusted on submission: DonationService validates every value again. */
class HtmlView extends MemberPage
{
    /** @var list<object> payment methods a donor may choose; none means donations cannot be made */
    protected array $methods = [];

    protected DonationLimits $limits;

    protected string $intro = '';

    /** @var array<string, string> form values: amount, name, country, tax_id, address, method */
    protected array $data;

    public function display($tpl = null): void
    {
        $this->prepare('donate', 'COM_JSM_DONATE_TITLE');
        $services      = Services::get();
        $donations     = $services->donations();
        $this->methods = $donations->methods();
        $this->limits  = $donations->limits();
        $this->intro   = $services->settings()->donationIntro;
        $saved         = $this->app->getUserState(DonationController::STATE);
        $this->app->setUserState(DonationController::STATE, null);

        $name       = (string) ($this->app->getIdentity()->name ?? '');
        $country    = $services->receipts()->fieldValue($this->buyer->userId, $services->settings()->fieldCountry);
        $this->data = array_merge([
            'amount'  => '',
            // A name the receipt cannot print (emoji, right-to-left script ...) is left for the donor to type.
            'name'    => PdfDocument::isPrintable($name) ? $name : '',
            'country' => Countries::codeFor($country) ?? '',
            'tax_id'  => '',
            'address' => '',
            'method'  => (string) ($this->methods[0]->plugin ?? ''),
        ], \is_array($saved) ? $saved : []);

        $this->getDocument()->getWebAssetManager()->useScript('com_jsm.donate');

        parent::display($tpl);
    }
}
