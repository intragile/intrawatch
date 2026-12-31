<?php

namespace App\Monitoring\Net;

use InvalidArgumentException;

/**
 * Decides which IP addresses a check may connect to, based on a list of blocked CIDR networks.
 */
final class NetworkPolicy
{
    /** @var list<array{0: string, 1: int}> Packed network address and prefix length. */
    private array $blocked = [];

    /**
     * @param  list<string>  $networks  Blocked IPv4 and IPv6 CIDRs; a bare address is treated as a single host.
     * @param  bool  $pinsProxyTargets  Whether a proxy is handed the checked IP of its target instead of the name
     *                                  (see AllowedAddressResolver::resolveTunnelTarget()). Set when
     *                                  CHECK_PRIVATE_NETWORKS denies; otherwise proxied host names are checked
     *                                  on a best-effort basis and the proxy resolves them itself.
     */
    public function __construct(
        private readonly array $networks = [],
        public readonly bool $pinsProxyTargets = false,
    ) {
        foreach ($networks as $cidr) {
            $this->blocked[] = self::parse($cidr);
        }
    }

    /**
     * Cloud instance metadata endpoints, blocked for monitors on top of the configured list unless
     * monitoring.worker.allow_metadata (CHECK_ALLOW_METADATA) is set, and always blocked for notifications:
     * AWS IMDS, ECS task metadata, EKS Pod Identity, AWS IMDS over IPv6, GCP metadata over IPv6, Alibaba Cloud and
     * the Azure WireServer (168.63.129.16, which hands out VM configuration and extension settings).
     * The rest of 169.254.0.0/16 stays reachable for monitors, because intranet link-local devices are
     * legitimate targets. The IPv4 entries also cover every IPv6 form that embeds them (see embeddedIpv4()),
     * and CHECK_ALLOW_METADATA lifts those together with the plain IPv4 address.
     */
    public const METADATA_NETWORKS = [
        '169.254.169.254/32', '169.254.170.2/32', '169.254.170.23/32', 'fd00:ec2::254/128', 'fd20:ce::254/128', '100.100.100.200/32',
        '168.63.129.16/32',
    ];

    /**
     * Loopback, private, shared (CGNAT), link-local, unique-local, IETF protocol assignment, benchmarking,
     * multicast and reserved networks, and the IPv6 translation prefixes that can embed any IPv4 address
     * (NAT64 and 6to4); registries are never there.
     */
    public const NON_PUBLIC_NETWORKS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.168.0.0/16', '198.18.0.0/15', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '64:ff9b::/96', '2002::/16', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    /**
     * The networks CHECK_PRIVATE_NETWORKS=deny adds: NON_PUBLIC_NETWORKS without the translation prefixes
     * (NAT64, 6to4). A translated address is still checked as the IPv4 address it embeds (see allows()), so a
     * private address behind NAT64 stays blocked while a public one, which an IPv6-only network with DNS64
     * reaches only that way, stays reachable.
     */
    public const PRIVATE_NETWORKS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.168.0.0/16', '198.18.0.0/15', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    /**
     * The configured policy plus every non-public network, for traffic to domain registries and IANA, whose
     * servers are always public. A redirect or a referral can then never reach an internal host.
     */
    public static function forRegistries(): self
    {
        return new self([...self::fromConfig(denyPrivate: false)->networks, ...self::NON_PUBLIC_NETWORKS]);
    }

    /**
     * Cloud metadata, link-local and translation networks, and the unspecified addresses (which connect to the
     * local host), that notification targets must never reach, on top of the configured list. The metadata list
     * applies even when CHECK_ALLOW_METADATA lifts it for monitors. Loopback and private networks stay allowed so
     * self-hosted receivers work.
     */
    public const NOTIFICATION_BLOCKED_NETWORKS = [
        ...self::METADATA_NETWORKS, '169.254.0.0/16', 'fe80::/10', '64:ff9b::/96', '2002::/16', '0.0.0.0/8', '::/128',
    ];

    /**
     * @param  bool|null  $denyPrivate  Whether PRIVATE_NETWORKS are blocked too; null follows PrivateNetworkMode.
     */
    public static function forNotifications(?bool $denyPrivate = null): self
    {
        return new self([...self::fromConfig($denyPrivate)->networks, ...self::NOTIFICATION_BLOCKED_NETWORKS]);
    }

