<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\CouponDefinition;
use Jsm\Component\Jsm\Administrator\Domain\CouponRule;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Jsm\Component\Jsm\Administrator\Domain\Money;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Coupons and their usage ledger.
 *
 * A coupon is reserved when an order is placed (usage_count + 1, usage row 'reserved'), applied when the order
 * is paid, and released when the order is cancelled or expires (usage_count - 1). The coupon row is locked while
 * it is priced and reserved, so two members cannot both take the last use of a limited coupon.
 */
final class CouponService
{
    public function __construct(
        private readonly DatabaseInterface $db,
        private readonly Clock $clock,
        private readonly AuditLogService $audit,
        private readonly TransactionRunner $tx
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException|NotFoundException
     */
    public function save(array $input, int $actorId, int $id = 0): int
    {
        $data = CouponDefinition::normalise($input);
        $old  = $id ? (array) $this->get($id) : null;

        $existing = $this->idForCode((string) $data['code']);

        if ($existing !== null && $existing !== $id) {
            throw new ValidationException(['code' => 'COM_JSM_ERROR_COUPON_CODE_TAKEN']);
        }

        if ($old !== null && (int) $old['usage_count'] > 0) {
            // Members already hold this code: its commercial meaning must not change under them.
            foreach (['code', 'discount_type', 'discount_value', 'currency'] as $locked) {
                if ((string) $old[$locked] !== (string) $data[$locked] && !self::sameDecimal($locked, $old[$locked], $data[$locked])) {
                    throw new ValidationException([$locked => 'COM_JSM_ERROR_COUPON_LOCKED_IN_USE']);
                }
            }
        }

        $now = $this->clock->now()->format(DateRange::DB_FORMAT);
        $row = (object) $data;
        $row->modified    = $now;
        $row->modified_by = $actorId;

        if ($id) {
            $row->id = $id;
            $this->db->updateObject('#__jsm_coupons', $row, 'id', true);
        } else {
            $row->created    = $now;
            $row->created_by = $actorId;
            $row->usage_count = 0;
            $this->db->insertObject('#__jsm_coupons', $row, 'id');
            $id = (int) $row->id;
        }

        $this->audit->record($old ? 'coupon.update' : 'coupon.create', 'coupon', $id, AuditLogService::ACTOR_ADMIN, $actorId, $old ? self::subset($old, $data) : null, $data);

        return $id;
    }

    /** @throws NotFoundException */
    public function get(int $id): object
    {
        $row = $this->db->setQuery(
            $this->db->createQuery()->select('*')->from($this->db->quoteName('#__jsm_coupons'))
                ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
        )->loadObject();

        return $row ?: throw new NotFoundException('COM_JSM_ERROR_COUPON_NOT_FOUND');
    }

    /** Discount preview for the checkout page. Not binding: placeOrder() re-prices under a lock. */
    public function preview(string $code, Money $subtotal, int $planId, int $userId): Money
    {
        $id = $this->idForCode(CouponDefinition::normaliseCode($code))
            ?? throw new ValidationException(['coupon_code' => 'COM_JSM_COUPON_INVALID']);

        return CouponRule::discount($this->get($id), $subtotal, $planId, $this->clock->now(), $this->memberUses($id, $userId));
    }

    /**
     * Locks the coupon and prices it for an order (inside a transaction).
     *
     * @return array{0: object, 1: Money}
     * @throws ValidationException
     */
    public function lockAndPrice(string $code, Money $subtotal, int $planId, int $userId): array
    {
        $id     = $this->idForCode(CouponDefinition::normaliseCode($code))
            ?? throw new ValidationException(['coupon_code' => 'COM_JSM_COUPON_INVALID']);
        $coupon = $this->tx->lock('#__jsm_coupons', $id)
            ?? throw new ValidationException(['coupon_code' => 'COM_JSM_COUPON_INVALID']);

        return [$coupon, CouponRule::discount($coupon, $subtotal, $planId, $this->clock->now(), $this->memberUses($id, $userId))];
    }

    /** Records the reservation of a coupon locked by lockAndPrice() for a newly created order. */
    public function reserve(object $coupon, int $userId, int $orderId, Money $discount): void
    {
        $now = $this->clock->now()->format(DateRange::DB_FORMAT);

        $usage = (object) [
            'coupon_id'       => (int) $coupon->id,
            'user_id'         => $userId,
            'order_id'        => $orderId,
            'discount_amount' => $discount->toDecimal(),
            'currency'        => $discount->currency,
            'status'          => 'reserved',
            'created'         => $now,
            'modified'        => $now,
        ];
        $this->db->insertObject('#__jsm_coupon_usages', $usage);

        $this->db->setQuery(
            'UPDATE ' . $this->db->quoteName('#__jsm_coupons') . ' SET ' . $this->db->quoteName('usage_count') . ' = '
            . $this->db->quoteName('usage_count') . ' + 1 WHERE ' . $this->db->quoteName('id') . ' = ' . (int) $coupon->id
        )->execute();
    }

    /** Returns the order's reserved use to the pool (order cancelled / expired / failed). */
    public function release(int $orderId): void
    {
        $this->transitionUsage($orderId, 'released', true);
    }

    /** The order was paid: the reserved use becomes permanent. */
    public function apply(int $orderId): void
    {
        $this->transitionUsage($orderId, 'applied', false);
    }

    /** @throws NotFoundException|StateConflictException */
    public function delete(int $id, int $actorId): void
    {
        $this->tx->run(function () use ($id, $actorId): void {
            $coupon = $this->tx->lock('#__jsm_coupons', $id) ?? throw new NotFoundException('COM_JSM_ERROR_COUPON_NOT_FOUND');

            $used = (int) $this->db->setQuery(
                $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_coupon_usages'))
                    ->where($this->db->quoteName('coupon_id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
            )->loadResult();

            if ($used > 0) {
                throw new StateConflictException('COM_JSM_ERROR_COUPON_IN_USE');
            }

            $this->db->setQuery(
                $this->db->createQuery()->delete($this->db->quoteName('#__jsm_coupons'))
                    ->where($this->db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
            )->execute();

            $this->audit->record('coupon.delete', 'coupon', $id, AuditLogService::ACTOR_ADMIN, $actorId, ['code' => $coupon->code], null);
        });
    }

    public function idForCode(string $code): ?int
    {
        $id = $this->db->setQuery(
            $this->db->createQuery()->select($this->db->quoteName('id'))->from($this->db->quoteName('#__jsm_coupons'))
                ->where($this->db->quoteName('code') . ' = :code')->bind(':code', $code)
        )->loadResult();

        return $id ? (int) $id : null;
    }

    private function memberUses(int $couponId, int $userId): int
    {
        return (int) $this->db->setQuery(
            $this->db->createQuery()->select('COUNT(*)')->from($this->db->quoteName('#__jsm_coupon_usages'))
                ->where([
                    $this->db->quoteName('coupon_id') . ' = :cid',
                    $this->db->quoteName('user_id') . ' = :uid',
                    $this->db->quoteName('status') . " IN ('reserved', 'applied')",
                ])
                ->bind(':cid', $couponId, ParameterType::INTEGER)
                ->bind(':uid', $userId, ParameterType::INTEGER)
        )->loadResult();
    }

    private function transitionUsage(int $orderId, string $to, bool $returnUse): void
    {
        $this->tx->run(function () use ($orderId, $to, $returnUse): void {
            $usage = $this->db->setQuery(
                'SELECT * FROM ' . $this->db->quoteName('#__jsm_coupon_usages') . ' WHERE ' . $this->db->quoteName('order_id')
                . ' = ' . $orderId . ' AND ' . $this->db->quoteName('status') . " = 'reserved' FOR UPDATE"
            )->loadObject();

            if (!$usage) {
                return;
            }

            $updateCouponusages = (object) [
                'id'       => (int) $usage->id,
                'status'   => $to,
                'modified' => $this->clock->now()->format(DateRange::DB_FORMAT),
            ];
            $this->db->updateObject('#__jsm_coupon_usages', $updateCouponusages, 'id');

            if ($returnUse) {
                $this->db->setQuery(
                    'UPDATE ' . $this->db->quoteName('#__jsm_coupons') . ' SET ' . $this->db->quoteName('usage_count')
                    . ' = GREATEST(' . $this->db->quoteName('usage_count') . ' - 1, 0) WHERE ' . $this->db->quoteName('id')
                    . ' = ' . (int) $usage->coupon_id
                )->execute();
            }
        });
    }

    private static function sameDecimal(string $field, mixed $a, mixed $b): bool
    {
        return $field === 'discount_value' && $a !== null && $b !== null
            && self::trimDecimal((string) $a) === self::trimDecimal((string) $b);
    }

    /** "10.5000" -> "10.5", "10.00" -> "10", "10" -> "10". */
    private static function trimDecimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @return array<string, mixed>
     */
    private static function subset(array $old, array $new): array
    {
        return array_intersect_key($old, $new);
    }
}
