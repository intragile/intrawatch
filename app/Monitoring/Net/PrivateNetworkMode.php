<?php

namespace App\Monitoring\Net;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether monitors and notifications may reach private, loopback and other non-public networks
 * (CHECK_PRIVATE_NETWORKS). `allow` trusts everyone who can edit a monitor or a notification channel with the
 * networks the instance can reach; `deny` adds NetworkPolicy::PRIVATE_NETWORKS to the monitor and notification policies.
 *
 * Resolution order: an explicit CHECK_PRIVATE_NETWORKS (`allow`, anything else denies); otherwise `allow` on an
 * instance upgraded from a release without the setting (the `private_networks` instance setting, written by
 * the migration that introduced it when monitors or channels already existed); otherwise `deny`.
 */
final class PrivateNetworkMode
{
    public const ALLOW = 'allow';

    public const DENY = 'deny';

    /** CHECK_PRIVATE_NETWORKS is set. */
    public const SOURCE_SETTING = 'setting';

    /** Unset, on an instance that existed before the setting: the earlier behaviour is kept. */
    public const SOURCE_UPGRADE = 'upgrade';

    /** Unset, on a new instance. */
    public const SOURCE_DEFAULT = 'default';

    /** @var array{mode: self::ALLOW|self::DENY, source: self::SOURCE_*}|null */
    private static ?array $resolved = null;

    /**
     * @return array{mode: self::ALLOW|self::DENY, source: self::SOURCE_*}
     */
    public static function resolve(): array
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $configured = config('monitoring.worker.private_networks');
        if ($configured !== null && $configured !== '') {
            $mode = is_string($configured) && strtolower(trim($configured)) === self::ALLOW ? self::ALLOW : self::DENY;

            return self::$resolved = ['mode' => $mode, 'source' => self::SOURCE_SETTING];
        }

        $upgrade = self::upgradedInstance();
        if ($upgrade === null) {
            // The database is unreachable or not migrated yet: deny, and look again next time.
            return ['mode' => self::DENY, 'source' => self::SOURCE_DEFAULT];
        }

        return self::$resolved = $upgrade
            ? ['mode' => self::ALLOW, 'source' => self::SOURCE_UPGRADE]
            : ['mode' => self::DENY, 'source' => self::SOURCE_DEFAULT];
    }

    public static function denies(): bool
    {
        return self::resolve()['mode'] === self::DENY;
    }

    /**
     * Forgets the resolved mode, so the next call reads the setting and the database again.
     */
    public static function forget(): void
    {
        self::$resolved = null;
    }

    /**
     * Whether the instance setting marks an upgraded instance; null when it cannot be read.
     *
     * A missing table is checked first instead of caught: on PostgreSQL a failed query aborts the transaction
     * the caller may be in.
     */
    private static function upgradedInstance(): ?bool
    {
        try {
            if (! Schema::hasTable('instance_settings')) {
                return null;
            }

            return DB::table('instance_settings')->where('key', 'private_networks')->value('value') === self::ALLOW;
        } catch (QueryException) {
            return null;
        }
    }
}
