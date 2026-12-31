<?php

namespace Tests\Feature\Monitoring;

use Amp\NullCancellation;
use Amp\Socket\InternetAddress;
use App\Alerting\Transport\AddressResolver;
use App\Alerting\Transport\DeliveryFailure;
use App\Alerting\Transport\OutboundHttp;
use App\Enums\ChannelType;
use App\Enums\MonitorType;
use App\Enums\WorkspaceRole;
use App\Models\Monitor;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\Checks\TcpChecker;
use App\Monitoring\Engine\MonitorSpec;
use App\Monitoring\Net\AllowedAddressResolver;
use App\Monitoring\Net\BlockedTarget;
use App\Monitoring\Net\NetworkPolicy;
use App\Monitoring\Net\PrivateNetworkMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StubDnsResolver;
use Tests\TestCase;

/**
 * SEC-001: CHECK_PRIVATE_NETWORKS=deny keeps monitor and notification editors (people and tokens) out of the
 * networks the instance can reach; allow keeps the earlier behaviour for instances that trust their editors.
 */
class PrivateNetworksTest extends TestCase
{
    use RefreshDatabase;

    private function mode(?string $setting): void
    {
        config(['monitoring.worker.private_networks' => $setting]);
        PrivateNetworkMode::forget();
    }

    private function markUpgraded(): void
    {
        DB::table('instance_settings')->insert(['key' => 'private_networks', 'value' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        PrivateNetworkMode::forget();
    }

    public function test_a_new_instance_denies_private_networks_by_default(): void
    {
        $this->mode(null);

        $this->assertSame(['mode' => 'deny', 'source' => 'default'], PrivateNetworkMode::resolve());
        $this->assertFalse(NetworkPolicy::fromConfig()->allows('192.168.1.10'));
    }

    public function test_an_upgraded_instance_keeps_allowing_private_networks(): void
    {
        $this->mode(null);
        $this->markUpgraded();

        $this->assertSame(['mode' => 'allow', 'source' => 'upgrade'], PrivateNetworkMode::resolve());
        $this->assertTrue(NetworkPolicy::fromConfig()->allows('192.168.1.10'));
    }

    public function test_the_setting_wins_over_the_upgrade_marker(): void
    {
        $this->markUpgraded();
        $this->mode('deny');
        $this->assertSame(['mode' => 'deny', 'source' => 'setting'], PrivateNetworkMode::resolve());

        $this->mode(' ALLOW ');
        $this->assertSame(['mode' => 'allow', 'source' => 'setting'], PrivateNetworkMode::resolve());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unknownSettings(): array
    {
        return ['typo' => ['alow'], 'yes' => ['yes'], 'true' => [true], 'admins' => ['admins']];
    }

    #[DataProvider('unknownSettings')]
    public function test_an_unknown_setting_denies(mixed $setting): void
    {
        $this->markUpgraded();
        config(['monitoring.worker.private_networks' => $setting]);
        PrivateNetworkMode::forget();

        $this->assertSame(['mode' => 'deny', 'source' => 'setting'], PrivateNetworkMode::resolve());
    }

    public function test_an_unreadable_database_denies_without_remembering_it(): void
    {
        $this->mode(null);
        Schema::drop('instance_settings');

        $this->assertSame('deny', PrivateNetworkMode::resolve()['mode']);

        Schema::create('instance_settings', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->string('value', 255);
            $table->timestamps();
        });
        DB::table('instance_settings')->insert(['key' => 'private_networks', 'value' => 'allow']);
        $this->assertSame('allow', PrivateNetworkMode::resolve()['mode']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function privateAddresses(): array
    {
        return array_combine($list = [
            '0.0.0.0', '0.1.2.3', '10.0.0.1', '100.64.0.1', '100.127.255.254', '127.0.0.1', '127.255.255.254',
            '169.254.0.1', '169.254.169.254', '172.16.0.1', '172.31.255.254', '192.0.0.8', '192.168.1.1',
            '198.18.0.1', '224.0.0.251', '240.0.0.1', '255.255.255.255',
            '::', '::1', 'fc00::1', 'fd12:3456::1', 'fe80::1', 'ff02::1',
            // IPv4-mapped and -compatible, NAT64 (well-known and local-use), SIIT, 6to4 and Teredo forms.
            '::ffff:10.0.0.1', '::ffff:127.0.0.1', '::10.0.0.1', '64:ff9b::a00:1', '64:ff9b:1::a00:1',
            '::ffff:0:a00:1', '2002:a00:1::', '2002:c0a8:101::1', '2001:0:4136:e378:8000:63bf:f5ff:fffe',
        ], array_map(fn (string $ip): array => [$ip], $list));
    }

    #[DataProvider('privateAddresses')]
    public function test_deny_blocks_every_private_form_for_monitors_and_notifications(string $ip): void
    {
        $this->mode('deny');
        $this->assertFalse(NetworkPolicy::fromConfig()->allows($ip), "monitor {$ip}");
        $this->assertFalse(NetworkPolicy::forNotifications()->allows($ip), "notification {$ip}");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function publicAddresses(): array
    {
        return array_combine($list = [
            '1.1.1.1', '8.8.8.8', '93.184.216.34', '100.63.255.255', '100.128.0.1', '172.15.255.255', '172.32.0.1',
            '192.169.0.1', '2606:4700:4700::1111', '2001:4860:4860::8888', '::ffff:8.8.8.8',
            // A public IPv4 address behind the well-known NAT64 prefix (DNS64 networks) and SIIT stays reachable.
            // The local-use NAT64 prefix (64:ff9b:1::/48) is checked at every RFC 6052 prefix length on purpose,
            // so there only an address whose every possible embedding is public passes.
            '64:ff9b::808:808', '::ffff:0:808:808',
        ], array_map(fn (string $ip): array => [$ip], $list));
    }

    #[DataProvider('publicAddresses')]
    public function test_deny_keeps_public_targets_reachable_for_monitors(string $ip): void
    {
        $this->mode('deny');
        $this->assertTrue(NetworkPolicy::fromConfig()->allows($ip), $ip);
    }

    public function test_allow_keeps_the_earlier_policy(): void
    {
        $this->mode('allow');
        config(['monitoring.worker.blocked_networks' => ['10.0.0.0/8']]);

        $monitors = NetworkPolicy::fromConfig();
        foreach (['127.0.0.1', '192.168.1.1', 'fd00::1', '169.254.10.10'] as $ip) {
            $this->assertTrue($monitors->allows($ip), $ip);
        }
        $this->assertFalse($monitors->allows('10.1.1.1'));
        $this->assertFalse($monitors->allows('169.254.169.254'));
        $this->assertTrue(NetworkPolicy::forNotifications()->allows('192.168.1.1'));
        $this->assertFalse(NetworkPolicy::forNotifications()->allows('169.254.10.10'));
    }

    public function test_deny_also_blocks_metadata_when_allow_metadata_is_set(): void
    {
        $this->mode('deny');
        config(['monitoring.worker.allow_metadata' => true]);

        $this->assertFalse(NetworkPolicy::fromConfig()->allows('169.254.169.254'));
        $this->assertFalse(NetworkPolicy::fromConfig()->allows('fd00:ec2::254'));
    }

    public function test_registries_never_reach_non_public_networks_in_either_mode(): void
    {
        foreach (['allow', 'deny'] as $mode) {
            $this->mode($mode);
            foreach (['127.0.0.1', '10.0.0.1', '64:ff9b::808:808', '2002:808:808::'] as $ip) {
                $this->assertFalse(NetworkPolicy::forRegistries()->allows($ip), "{$mode} {$ip}");
            }
        }
    }

    public function test_a_host_connects_only_to_its_public_addresses_and_is_refused_without_one(): void
    {
        $this->mode('deny');
        $resolver = new AllowedAddressResolver(new StubDnsResolver([
            'mixed.test' => ['93.184.216.34', '10.0.0.5'],
            'v6.test' => ['2606:4700::1', 'fd00::5'],
            'internal.test' => ['10.0.0.5', 'fd00::5'],
        ]), NetworkPolicy::fromConfig());

        // Resolution happens at connect time and the socket opens to a checked address, so a name that also
        // points inside reaches only its public addresses, and DNS rebinding cannot swap the address afterwards.
        $this->assertSame(['93.184.216.34'], $resolver->resolve('mixed.test'));
        $this->assertSame(['2606:4700::1'], $resolver->resolve('v6.test'));

        $this->expectException(BlockedTarget::class);
        $this->expectExceptionMessage('Blocked by network policy');
        $resolver->resolve('internal.test');
    }

    public function test_a_monitor_created_by_an_owner_of_their_own_workspace_cannot_reach_private_networks(): void
    {
        // WORKSPACE_CREATORS=anyone makes every signed-in user the owner of a workspace of their own: being an
        // owner must not unlock the instance's networks.
        $this->mode('deny');
        config(['intrawatch.workspaces.creators' => 'anyone']);
        $user = User::factory()->memberOf(Workspace::factory()->create(), WorkspaceRole::Viewer)->create();

        $slug = $this->actingAs($user)->postJson('/api/v1/workspaces', ['name' => 'Mine'])->assertCreated()->json('data.slug');
        $this->assertIsString($slug);
        $id = $this->actingAs($user)->postJson("/api/v1/workspaces/{$slug}/monitors", [
            'name' => 'internal', 'type' => 'tcp', 'config' => ['host' => '127.0.0.1', 'port' => 6379],
        ])->assertCreated()->json('data.id');

        $outcome = $this->app->make(TcpChecker::class)->check(MonitorSpec::fromModel(Monitor::query()->whereKey($id)->firstOrFail()), new NullCancellation);
        $this->assertSame('Blocked by network policy', $outcome->message);
    }

    public function test_a_monitors_write_token_cannot_reach_private_networks(): void
    {
        $this->mode('deny');
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $token = $editor->createToken('ci', ['monitors:read', 'monitors:write']);
        $token->accessToken->forceFill(['workspace_id' => $workspace->id])->save();

        $id = $this->withToken($token->plainTextToken)->postJson("/api/v1/workspaces/{$workspace->slug}/monitors", [
            'name' => 'internal', 'type' => 'tcp', 'config' => ['host' => '10.0.0.5', 'port' => 22],
        ])->assertCreated()->json('data.id');

        $outcome = $this->app->make(TcpChecker::class)->check(MonitorSpec::fromModel(Monitor::query()->whereKey($id)->firstOrFail()), new NullCancellation);
        $this->assertSame('Blocked by network policy', $outcome->message);
    }

    public function test_allow_lets_the_same_monitor_through_the_policy(): void
    {
        $this->mode('allow');
        $socket = \Amp\Socket\listen('127.0.0.1:0');
        $address = $socket->getAddress();
        $this->assertInstanceOf(InternetAddress::class, $address);

        $monitor = Monitor::factory()->for(Workspace::factory())->create(['type' => MonitorType::Tcp, 'config' => ['host' => '127.0.0.1', 'port' => $address->getPort()]]);
        $outcome = $this->app->make(TcpChecker::class)->check(MonitorSpec::fromModel($monitor), new NullCancellation);
        $socket->close();

        $this->assertNotSame('Blocked by network policy', $outcome->message);
    }

    public function test_deny_blocks_webhook_deliveries_to_private_networks(): void
    {
        $this->mode('deny');
        $http = new OutboundHttp(new class implements AddressResolver
        {
            public function resolve(string $host): array
            {
                return ['192.168.1.20'];
            }
        });

        try {
            $http->send('POST', 'http://receiver.lan/hook', ['json' => ['x' => 1]]);
            $this->fail('Expected DeliveryFailure');
        } catch (DeliveryFailure $e) {
            $this->assertSame('Blocked by network policy', $e->getMessage());
            $this->assertTrue($e->permanent);
        }
    }

    public function test_the_report_lists_what_deny_blocks_without_paths_or_secrets(): void
    {
        $this->mode(null);
        $this->markUpgraded();
        $this->app->instance(AddressResolver::class, new class implements AddressResolver
        {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'nas.lan' => ['192.168.1.5'],
                    'proxy.lan' => ['10.0.0.3'],
                    'example.com' => ['93.184.216.34'],
                    default => [],
                };
            }
        });
        $workspace = Workspace::factory()->create(['name' => 'Home']);
        Monitor::factory()->for($workspace)->create(['name' => 'NAS', 'type' => MonitorType::Http, 'config' => ['url' => 'http://nas.lan:5000/status?token=q-secret', 'proxy' => ['url' => 'http://proxy.lan:3128']]]);
        Monitor::factory()->for($workspace)->create(['name' => 'Public', 'type' => MonitorType::Http, 'config' => ['url' => 'https://example.com/']]);
        Monitor::factory()->for($workspace)->create(['name' => 'Resolver', 'type' => MonitorType::Dns, 'config' => ['name' => 'example.com', 'resolver' => '[fd00::53]:5353']]);
        NotificationChannel::factory()->for($workspace)->create(['name' => 'Hook', 'type' => ChannelType::Webhook, 'config' => ['url' => 'http://127.0.0.1:9000/hook-path-secret'], 'secrets' => []]);

        $command = $this->artisan('intrawatch:network-policy');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command
            ->expectsOutputToContain('Private networks: allow (kept from before the upgrade')
            ->expectsOutputToContain('nas.lan')
            ->expectsOutputToContain('proxy.lan')
            ->expectsOutputToContain('fd00::53')
            ->expectsOutputToContain('127.0.0.1')
            ->doesntExpectOutputToContain('q-secret')
            ->doesntExpectOutputToContain('hook-path-secret')
            ->doesntExpectOutputToContain('Public')
            ->assertExitCode(3);
    }

    public function test_the_report_exits_zero_when_deny_blocks_nothing(): void
    {
        $this->mode('deny');
        $command = $this->artisan('intrawatch:network-policy');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command
            ->expectsOutputToContain('Private networks: deny (set by CHECK_PRIVATE_NETWORKS)')
            ->expectsOutputToContain('blocks no monitor or channel')
            ->assertExitCode(0);
    }

    public function test_the_migration_marks_only_instances_that_already_have_monitors_or_channels(): void
    {
        $migration = require database_path('migrations/2026_12_31_100000_create_instance_settings_table.php');
        $this->assertIsObject($migration);
        $this->assertTrue(method_exists($migration, 'up') && method_exists($migration, 'down'));

        $migration->down();
        $migration->up();
        $this->assertSame(0, DB::table('instance_settings')->count(), 'empty instance');

        $migration->down();
        NotificationChannel::factory()->for(Workspace::factory())->create();
        $migration->up();
        $this->assertEquals('allow', $this->marker(), 'instance with a channel');

        $migration->down();
        NotificationChannel::query()->delete();
        Monitor::factory()->for(Workspace::factory())->create();
        $migration->up();
        $this->assertEquals('allow', $this->marker(), 'instance with a monitor');
    }

    private function marker(): mixed
    {
        return DB::table('instance_settings')->where('key', 'private_networks')->value('value');
    }
}
