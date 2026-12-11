<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Public read side of plans: published plans visible to the viewer's Joomla access levels
 * and language, with their features.
 */
final class PlanCatalogService
{
    public function __construct(private readonly DatabaseInterface $db)
    {
    }

    /**
     * @param list<int> $accessLevels viewer's authorised view levels
     * @return list<object> plans, each with ->features (list<object>)
     */
    public function listPublished(array $accessLevels, ?string $language, ?int $categoryId = null): array
    {
        if ($accessLevels === []) {
            return [];
        }

        $query = $this->baseQuery($accessLevels, $language)
            ->order($this->db->quoteName('p.ordering') . ' ASC, ' . $this->db->quoteName('p.id') . ' ASC');

        if ($categoryId !== null && $categoryId > 0) {
            $query->where($this->db->quoteName('p.catid') . ' = :catid')
                ->bind(':catid', $categoryId, ParameterType::INTEGER);
        }

        $plans = $this->db->setQuery($query)->loadObjectList();

        return $this->attachFeatures($plans);
    }

    /**
     * @param list<int> $accessLevels
     * @throws NotFoundException when missing, unpublished, or not visible to the viewer
     */
    public function getPublished(int $id, array $accessLevels, ?string $language): object
    {
        if ($id <= 0 || $accessLevels === []) {
            throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
        }

        $plan = $this->db->setQuery(
            $this->baseQuery($accessLevels, $language)
                ->where($this->db->quoteName('p.id') . ' = :id')
                ->bind(':id', $id, ParameterType::INTEGER)
        )->loadObject();

        if (!$plan) {
            throw new NotFoundException('COM_JSM_ERROR_PLAN_NOT_FOUND');
        }

        return $this->attachFeatures([$plan])[0];
    }

    /**
     * @param list<int> $accessLevels
     * @param ?string   $language content language tag, or null when the site is not multilingual (no filter)
     */
    private function baseQuery(array $accessLevels, ?string $language): \Joomla\Database\QueryInterface
    {
        $published = 1;

        $query = $this->db->createQuery()
            ->select($this->db->quoteName([
                'p.id', 'p.catid', 'p.title', 'p.alias', 'p.description', 'p.plan_type', 'p.price', 'p.currency',
                'p.interval_unit', 'p.interval_count', 'p.duration_days', 'p.trial_days', 'p.is_lifetime',
                'p.allow_auto_renew', 'p.ordering', 'p.fixed_end_month', 'p.fixed_end_day',
            ]))
            ->from($this->db->quoteName('#__jsm_plans', 'p'))
            ->where($this->db->quoteName('p.state') . ' = :published')
            ->whereIn($this->db->quoteName('p.access'), array_map('intval', $accessLevels))
            ->bind(':published', $published, ParameterType::INTEGER);

        if ($language !== null) {
            $query->whereIn($this->db->quoteName('p.language'), [$language, '*'], ParameterType::STRING);
        }

        return $query;
    }

    /**
     * @param list<object> $plans
     * @return list<object>
     */
    private function attachFeatures(array $plans): array
    {
        if ($plans === []) {
            return [];
        }

        $ids  = array_map(static fn (object $p): int => (int) $p->id, $plans);
        $rows = $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName(['plan_id', 'title', 'description']))
                ->from($this->db->quoteName('#__jsm_plan_features'))
                ->whereIn($this->db->quoteName('plan_id'), $ids)
                ->where($this->db->quoteName('state') . ' = 1')
                ->order($this->db->quoteName('ordering') . ' ASC, ' . $this->db->quoteName('id') . ' ASC')
        )->loadObjectList();

        $byPlan = [];

        foreach ($rows as $row) {
            $byPlan[(int) $row->plan_id][] = $row;
        }

        foreach ($plans as $plan) {
            $plan->features = $byPlan[(int) $plan->id] ?? [];
        }

        return $plans;
    }
}
