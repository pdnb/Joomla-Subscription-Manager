<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Service;

use Jsm\Component\Jsm\Administrator\Domain\Clock;
use Jsm\Component\Jsm\Administrator\Domain\DateRange;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Append-only audit trail. Secrets are redacted before storage.
 */
final class AuditLogService
{
    public const ACTOR_USER     = 'user';
    public const ACTOR_ADMIN    = 'admin';
    public const ACTOR_SYSTEM   = 'system';
    public const ACTOR_PROVIDER = 'provider';

    private const ACTOR_TYPES = [self::ACTOR_USER, self::ACTOR_ADMIN, self::ACTOR_SYSTEM, self::ACTOR_PROVIDER];

    /** Long words: redacted wherever they appear in a key (e.g. webhookSecret, access_token). */
    private const SECRET_SUBSTRINGS = '/(secret|token|password|passwd|apikey|authorization|signature)/i';

    /** Short words: redacted only as a whole key segment, so "company" is not mistaken for "pan". */
    private const SECRET_SEGMENTS = ['pan', 'card', 'cvv', 'cvc', 'pin', 'key'];

    public function __construct(private readonly DatabaseInterface $db, private readonly Clock $clock)
    {
    }

    /**
     * @param array<string,mixed>|null $oldValues
     * @param array<string,mixed>|null $newValues
     */
    public function record(
        string $action,
        string $entityType,
        ?int $entityId,
        string $actorType,
        ?int $actorId,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $ipAddress = null,
        ?string $userAgent = null
    ): int {
        if (!\in_array($actorType, self::ACTOR_TYPES, true)) {
            throw new \InvalidArgumentException('Unknown actor type: ' . $actorType);
        }

        if ($action === '' || $entityType === '') {
            throw new \InvalidArgumentException('Audit action and entity type are required');
        }

        $old     = $oldValues === null ? null : json_encode(self::redact($oldValues), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $new     = $newValues === null ? null : json_encode(self::redact($newValues), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $created = $this->clock->now()->format(DateRange::DB_FORMAT);
        $ip      = $ipAddress === null ? null : substr($ipAddress, 0, 45);
        $ua      = $userAgent === null ? null : mb_substr($userAgent, 0, 255);

        $query = $this->db->createQuery()
            ->insert($this->db->quoteName('#__jsm_audit_logs'))
            ->columns($this->db->quoteName([
                'actor_type', 'actor_id', 'action', 'entity_type', 'entity_id',
                'old_values', 'new_values', 'ip_address', 'user_agent', 'created',
            ]))
            ->values(':actor_type, :actor_id, :action, :entity_type, :entity_id, :old_values, :new_values, :ip, :ua, :created')
            ->bind(':actor_type', $actorType)
            ->bind(':actor_id', $actorId, $actorId === null ? ParameterType::NULL : ParameterType::INTEGER)
            ->bind(':action', $action)
            ->bind(':entity_type', $entityType)
            ->bind(':entity_id', $entityId, $entityId === null ? ParameterType::NULL : ParameterType::INTEGER)
            ->bind(':old_values', $old, $old === null ? ParameterType::NULL : ParameterType::STRING)
            ->bind(':new_values', $new, $new === null ? ParameterType::NULL : ParameterType::STRING)
            ->bind(':ip', $ip, $ip === null ? ParameterType::NULL : ParameterType::STRING)
            ->bind(':ua', $ua, $ua === null ? ParameterType::NULL : ParameterType::STRING)
            ->bind(':created', $created);

        $this->db->setQuery($query)->execute();

        return (int) $this->db->insertid();
    }

    public static function isSecretKey(string $key): bool
    {
        // camelCase -> snake_case, then split into segments.
        $snake    = strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $key));
        $segments = preg_split('/[^a-z0-9]+/', $snake) ?: [];

        return preg_match(self::SECRET_SUBSTRINGS, str_replace(['_', '-'], '', $snake)) === 1
            || array_intersect($segments, self::SECRET_SEGMENTS) !== [];
    }

    /**
     * @param array<string|int,mixed> $values
     * @return array<string|int,mixed>
     */
    public static function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (\is_string($key) && self::isSecretKey($key)) {
                $values[$key] = '[REDACTED]';
            } elseif (\is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }

        return $values;
    }
}
