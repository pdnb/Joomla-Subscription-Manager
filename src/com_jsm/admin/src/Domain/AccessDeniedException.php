<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** The user may not use the resource. The message is a language key safe to show. */
final class AccessDeniedException extends \RuntimeException
{
    public function __construct(string $languageKey, public readonly string $reason = AccessDecision::NO_PLAN)
    {
        parent::__construct($languageKey);
    }
}
