<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Joomla\Database\DatabaseInterface;

/**
 * Builds JSM business services with shared dependencies. One instance per request.
 */
final class ServiceFactory
{
    private ?AuditLogService $auditLog = null;

    public function __construct(private readonly DatabaseInterface $db, private readonly Clock $clock)
    {
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function auditLog(): AuditLogService
    {
        return $this->auditLog ??= new AuditLogService($this->db, $this->clock);
    }

    public function plans(string $defaultCurrency = 'THB'): PlanService
    {
        return new PlanService($this->db, $this->clock, $this->auditLog(), $defaultCurrency);
    }

    public function planCatalog(): PlanCatalogService
    {
        return new PlanCatalogService($this->db);
    }

    public function members(): MemberService
    {
        return new MemberService($this->db, $this->clock, $this->auditLog());
    }

    public function db(): DatabaseInterface
    {
        return $this->db;
    }

    public function memberPortal(): MemberPortalService
    {
        return new MemberPortalService($this->db);
    }

    public function dashboardStats(\DateTimeZone $siteZone): DashboardStatsService
    {
        return new DashboardStatsService($this->db, $this->clock, $siteZone);
    }
}
