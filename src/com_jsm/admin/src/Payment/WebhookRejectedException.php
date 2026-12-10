<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

/** A notification that is not proven authentic (bad signature, stale timestamp, wrong mode, malformed). */
final class WebhookRejectedException extends \RuntimeException
{
}
