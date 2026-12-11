<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Domain;

/**
 * What a visitor without access gets.
 * full:    nothing of the protected content, only the restriction notice (or a redirect).
 * preview: the article introduction (or the first N characters as plain text) plus the notice.
 * hide:    the menu item or module is removed from the page; the destination is still refused.
 */
enum RestrictionMode: string
{
    case Full    = 'full';
    case Preview = 'preview';
    case Hide    = 'hide';
}
