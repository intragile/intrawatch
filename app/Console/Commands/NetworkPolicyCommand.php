<?php

namespace App\Console\Commands;

use App\Alerting\Transport\AddressResolver;
use App\Enums\ChannelType;
use App\Enums\MonitorType;
use App\Models\Monitor;
use App\Models\NotificationChannel;
use App\Monitoring\Net\NetworkPolicy;
use App\Monitoring\Net\PrivateNetworkMode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Help;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

#[Signature('intrawatch:network-policy')]
#[Description('Show the private network mode and list the monitors and channels that CHECK_PRIVATE_NETWORKS=deny blocks')]
#[Help(<<<'TXT'
Changes nothing and opens no connection: it only resolves the host names of monitors, monitor proxies and
notification channels, and checks the addresses against the policy that CHECK_PRIVATE_NETWORKS=deny applies.
Hosts are shown without paths, query strings or credentials.

Exit codes: 0 when deny blocks nothing, 3 when it blocks at least one target.
TXT)]
class NetworkPolicyCommand extends Command
{
    public const EXIT_AFFECTED = 3;

    public function handle(AddressResolver $resolver): int
    {
        ['mode' => $mode, 'source' => $source] = PrivateNetworkMode::resolve();
        $this->line("Private networks: {$mode} (".match ($source) {
            PrivateNetworkMode::SOURCE_SETTING => 'set by CHECK_PRIVATE_NETWORKS',
            PrivateNetworkMode::SOURCE_UPGRADE => 'kept from before the upgrade; set CHECK_PRIVATE_NETWORKS to choose',
            default => 'default for a new instance',
        }.')');

        $monitorPolicy = NetworkPolicy::fromConfig(denyPrivate: true);
        $notificationPolicy = NetworkPolicy::forNotifications(denyPrivate: true);

        $rows = [];
        foreach (Monitor::query()->with('workspace:id,name')->orderBy('id')->lazy() as $monitor) {
            foreach ($this->monitorHosts($monitor) as $what => $host) {
                $rows[] = $this->check($resolver, $monitorPolicy, 'monitor', $monitor->id, $monitor->workspace->name ?? '', $monitor->name, $what, $host);
            }
        }
        foreach (NotificationChannel::query()->with('workspace:id,name')->orderBy('id')->lazy() as $channel) {
            foreach ($this->channelHosts($channel) as $what => $host) {
                $rows[] = $this->check($resolver, $notificationPolicy, 'channel', $channel->id, $channel->workspace->name ?? '', $channel->name, $what, $host);
            }
        }

        $blocked = array_values(array_filter($rows, fn (array $row): bool => $row[7] === 'blocked'));
        if ($blocked === []) {
            $this->info('CHECK_PRIVATE_NETWORKS=deny blocks no monitor or channel.');

            return self::SUCCESS;
        }

        $this->warn(count($blocked).' target(s) that CHECK_PRIVATE_NETWORKS=deny blocks:');
        $this->table(['Kind', 'ID', 'Workspace', 'Name', 'Field', 'Host', 'Addresses', 'Under deny'], $blocked);

        return self::EXIT_AFFECTED;
    }

    /**
     * @return array<string, string> Field => host.
     */
    private function monitorHosts(Monitor $monitor): array
    {
        $config = $monitor->config;

        return array_filter(match ($monitor->type) {
            MonitorType::Http => ['url' => self::urlHost($config['url'] ?? null), 'proxy.url' => self::urlHost(Arr::get($config, 'proxy.url'))],
            MonitorType::Tcp, MonitorType::Tls, MonitorType::Ping => ['host' => self::plainHost($config['host'] ?? null)],
            MonitorType::Dns => ['resolver' => self::resolverHost($config['resolver'] ?? null)],
            default => [],
        }, fn (?string $host): bool => $host !== null);
    }

    /**
     * @return array<string, string> Field => host.
     */
    private function channelHosts(NotificationChannel $channel): array
    {
        $config = $channel->config;
        $secrets = is_array($channel->secrets) ? $channel->secrets : [];

        $hosts = [];
        foreach (['url', 'server_url', 'homeserver_url'] as $key) {
            $hosts[$key] = self::urlHost($config[$key] ?? null);
        }
        $hosts['webhook_url'] = self::urlHost($secrets['webhook_url'] ?? null);
        if ($channel->type === ChannelType::Email) {
            $hosts['smtp.host'] = self::plainHost(Arr::get($config, 'smtp.host'));
        }

        return array_filter($hosts, fn (?string $host): bool => $host !== null);
    }

    /**
     * @return list<string>
     */
    private function check(AddressResolver $resolver, NetworkPolicy $policy, string $kind, int $id, string $workspace, string $name, string $field, string $host): array
    {
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $resolver->resolve($host);
        $verdict = $addresses === [] ? 'unresolved' : 'allowed';
        foreach ($addresses as $address) {
            if (! $policy->allows($address)) {
                $verdict = 'blocked';
            }
        }

        return [$kind, (string) $id, $workspace, $name, $field, $host, implode(', ', $addresses), $verdict];
    }

    private static function urlHost(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? trim($host, '[]') : null;
    }

    private static function plainHost(mixed $host): ?string
    {
        return is_string($host) && trim($host) !== '' ? trim(trim($host), '[]') : null;
    }

    /**
     * A resolver is an IP address with an optional port: 192.0.2.53, 192.0.2.53:5353, [2001:db8::53]:53.
     */
    private static function resolverHost(mixed $resolver): ?string
    {
        if (! is_string($resolver) || trim($resolver) === '') {
            return null;
        }
        $resolver = trim($resolver);
        if (filter_var(trim($resolver, '[]'), FILTER_VALIDATE_IP) !== false) {
            return trim($resolver, '[]');
        }
        if (preg_match('/^\[(.+)\]:\d+$/', $resolver, $m) === 1 || preg_match('/^([^:]+):\d+$/', $resolver, $m) === 1) {
            return $m[1];
        }

        return $resolver;
    }
}