    /**
     * The monitor policy: the configured networks plus the built-in metadata list, which only
     * monitoring.worker.allow_metadata removes, plus PRIVATE_NETWORKS when PrivateNetworkMode denies them. The
     * configured list extends the built-in ones, never replaces them. The notification policy builds on this
     * one, so the private network mode applies to notifications too. When private networks are denied the
     * policy also pins proxied targets to a checked address.
     *
     * @param  bool|null  $denyPrivate  Whether PRIVATE_NETWORKS are blocked; null follows PrivateNetworkMode.
     */
    public static function fromConfig(?bool $denyPrivate = null): self
    {
        $configured = array_values(array_filter(
            (array) config('monitoring.worker.blocked_networks', []),
            is_string(...),
        ));

        $networks = config('monitoring.worker.allow_metadata', false) === true
            ? $configured
            : [...$configured, ...self::METADATA_NETWORKS];

        $deny = $denyPrivate ?? PrivateNetworkMode::denies();

        return new self($deny ? [...$networks, ...self::PRIVATE_NETWORKS] : $networks, pinsProxyTargets: $deny);
    }

    /**
     * Whether a connection to the address is permitted. Anything that is not an IP address is denied.
     * A translation address (NAT64, 6to4, SIIT, Teredo) is checked both as itself, so IPv6 rules on the
     * translation prefixes keep matching, and as every IPv4 address it may embed, so it cannot bypass an IPv4
     * rule. An unspecified address (0.0.0.0/8, ::) connects to the local host, so it is also checked as the
     * loopback address: a policy that blocks 127.0.0.0/8 or ::1 then blocks it too.
     */
    public function allows(string $ip): bool
    {
        $packed = self::pack(trim($ip, '[]'));
        if ($packed === null) {
            return false;
        }

        $candidates = [$packed, ...self::embeddedIpv4($packed)];
        if (strlen($packed) === 4 && $packed[0] === "\0") {
            $candidates[] = "\x7f\0\0\1";
        } elseif ($packed === str_repeat("\0", 16)) {
            $candidates[] = str_repeat("\0", 15)."\1";
        }

        foreach ($candidates as $address) {
            foreach ($this->blocked as [$network, $prefix]) {
                if (strlen($network) === strlen($address) && self::matches($address, $network, $prefix)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The IPv4 addresses an IPv6 address may embed, for the translation mechanisms that forward it to that IPv4
     * host and so could otherwise bypass an IPv4 rule. Blocking the whole prefixes instead would cut monitors off
     * from legitimate public targets behind NAT64. This deliberately stays out of pack(), so explicit IPv6 rules
     * on these prefixes still apply.
     *
     * - well-known NAT64 64:ff9b::/96 and SIIT IPv4-translated ::ffff:0:0/96: the last 32 bits;
     * - local-use NAT64 64:ff9b:1::/48 (RFC 8215): every RFC 6052 layout a /48 can carry (/48, /56, /64, /96),
     *   because the translator's prefix length is not visible in the address;
     * - 6to4 2002::/16: bits 16-48;
     * - Teredo 2001::/32: the client address, stored inverted in the last 32 bits.
     *
     * @return list<string>
     */
    private static function embeddedIpv4(string $packed): array
    {
        if (strlen($packed) !== 16) {
            return [];
        }

        if (str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\0", 8))
            || str_starts_with($packed, str_repeat("\0", 8)."\xff\xff\0\0")) {
            return [substr($packed, 12, 4)];
        }

        if (str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01")) {
            return [
                substr($packed, 6, 2).substr($packed, 9, 2),
                substr($packed, 7, 1).substr($packed, 9, 3),
                substr($packed, 9, 4),
                substr($packed, 12, 4),
            ];
        }

        if (str_starts_with($packed, "\x20\x02")) {
            return [substr($packed, 2, 4)];
        }

        if (str_starts_with($packed, "\x20\x01\x00\x00")) {
            return [substr($packed, 12, 4) ^ "\xff\xff\xff\xff"];
        }

        return [];
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function parse(string $cidr): array
    {
        $cidr = trim($cidr);
        $parts = explode('/', $cidr, 2);
        $length = $parts[1] ?? null;

        $packed = self::pack($parts[0]);
        if ($packed === null) {
            throw new InvalidArgumentException("Invalid network address in \"{$cidr}\".");
        }

        $max = strlen($packed) * 8;
        if ($length === null) {
            $prefix = $max;
        } elseif (ctype_digit($length) && (int) $length <= $max) {
            $prefix = (int) $length;
        } else {
            throw new InvalidArgumentException("Invalid prefix length in \"{$cidr}\".");
        }

        return [$packed, $prefix];
    }

    /**
     * Packs an address to 4 or 16 bytes; IPv4-mapped and IPv4-compatible IPv6 addresses collapse to their IPv4
     * form so they cannot bypass an IPv4 rule. `::` and `::1` keep their IPv6 meaning.
     */
    private static function pack(string $ip): ?string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return substr($packed, 12);
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 12)) && strcmp(substr($packed, 12), "\0\0\0\1") > 0) {
            return substr($packed, 12);
        }

        return $packed;
    }

    private static function matches(string $address, string $network, int $prefix): bool
    {
        $bytes = intdiv($prefix, 8);
        if ($bytes > 0 && substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        $bits = $prefix % 8;
        if ($bits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $bits)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}
