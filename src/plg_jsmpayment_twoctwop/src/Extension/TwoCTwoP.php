<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\JsmPayment\TwoCTwoP\Extension;

use Jsm\Component\Jsm\Administrator\Payment\CollectGatewaysEvent;
use Jsm\Component\Jsm\Administrator\Payment\JoomlaHttpClient;
use Jsm\Plugin\JsmPayment\TwoCTwoP\Gateway\TwoCTwoPGateway;
use Joomla\CMS\Application\CMSWebApplicationInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Offers 2C2P hosted payments to JSM. Its merchant ID and secret key live in this plugin's parameters only. */
final class TwoCTwoP extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [CollectGatewaysEvent::NAME => 'onJsmPaymentGateways'];
    }

    public function onJsmPaymentGateways(CollectGatewaysEvent $event): void
    {
        $event->addGateway(new TwoCTwoPGateway($this->params->toArray(), new JoomlaHttpClient(), $this->notifyUrl()));
    }

    /**
     * The backend notification URL sent with each payment. Only known in a web request (payments start on the
     * site); a CLI run (scheduled checks) only verifies payments and needs none.
     */
    private function notifyUrl(): ?string
    {
        if (!$this->getApplication() instanceof CMSWebApplicationInterface) {
            return null;
        }

        return rtrim(Uri::root(), '/') . '/index.php?option=com_jsm&task=webhook.receive&provider=' . TwoCTwoPGateway::NAME;
    }
}
