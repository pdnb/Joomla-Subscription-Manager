<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View;

use Joomla\CMS\Application\SiteApplication;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Shared page-title handling for site views (same rule core views use). */
final class PageTitles
{
    /**
     * Menu-provided titles apply only when the active menu item points at this exact view;
     * otherwise Joomla's merged params carry another item's (e.g. Home's) title.
     *
     * @param array<string,int|string> $match extra query keys the menu item must have (e.g. id)
     */
    public static function apply(SiteApplication $app, Registry $params, string $view, string $fallback, array $match = []): string
    {
        $active = $app->getMenu()->getActive();
        $owns   = $active !== null
            && ($active->query['option'] ?? '') === 'com_jsm'
            && ($active->query['view'] ?? '') === $view;

        foreach ($match as $key => $value) {
            $owns = $owns && (string) ($active->query[$key] ?? '') === (string) $value;
        }

        if (!$owns) {
            $params->set('page_title', $fallback);
            $params->set('page_heading', $fallback);
        }

        return (string) ($params->get('page_title', '') ?: $fallback);
    }
}
