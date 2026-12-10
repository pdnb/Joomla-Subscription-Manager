<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Model;

use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class MemberModel extends BaseModel
{
    /**
     * The user id comes from the session identity only, never from the request.
     *
     * @return array{member: ?object, subscriptions: list<object>, entitled: bool}
     */
    public function getOverview(): array
    {
        $app    = Factory::getApplication();
        $userId = (int) $app->getIdentity()?->id;

        if ($userId <= 0) {
            throw new \RuntimeException('Not authenticated', 403);
        }

        $component = $app->bootComponent('com_jsm');

        if (!$component instanceof JsmComponent) {
            throw new \RuntimeException('com_jsm component not available');
        }

        return $component->getServices()->memberPortal()->getOverview($userId);
    }
}
