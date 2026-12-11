<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/** The five kinds of protected resource. Stored as strings (no DB ENUM). */
enum ResourceType: string
{
    case Article  = 'article';
    case Category = 'category';
    case Download = 'download';
    case Menu     = 'menu';
    case Module   = 'module';

    /** @return list<RestrictionMode> modes an administrator may choose for this type */
    public function allowedModes(): array
    {
        return match ($this) {
            self::Article, self::Category => [RestrictionMode::Full, RestrictionMode::Preview],
            self::Menu                    => [RestrictionMode::Hide, RestrictionMode::Full],
            self::Module                  => [RestrictionMode::Hide],
            self::Download                => [RestrictionMode::Full],
        };
    }

    /** Downloads carry their plans on the download itself; the other types use access rules. */
    public function usesRules(): bool
    {
        return $this !== self::Download;
    }

    /** @return list<string> */
    public static function ruleValues(): array
    {
        return array_values(array_map(static fn (self $t): string => $t->value, array_filter(self::cases(), static fn (self $t): bool => $t->usesRules())));
    }
}
