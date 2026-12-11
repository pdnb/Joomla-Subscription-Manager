<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\AccessDecision;
use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\MemberStatus;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\Restriction;
use Jsm\Component\Jsm\Administrator\Domain\RestrictionMode;
use Jsm\Component\Jsm\Administrator\Domain\SubscriptionStatus;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * The single place that decides who may see protected resources.
 *
 * A resource is protected when a published access rule names it (articles, categories, menu items, modules) or
 * when it is a published JSM download. Access is granted to users holding an entitled subscription (active, or in
 * grace) to one of the plans mapped to the resource, whose member record is active and whose Joomla account is not
 * blocked. Expiry is checked against the dates too, so access ends on time even before billing maintenance runs.
 *
 * Articles follow the most specific rule: the article's own rule, otherwise the nearest category rule up the
 * category tree. One instance serves one request; results are memoised.
 */
final class SubscriptionAccessService
{
    /** @var array<int, list<int>> */
    private array $planCache = [];

    /** @var array<string, array<int, Restriction>>|null */
    private ?array $rules = null;

    /** @var array<int, list<int>> category id => itself and its ancestors, nearest first */
    private array $categoryPaths = [];

    /** @var array<int, Restriction|null> */
    private array $downloads = [];

    /** @var array<int, int> article id => category id */
    private array $articleCategories = [];

    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly int $defaultGraceDays
    ) {
    }

    /** True when the user holds an entitled subscription (to the given plan, or to any plan). */
    public function hasActiveSubscription(int $userId, ?int $planId = null): bool
    {
        $plans = $this->getUserPlans($userId);

        return $planId === null ? $plans !== [] : \in_array($planId, $plans, true);
    }

    public function canAccessPlan(int $userId, int $planId): bool
    {
        return $this->hasActiveSubscription($userId, $planId);
    }

    /** @return list<int> ids of the plans the user is entitled to right now */
    public function getUserPlans(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        if (isset($this->planCache[$userId])) {
            return $this->planCache[$userId];
        }

        $now    = $this->clock->now()->format('Y-m-d H:i:s');
        $grace  = $this->defaultGraceDays;
        $active = SubscriptionStatus::Active->value;
        $inGrace = SubscriptionStatus::Grace->value;
        $member = MemberStatus::Active->value;

        $query = $this->db->createQuery()
            ->select('DISTINCT ' . $this->db->quoteName('s.plan_id'))
            ->from($this->db->quoteName('#__jsm_subscriptions', 's'))
            ->join('INNER', $this->db->quoteName('#__jsm_members', 'm'), $this->db->quoteName('m.id') . ' = ' . $this->db->quoteName('s.member_id'))
            ->join('INNER', $this->db->quoteName('#__users', 'u'), $this->db->quoteName('u.id') . ' = ' . $this->db->quoteName('s.user_id'))
            ->join('INNER', $this->db->quoteName('#__jsm_plans', 'p'), $this->db->quoteName('p.id') . ' = ' . $this->db->quoteName('s.plan_id'))
            ->where($this->db->quoteName('s.user_id') . ' = :uid')
            ->where($this->db->quoteName('m.status') . ' = :member')
            ->where($this->db->quoteName('u.block') . ' = 0')
            ->where('(' . $this->db->quoteName('s.start_date') . ' IS NULL OR ' . $this->db->quoteName('s.start_date') . ' <= :now0)')
            ->where(
                '((' . $this->db->quoteName('s.status') . ' = :active AND (' . $this->db->quoteName('s.end_date') . ' IS NULL OR '
                . $this->db->quoteName('s.end_date') . ' > :now1 OR DATE_ADD(' . $this->db->quoteName('s.end_date') . ', INTERVAL COALESCE('
                . $this->db->quoteName('p.grace_days') . ', :grace) DAY) > :now2))'
                . ' OR (' . $this->db->quoteName('s.status') . ' = :ingrace AND (' . $this->db->quoteName('s.grace_end') . ' IS NULL OR '
                . $this->db->quoteName('s.grace_end') . ' > :now3)))'
            )
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':member', $member)
            ->bind(':active', $active)
            ->bind(':ingrace', $inGrace)
            ->bind(':grace', $grace, ParameterType::INTEGER)
            ->bind([':now0', ':now1', ':now2', ':now3'], $now);

        $plans = array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));
        sort($plans);

        return $this->planCache[$userId] = $plans;
    }

    /**
     * What the user's plans unlock right now.
     *
     * @return array{plans: list<int>, resources: array<string, list<int>>}
     */
    public function getUserEntitlements(int $userId): array
    {
        $plans     = $this->getUserPlans($userId);
        $resources = [];

        foreach (ResourceType::cases() as $type) {
            $resources[$type->value] = [];
        }

        if ($plans === []) {
            return ['plans' => [], 'resources' => $resources];
        }

        $query = $this->db->createQuery()
            ->select('DISTINCT ' . implode(', ', $this->db->quoteName(['resource_type', 'resource_id'])))
            ->from($this->db->quoteName('#__jsm_plan_access'))
            ->whereIn($this->db->quoteName('plan_id'), $plans);

        foreach ($this->db->setQuery($query)->loadObjectList() as $row) {
            $type = ResourceType::tryFrom((string) $row->resource_type);

            if ($type === null) {
                continue;
            }

            $id = (int) $row->resource_id;

            if ($type === ResourceType::Download ? $this->downloadRestriction($id) !== null : isset($this->rules()[$type->value][$id])) {
                $resources[$type->value][] = $id;
            }
        }

        foreach ($resources as &$ids) {
            sort($ids);
        }

        return ['plans' => $plans, 'resources' => $resources];
    }

    /**
     * The rule that governs a resource, or null when it is not protected.
     * For an article, pass its category id when known to save a query.
     */
    public function getResourceRestriction(ResourceType $type, int $id, ?int $categoryId = null): ?Restriction
    {
        if ($id <= 0) {
            return null;
        }

        return match ($type) {
            ResourceType::Download => $this->downloadRestriction($id),
            ResourceType::Article  => $this->rules()[$type->value][$id] ?? $this->categoryRestriction($categoryId ?? $this->articleCategory($id)),
            ResourceType::Category => $this->categoryRestriction($id),
            default                => $this->rules()[$type->value][$id] ?? null,
        };
    }

    /**
     * @param bool $bypass the caller established that the user may bypass restrictions (jsm.access.bypass)
     */
    public function canAccessResource(int $userId, ResourceType $type, int $id, bool $bypass = false, ?int $categoryId = null): AccessDecision
    {
        if ($type === ResourceType::Download && !$this->downloadExists($id)) {
            return AccessDecision::deny(AccessDecision::NOT_FOUND, null);
        }

        $restriction = $this->getResourceRestriction($type, $id, $categoryId);

        if ($restriction === null) {
            return AccessDecision::grant(AccessDecision::UNRESTRICTED);
        }

        if ($bypass) {
            return AccessDecision::grant(AccessDecision::BYPASS, $restriction);
        }

        if ($userId <= 0) {
            return AccessDecision::deny(AccessDecision::GUEST, $restriction);
        }

        if (array_intersect($restriction->planIds, $this->getUserPlans($userId)) !== []) {
            return AccessDecision::grant(AccessDecision::ENTITLED, $restriction);
        }

        return AccessDecision::deny(AccessDecision::NO_PLAN, $restriction);
    }

    /** @return list<int> ids of resources of this type governed by a published rule */
    public function restrictedIds(ResourceType $type): array
    {
        return array_keys($this->rules()[$type->value] ?? []);
    }

    /** True when any published rule exists for one of the types (lets callers skip work on unprotected sites). */
    public function hasRules(ResourceType ...$types): bool
    {
        foreach ($types as $type) {
            if (($this->rules()[$type->value] ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Articles whose introduction is exactly this text, among the protected ones. Article modules (mod_articles,
     * mod_articles_category, mod_articles_news) prepare the bare introduction without the article id, so this is how
     * the content plugin recognises them.
     *
     * @return list<array{id: int, catid: int}>
     */
    public function protectedArticlesWithIntro(string $introHtml): array
    {
        if (trim($introHtml) === '' || !$this->hasRules(ResourceType::Article, ResourceType::Category)) {
            return [];
        }

        $articles   = $this->restrictedIds(ResourceType::Article);
        $categories = $this->protectedCategoryTree();
        $scope      = [];

        if ($articles !== []) {
            $scope[] = $this->db->quoteName('id') . ' IN (' . implode(',', $articles) . ')';
        }

        if ($categories !== []) {
            $scope[] = $this->db->quoteName('catid') . ' IN (' . implode(',', $categories) . ')';
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'catid']))
            ->from($this->db->quoteName('#__content'))
            ->where($this->db->quoteName('introtext') . ' = :intro')
            ->where('(' . implode(' OR ', $scope) . ')')
            ->setLimit(20)
            ->bind(':intro', $introHtml);

        return array_map(
            static fn (object $r): array => ['id' => (int) $r->id, 'catid' => (int) $r->catid],
            $this->db->setQuery($query)->loadObjectList()
        );
    }

    /** @return list<int> categories governed by a rule, with all their descendants */
    private function protectedCategoryTree(): array
    {
        $roots = $this->restrictedIds(ResourceType::Category);

        if ($roots === []) {
            return [];
        }

        $query = $this->db->createQuery()
            ->select('DISTINCT ' . $this->db->quoteName('c.id'))
            ->from($this->db->quoteName('#__categories', 'c'))
            ->join(
                'INNER',
                $this->db->quoteName('#__categories', 'p'),
                $this->db->quoteName('c.lft') . ' >= ' . $this->db->quoteName('p.lft') . ' AND ' . $this->db->quoteName('c.rgt') . ' <= '
                . $this->db->quoteName('p.rgt') . ' AND ' . $this->db->quoteName('c.extension') . ' = ' . $this->db->quoteName('p.extension')
            )
            ->whereIn($this->db->quoteName('p.id'), $roots);

        $ids = array_map('intval', $this->db->setQuery($query)->loadColumn());

        return array_values(array_unique([...$roots, ...$ids]));
    }

    /** Forgets memoised results (after an administrator changes rules or a subscription changes). */
    public function reset(): void
    {
        $this->planCache         = [];
        $this->rules             = null;
        $this->categoryPaths     = [];
        $this->articleCategories = [];
        $this->downloads         = [];
    }

    /** @return array<string, array<int, Restriction>> */
    private function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName(['id', 'resource_type', 'resource_id', 'restriction_mode', 'preview_length', 'message', 'redirect_url']))
            ->from($this->db->quoteName('#__jsm_access_rules'))
            ->where($this->db->quoteName('state') . ' = 1')
            ->whereIn($this->db->quoteName('resource_type'), ResourceType::ruleValues(), ParameterType::STRING);
        $rows = $this->db->setQuery($query)->loadObjectList();

        $plans = [];

        if ($rows !== []) {
            $query = $this->db->createQuery()
                ->select($this->db->quoteName(['resource_type', 'resource_id', 'plan_id']))
                ->from($this->db->quoteName('#__jsm_plan_access'))
                ->whereIn($this->db->quoteName('resource_type'), ResourceType::ruleValues(), ParameterType::STRING);

            foreach ($this->db->setQuery($query)->loadObjectList() as $map) {
                $plans[$map->resource_type . ':' . (int) $map->resource_id][] = (int) $map->plan_id;
            }
        }

        $rules = [];

        foreach ($rows as $row) {
            $type = ResourceType::from((string) $row->resource_type);
            $mode = RestrictionMode::tryFrom((string) $row->restriction_mode) ?? RestrictionMode::Full;

            if (!\in_array($mode, $type->allowedModes(), true)) {
                $mode = $type->allowedModes()[0];
            }

            $id = (int) $row->resource_id;
            $rules[$type->value][$id] = new Restriction(
                $type,
                $id,
                $mode,
                $plans[$type->value . ':' . $id] ?? [],
                (int) $row->preview_length,
                (string) $row->message,
                (string) $row->redirect_url,
                (int) $row->id
            );
        }

        return $this->rules = $rules;
    }

    private function categoryRestriction(int $categoryId): ?Restriction
    {
        if ($categoryId <= 0 || !$this->hasRules(ResourceType::Category)) {
            return null;
        }

        foreach ($this->categoryPath($categoryId) as $id) {
            if (isset($this->rules()[ResourceType::Category->value][$id])) {
                return $this->rules()[ResourceType::Category->value][$id];
            }
        }

        return null;
    }

    /** @return list<int> the category and its ancestors, nearest first */
    private function categoryPath(int $categoryId): array
    {
        if (isset($this->categoryPaths[$categoryId])) {
            return $this->categoryPaths[$categoryId];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('p.id'))
            ->from($this->db->quoteName('#__categories', 'c'))
            ->join(
                'INNER',
                $this->db->quoteName('#__categories', 'p'),
                $this->db->quoteName('p.lft') . ' <= ' . $this->db->quoteName('c.lft') . ' AND ' . $this->db->quoteName('p.rgt') . ' >= '
                . $this->db->quoteName('c.rgt') . ' AND ' . $this->db->quoteName('p.extension') . ' = ' . $this->db->quoteName('c.extension')
            )
            ->where($this->db->quoteName('c.id') . ' = :id')
            ->order($this->db->quoteName('p.lft') . ' DESC')
            ->bind(':id', $categoryId, ParameterType::INTEGER);

        $path = array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));

        return $this->categoryPaths[$categoryId] = $path !== [] ? $path : [$categoryId];
    }

    private function articleCategory(int $articleId): int
    {
        if (!isset($this->articleCategories[$articleId])) {
            if (!$this->hasRules(ResourceType::Category)) {
                return 0;
            }

            $query = $this->db->createQuery()
                ->select($this->db->quoteName('catid'))
                ->from($this->db->quoteName('#__content'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $articleId, ParameterType::INTEGER);
            $this->articleCategories[$articleId] = (int) $this->db->setQuery($query)->loadResult();
        }

        return $this->articleCategories[$articleId];
    }

    private function downloadExists(int $id): bool
    {
        return $this->downloadRestriction($id) !== null;
    }

    /** Every published download is protected; its plans come from #__jsm_plan_access. */
    private function downloadRestriction(int $id): ?Restriction
    {
        $key   = $id;
        $cache = &$this->downloads;

        if (\array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $query = $this->db->createQuery()
            ->select($this->db->quoteName('id'))
            ->from($this->db->quoteName('#__jsm_downloads'))
            ->where($this->db->quoteName('id') . ' = :id')
            ->where($this->db->quoteName('state') . ' = 1')
            ->bind(':id', $id, ParameterType::INTEGER);

        if (!$this->db->setQuery($query)->loadResult()) {
            return $cache[$key] = null;
        }

        $type  = ResourceType::Download->value;
        $query = $this->db->createQuery()
            ->select($this->db->quoteName('plan_id'))
            ->from($this->db->quoteName('#__jsm_plan_access'))
            ->where($this->db->quoteName('resource_type') . ' = :type')
            ->where($this->db->quoteName('resource_id') . ' = :id')
            ->bind(':type', $type)
            ->bind(':id', $id, ParameterType::INTEGER);
        $plans = array_values(array_map('intval', $this->db->setQuery($query)->loadColumn()));

        return $cache[$key] = new Restriction(ResourceType::Download, $id, RestrictionMode::Full, $plans);
    }
}
