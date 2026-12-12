<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Helper;

use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Where a hosted checkout sends the payer back to, for PaymentService::start(). */
final class CheckoutUrls
{
    /**
     * @param bool $bounce a provider that posts the payer back cross-site gets the public bounce task (see ReturnController)
     * @return \Closure(string): array{0: string, 1: string} payment number => [return URL, cancel URL]
     */
    public static function forPayment(bool $bounce): \Closure
    {
        return static fn (string $number): array => [
            self::absolute($bounce
                ? 'index.php?option=com_jsm&task=return.receive&number=' . rawurlencode($number)
                : 'index.php?option=com_jsm&view=paymentresult&number=' . rawurlencode($number)),
            self::absolute('index.php?option=com_jsm&view=paymentresult&cancelled=1&number=' . rawurlencode($number)),
        ];
    }

    private static function absolute(string $url): string
    {
        return Route::_($url, false, Route::TLS_IGNORE, true) ?: rtrim(Uri::root(), '/') . '/' . $url;
    }
}
