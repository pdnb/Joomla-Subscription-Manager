<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Notification\MailSender;
use Jsm\Component\Jsm\Administrator\Payment\GatewayRegistry;
use Joomla\Database\DatabaseInterface;

/**
 * Builds JSM business services with shared dependencies. One instance per request: the billing services share a
 * single TransactionRunner, so nested operations join one database transaction.
 */
final class ServiceFactory
{
    private ?AuditLogService $auditLog = null;
    private ?TransactionRunner $tx = null;
    private ?SubscriptionHistory $history = null;
    private ?CouponService $coupons = null;
    private ?OrderService $orders = null;
    private ?SubscriptionService $subscriptions = null;
    private ?OrderFulfilmentService $fulfilment = null;
    private ?CheckoutService $checkout = null;
    private ?Settings $settings = null;
    private ?NotificationService $notifications = null;
    private ?PaymentService $payments = null;
    private ?RefundService $refunds = null;
    private ?SubscriptionAccessService $access = null;
    private ?UserGroupSync $userGroups = null;
    private ?ReceiptService $receipts = null;

    /**
     * @param Settings|\Closure(): Settings|null               $settingsSource component options, or a loader called on first use
     * @param GatewayRegistry|\Closure(): GatewayRegistry|null $gatewaySource  enabled jsmpayment gateways, loaded on first use
     * @param (\Closure(int): bool)|null $privilegedGroupCheck           replaces Joomla's admin-permission check of user groups (tests)
     */
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly Settings|\Closure|null $settingsSource = null,
        private readonly GatewayRegistry|\Closure|null $gatewaySource = null,
        private readonly ?string $webRoot = null,
        private readonly MailSender|\Closure|null $mailSource = null,
        private readonly ?\Closure $privilegedGroupCheck = null
    ) {
    }

    public function renewals(): RenewalService
    {
        return new RenewalService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->settings(),
            $this->subscriptions(),
            $this->checkout(),
            $this->payments(),
            $this->notifications()
        );
    }

    public function taskRunner(): TaskRunner
    {
        return new TaskRunner($this->db, $this->clock, $this->auditLog());
    }

    public function automation(): AutomationService
    {
        return new AutomationService(
            $this->taskRunner(),
            $this->settings(),
            $this->subscriptions(),
            $this->renewals(),
            $this->payments(),
            $this->orders(),
            $this->notifications(),
            $this->userGroups()
        );
    }

    public function notifications(): NotificationService
    {
        return $this->notifications ??= new NotificationService(
            $this->db,
            $this->clock,
            $this->settings(),
            $this->mailSource,
            fn (int $receiptId): array => $this->receipts()->attachments($receiptId)
        );
    }

    public function receipts(): ReceiptService
    {
        return $this->receipts ??= new ReceiptService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->settings(),
            $this->siteZone(),
            $this->notifications(),
            $this->webRoot
        );
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function db(): DatabaseInterface
    {
        return $this->db;
    }

    public function settings(): Settings
    {
        if ($this->settings === null) {
            $source         = $this->settingsSource;
            $this->settings = $source instanceof \Closure ? $source() : ($source ?? new Settings());
        }

        return $this->settings;
    }

    public function auditLog(): AuditLogService
    {
        return $this->auditLog ??= new AuditLogService($this->db, $this->clock);
    }

    public function transactions(): TransactionRunner
    {
        return $this->tx ??= new TransactionRunner($this->db);
    }

    public function plans(?string $defaultCurrency = null): PlanService
    {
        return new PlanService($this->db, $this->clock, $this->auditLog(), $defaultCurrency ?? $this->settings()->defaultCurrency, $this->transactions());
    }

    public function planCatalog(): PlanCatalogService
    {
        return new PlanCatalogService($this->db);
    }

    public function members(): MemberService
    {
        return new MemberService($this->db, $this->clock, $this->auditLog(), $this->userGroups(), $this->planCatalog());
    }

    public function coupons(): CouponService
    {
        return $this->coupons ??= new CouponService($this->db, $this->clock, $this->auditLog(), $this->transactions());
    }

    public function orders(): OrderService
    {
        return $this->orders ??= new OrderService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->coupons(),
            $this->history(),
            $this->settings(),
            $this->notifications()
        );
    }

    public function subscriptions(): SubscriptionService
    {
        return $this->subscriptions ??= new SubscriptionService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->orders(),
            $this->history(),
            $this->notifications(),
            $this->siteZone()
        );
    }

    private function siteZone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings()->siteTimezone);
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    public function fulfilment(): OrderFulfilmentService
    {
        return $this->fulfilment ??= new OrderFulfilmentService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->orders(),
            $this->subscriptions(),
            $this->notifications(),
            $this->receipts()
        );
    }

    public function checkout(): CheckoutService
    {
        return $this->checkout ??= new CheckoutService(
            $this->db,
            $this->clock,
            $this->transactions(),
            $this->members(),
            $this->planCatalog(),
            $this->coupons(),
            $this->orders(),
            $this->subscriptions(),
            $this->fulfilment(),
            $this->payments(),
            $this->auditLog(),
            $this->settings()->graceDays,
            $this->siteZone()
        );
    }

    public function maintenance(): BillingMaintenanceService
    {
        return new BillingMaintenanceService(
            $this->auditLog(),
            $this->orders(),
            $this->subscriptions(),
            $this->settings(),
            $this->payments(),
            $this->renewals()
        );
    }

    public function payments(): PaymentService
    {
        return $this->payments ??= new PaymentService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->orders(),
            $this->fulfilment(),
            $this->gatewaySource ?? new GatewayRegistry(),
            fn (): SlipStorage => new SlipStorage($this->settings()->privateStoragePath, $this->settings()->slipMaxKb * 1024, $this->webRoot),
            $this->settings()->orderPrefix,
            $this->notifications(),
            $this->subscriptions(),
            fn (): array => $this->settings()->donationMethods
        );
    }

    public function refunds(): RefundService
    {
        return $this->refunds ??= new RefundService($this->db, $this->clock, $this->auditLog(), $this->transactions(), $this->payments());
    }

    public function webhooks(): WebhookService
    {
        return new WebhookService($this->db, $this->clock, $this->payments(), $this->refunds());
    }

    /** One per request: it memoises rules and entitlements. */
    public function access(): SubscriptionAccessService
    {
        return $this->access ??= new SubscriptionAccessService($this->db, $this->clock, $this->settings()->graceDays);
    }

    /** Plan to Joomla user group mapping and sync; shares this request's entitlement cache and transaction. */
    public function userGroups(): UserGroupSync
    {
        return $this->userGroups ??= new UserGroupSync($this->db, $this->clock, $this->auditLog(), $this->access(), $this->transactions(), $this->privilegedGroupCheck);
    }

    public function accessRules(): AccessRuleService
    {
        return new AccessRuleService($this->db, $this->clock, $this->auditLog(), $this->transactions());
    }

    public function downloads(): DownloadService
    {
        return new DownloadService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->access(),
            $this->accessRules(),
            fn (): DownloadStorage => new DownloadStorage($this->settings()->privateStoragePath, $this->settings()->downloadMaxMb * 1048576, $this->webRoot)
        );
    }

    public function donations(): DonationService
    {
        return new DonationService(
            $this->db,
            $this->clock,
            $this->auditLog(),
            $this->transactions(),
            $this->orders(),
            $this->payments(),
            $this->settings()
        );
    }

    public function memberPortal(): MemberPortalService
    {
        return new MemberPortalService($this->db);
    }

    public function reports(): ReportService
    {
        return new ReportService($this->db, $this->settings()->fieldCountry);
    }

    public function dashboardStats(\DateTimeZone $siteZone): DashboardStatsService
    {
        return new DashboardStatsService($this->db, $this->clock, $siteZone);
    }

    private function history(): SubscriptionHistory
    {
        return $this->history ??= new SubscriptionHistory($this->db, $this->clock, $this->userGroups());
    }
}
