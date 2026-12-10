<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Helper;

use Joomla\CMS\Document\Document;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Toolbar\Toolbar;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** The admin toolbar of an HTML document (admin list/edit views only render as HTML). */
final class ToolbarFor
{
    public static function document(Document $document): Toolbar
    {
        $toolbar = $document instanceof HtmlDocument ? $document->getToolbar() : null;

        if ($toolbar === null) {
            throw new \RuntimeException('JSM admin views require an HTML document with a toolbar.');
        }

        return $toolbar;
    }
}
