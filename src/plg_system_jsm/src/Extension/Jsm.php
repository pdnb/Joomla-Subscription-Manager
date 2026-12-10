<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\System\Jsm\Extension;

use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Joomla\CMS\Event\User\AfterDeleteEvent;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Joomla user integration. JSM never duplicates authentication: #__users is the identity table and
 * JSM members are linked by user_id. This plugin keeps member records consistent with user lifecycle.
 */
final class Jsm extends CMSPlugin implements SubscriberInterface
{
    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [
            'onUserAfterDelete' => 'onUserAfterDelete',
        ];
    }

    /**
     * A deleted Joomla user keeps their member row (orders/payments/invoices reference it) but it is
     * flagged user_deleted, which ends portal access and is irreversible.
     */
    public function onUserAfterDelete(AfterDeleteEvent $event): void
    {
        if (!$event->getDeletingResult()) {
            return;
        }

        $userId = (int) ($event->getUser()['id'] ?? 0);

        if ($userId <= 0) {
            return;
        }

        try {
            $component = $this->getApplication()->bootComponent('com_jsm');

            if ($component instanceof JsmComponent) {
                $component->getServices()->members()->markUserDeleted($userId);
            }
        } catch (\Throwable $e) {
            // Never block Joomla's own user deletion; record the failure for the administrator.
            Log::add('JSM: could not flag member for deleted user ' . $userId . ': ' . $e->getMessage(), Log::ERROR, 'jsm');
        }
    }
}
