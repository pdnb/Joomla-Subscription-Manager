<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** Result of an access check. */
final class AccessDecision
{
    public const UNRESTRICTED = 'unrestricted';
    public const ENTITLED     = 'entitled';
    public const BYPASS       = 'bypass';
    public const GUEST        = 'guest';
    public const NO_PLAN      = 'no_plan';
    public const NOT_FOUND    = 'not_found';

    private function __construct(
        public readonly bool $granted,
        public readonly string $reason,
        public readonly ?Restriction $restriction
    ) {
    }

    public static function grant(string $reason, ?Restriction $restriction = null): self
    {
        return new self(true, $reason, $restriction);
    }

    public static function deny(string $reason, ?Restriction $restriction): self
    {
        return new self(false, $reason, $restriction);
    }

    /** True when the resource is protected, whether or not this user may see it. */
    public function isProtected(): bool
    {
        return $this->restriction !== null;
    }
}
