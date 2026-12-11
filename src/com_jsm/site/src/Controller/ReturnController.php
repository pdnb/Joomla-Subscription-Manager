<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Where a provider that returns the payer with a cross-site form POST (2C2P) sends the browser. Such a POST carries
 * no SameSite=Lax session cookie, so the member would look logged out. This public task reads only the payment
 * number from the query string, ignores the body (the provider's result is never trusted), changes nothing, and
 * answers with a 303 to the result page. That top-level GET carries the cookie, and the result page checks the
 * payment with the provider.
 */
class ReturnController extends BaseController
{
    /** Payment numbers are "<prefix>-P<ymd>-<hex>"; anything else is not one of ours. */
    public const NUMBER_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/';

    public function receive(): void
    {
        $number = (string) $this->input->get->getString('number', '');

        $this->setRedirect(Route::_(self::target($number), false));
    }

    /** The internal URL the payer is sent to for a returned payment number. */
    public static function target(string $number): string
    {
        return preg_match(self::NUMBER_PATTERN, $number)
            ? 'index.php?option=com_jsm&view=paymentresult&number=' . rawurlencode($number)
            : 'index.php?option=com_jsm&view=payments';
    }
}
