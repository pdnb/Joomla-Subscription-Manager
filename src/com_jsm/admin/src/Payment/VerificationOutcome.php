<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Payment;

enum VerificationOutcome: string
{
    /** The provider confirms the money was received. */
    case Paid    = 'paid';
    /** Not paid yet (open checkout, processing). */
    case Pending = 'pending';
    case Failed  = 'failed';
    case Expired = 'expired';
    /** The provider cannot confirm payments; a payment officer must. */
    case Manual  = 'manual';
}
