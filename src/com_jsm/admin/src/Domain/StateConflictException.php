<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** An operation is not allowed in the record's current state (message is a language key). */
final class StateConflictException extends \DomainException
{
}
