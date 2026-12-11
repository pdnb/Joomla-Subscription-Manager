<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** The rule governing one resource. An empty plan list means nobody holds access (except bypass users). */
final class Restriction
{
    /**
     * @param list<int> $planIds plans whose active subscribers may access the resource
     */
    public function __construct(
        public readonly ResourceType $type,
        public readonly int $resourceId,
        public readonly RestrictionMode $mode,
        public readonly array $planIds,
        public readonly int $previewLength = 0,
        public readonly string $message = '',
        public readonly string $redirectUrl = '',
        public readonly ?int $ruleId = null
    ) {
    }
}
