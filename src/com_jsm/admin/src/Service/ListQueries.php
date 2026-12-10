<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/**
 * Builds the searchable admin list queries. Kept out of the ListModels so they can be
 * exercised against a real database in integration tests.
 */
final class ListQueries
{
    public const PLAN_ORDERING   = ['p.id', 'p.title', 'p.plan_type', 'p.price', 'p.state', 'p.ordering', 'subscriber_count'];
    public const MEMBER_ORDERING = ['m.id', 'u.name', 'u.username', 'u.email', 'm.status', 'm.created', 'active_count'];

    /**
     * @param array{search?: string, state?: string|int|null, plan_type?: string, category_id?: int|string, ordering?: string, direction?: string} $f
     */
    public static function plans(DatabaseInterface $db, array $f): QueryInterface
    {
        $entitled = SubscriptionStatus::entitledValues();
        $countSub = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jsm_subscriptions', 's'))
            ->where($db->quoteName('s.plan_id') . ' = ' . $db->quoteName('p.id'))
            ->where($db->quoteName('s.status') . ' IN (' . implode(',', array_map([$db, 'quote'], $entitled)) . ')');

        $q = $db->createQuery()
            ->select($db->quoteName([
                'p.id', 'p.title', 'p.alias', 'p.plan_type', 'p.price', 'p.currency', 'p.interval_unit', 'p.interval_count',
                'p.duration_days', 'p.is_lifetime', 'p.state', 'p.ordering', 'p.access', 'p.language', 'p.catid',
                'p.checked_out', 'p.checked_out_time',
            ]))
            ->select('(' . $countSub . ') AS ' . $db->quoteName('subscriber_count'))
            ->select($db->quoteName(['c.title', 'uc.name', 'ag.title'], ['category_title', 'editor', 'access_level']))
            ->from($db->quoteName('#__jsm_plans', 'p'))
            ->join('LEFT', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('p.catid'))
            ->join('LEFT', $db->quoteName('#__users', 'uc'), $db->quoteName('uc.id') . ' = ' . $db->quoteName('p.checked_out'))
            ->join('LEFT', $db->quoteName('#__viewlevels', 'ag'), $db->quoteName('ag.id') . ' = ' . $db->quoteName('p.access'));

        $state = $f['state'] ?? '';

        if (is_numeric($state)) {
            $state = (int) $state;
            $q->where($db->quoteName('p.state') . ' = :state')->bind(':state', $state, ParameterType::INTEGER);
        } elseif ($state !== '*') {
            $q->whereIn($db->quoteName('p.state'), [0, 1]);
        }

        if (!empty($f['plan_type'])) {
            $type = (string) $f['plan_type'];
            $q->where($db->quoteName('p.plan_type') . ' = :type')->bind(':type', $type);
        }

        if (!empty($f['category_id'])) {
            $cat = (int) $f['category_id'];
            $q->where($db->quoteName('p.catid') . ' = :cat')->bind(':cat', $cat, ParameterType::INTEGER);
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('p.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . $db->quoteName('p.title') . ' LIKE :s1 OR ' . $db->quoteName('p.alias') . ' LIKE :s2)')
                    ->bind(':s1', $like)
                    ->bind(':s2', $like);
            }
        }

        return $q->order(self::orderClause($db, $f, self::PLAN_ORDERING, 'p.ordering'));
    }

    /**
     * @param array{search?: string, status?: string, subscription?: string, ordering?: string, direction?: string} $f
     */
    public static function members(DatabaseInterface $db, array $f): QueryInterface
    {
        $entitled = SubscriptionStatus::entitledValues();
        $countSub = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__jsm_subscriptions', 's'))
            ->where($db->quoteName('s.member_id') . ' = ' . $db->quoteName('m.id'))
            ->where($db->quoteName('s.status') . ' IN (' . implode(',', array_map([$db, 'quote'], $entitled)) . ')');

        $q = $db->createQuery()
            ->select($db->quoteName(['m.id', 'm.user_id', 'm.status', 'm.phone', 'm.company', 'm.created', 'm.suspended_at']))
            ->select($db->quoteName(['u.name', 'u.username', 'u.email', 'u.block'], ['name', 'username', 'email', 'blocked']))
            ->select('(' . $countSub . ') AS ' . $db->quoteName('active_count'))
            ->from($db->quoteName('#__jsm_members', 'm'))
            ->join('LEFT', $db->quoteName('#__users', 'u'), $db->quoteName('u.id') . ' = ' . $db->quoteName('m.user_id'));

        if (!empty($f['status'])) {
            $status = (string) $f['status'];
            $q->where($db->quoteName('m.status') . ' = :status')->bind(':status', $status);
        }

        if (($f['subscription'] ?? '') === 'active') {
            $q->having($db->quoteName('active_count') . ' > 0');
        } elseif (($f['subscription'] ?? '') === 'none') {
            $q->having($db->quoteName('active_count') . ' = 0');
        }

        $search = trim((string) ($f['search'] ?? ''));

        if ($search !== '') {
            if (stripos($search, 'id:') === 0) {
                $id = (int) substr($search, 3);
                $q->where($db->quoteName('m.id') . ' = :sid')->bind(':sid', $id, ParameterType::INTEGER);
            } else {
                $like = '%' . str_replace(' ', '%', $search) . '%';
                $q->where('(' . implode(' OR ', [
                    $db->quoteName('u.name') . ' LIKE :s1',
                    $db->quoteName('u.username') . ' LIKE :s2',
                    $db->quoteName('u.email') . ' LIKE :s3',
                    $db->quoteName('m.phone') . ' LIKE :s4',
                    $db->quoteName('m.company') . ' LIKE :s5',
                ]) . ')');

                foreach (['s1', 's2', 's3', 's4', 's5'] as $p) {
                    $q->bind(':' . $p, $like);
                }
            }
        }

        return $q->order(self::orderClause($db, $f, self::MEMBER_ORDERING, 'm.id'));
    }

    /**
     * Whitelisted ORDER BY: column and direction come only from fixed lists.
     *
     * @param array<string, mixed> $f
     * @param list<string>         $allowed
     */
    private static function orderClause(DatabaseInterface $db, array $f, array $allowed, string $default): string
    {
        $col = \in_array($f['ordering'] ?? '', $allowed, true) ? (string) $f['ordering'] : $default;
        $dir = strtoupper((string) ($f['direction'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

        return $db->quoteName($col) . ' ' . $dir;
    }
}
