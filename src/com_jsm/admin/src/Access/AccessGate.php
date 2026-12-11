<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Access;

use Jsm\Component\Jsm\Administrator\Domain\Restriction;
use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Jsm\Component\Jsm\Administrator\Service\ServiceFactory;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Glue shared by the JSM content and system plugins: component services, the bypass permission, the restriction
 * notice and a request-wide flag saying protected content was involved (which turns shared caching off).
 */
final class AccessGate
{
    private static bool $protected = false;

    private static bool $languageLoaded = false;

    public static function markProtected(): void
    {
        self::$protected = true;
    }

    public static function isProtected(): bool
    {
        return self::$protected;
    }

    public static function services(CMSApplicationInterface $app): ?ServiceFactory
    {
        $component = $app->bootComponent('com_jsm');

        return $component instanceof JsmComponent ? $component->getServices() : null;
    }

    /** Users granted "Bypass Content Restrictions" (Super Users always) see protected content in full. */
    public static function canBypass(?User $user): bool
    {
        return $user !== null && (int) $user->id > 0 && $user->authorise('jsm.access.bypass', 'com_jsm');
    }

    public static function loadLanguage(CMSApplicationInterface $app): void
    {
        if (self::$languageLoaded) {
            return;
        }

        if (\defined('JPATH_ROOT')) {
            $language = $app->getLanguage();
            $language->load('com_jsm', JPATH_ROOT . '/components/com_jsm') || $language->load('com_jsm', JPATH_ROOT);
        }

        self::$languageLoaded = true;
    }

    /** The notice shown in place of protected content. The administrator's message is plain text. */
    public static function notice(CMSApplicationInterface $app, Restriction $restriction, bool $guest): string
    {
        self::loadLanguage($app);

        $message = $restriction->message !== ''
            ? nl2br(htmlspecialchars($restriction->message, ENT_QUOTES, 'UTF-8'))
            : Text::_($guest ? 'COM_JSM_ACCESS_NOTICE_GUEST' : 'COM_JSM_ACCESS_NOTICE_MEMBER');

        $links = '<a class="btn btn-primary btn-sm" href="' . htmlspecialchars(Route::link('site', 'index.php?option=com_jsm&view=plans'), ENT_QUOTES, 'UTF-8') . '">'
            . Text::_('COM_JSM_ACCESS_VIEW_PLANS') . '</a>';

        if ($guest && $app->isClient('site')) {
            $return = base64_encode(Uri::getInstance()->toString());
            $links .= ' <a class="btn btn-secondary btn-sm" href="'
                . htmlspecialchars(Route::link('site', 'index.php?option=com_users&view=login&return=' . urlencode($return)), ENT_QUOTES, 'UTF-8') . '">'
                . Text::_('COM_JSM_ACCESS_LOGIN') . '</a>';
        }

        return '<div class="jsm-restricted alert alert-info" role="note"><p>' . $message . '</p><p class="mb-0">' . $links . '</p></div>';
    }
}
