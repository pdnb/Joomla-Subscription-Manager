<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Helper;

use Jsm\Component\Jsm\Administrator\Service\Buyer;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Language\Multilanguage;
use Joomla\Utilities\IpHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** The buyer is always the session's Joomla identity; never an id from the request. */
final class CurrentBuyer
{
    public static function from(CMSApplicationInterface $app): ?Buyer
    {
        $user = $app->getIdentity();

        if ($user === null || $user->guest || (int) $user->id <= 0) {
            return null;
        }

        $ip = (string) IpHelper::getIp();

        return new Buyer(
            (int) $user->id,
            array_values(array_map('intval', $user->getAuthorisedViewLevels())),
            Multilanguage::isEnabled() ? $app->getLanguage()->getTag() : null,
            $ip !== '' ? substr($ip, 0, 45) : null
        );
    }
}
