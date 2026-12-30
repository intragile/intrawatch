<?php

namespace Tests\Feature;

use Laravel\Reverb\Application;
use Laravel\Reverb\ApplicationManager;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use Laravel\Reverb\Protocols\Pusher\Server;
use Ratchet\RFC6455\Messaging\Frame;
use Tests\TestCase;

/**
 * The Reverb limits are the 1.4.2 fix for unauthenticated resource exhaustion (SC-013 / G0-SEC-01): the app key is
 * public, so any client that reaches /app can connect and subscribe to public channels. These tests drive Reverb's
 * own Pusher server with the shipped configuration instead of only reading config values.
 */
class ReverbLimitsTest extends TestCase
{
    private const VARS = ['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET', 'REVERB_APP_MAX_CONNECTIONS', 'REVERB_APP_MAX_CHANNELS_PER_CONNECTION'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::VARS as $name) {
            $this->saved[$name] = getenv($name);
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $value === false ? putenv($name) : putenv("{$name}={$value}");
            unset($_ENV[$name], $_SERVER[$name]);
        }

        parent::tearDown();
    }

    /**
     * Loads config/reverb.php with the given environment and returns the Reverb application it defines.
     *
     * @param  array<string, string|null>  $env
     */
    private function reverbApp(array $env = []): Application
    {
        $env += ['REVERB_APP_ID' => '123456', 'REVERB_APP_KEY' => 'limits-test-key', 'REVERB_APP_SECRET' => 'limits-test-secret'];
        foreach ($env as $name => $value) {
            $value === null ? putenv($name) : putenv("{$name}={$value}");
            unset($_ENV[$name], $_SERVER[$name]);
        }

        // Evaluated directly: refreshApplication() reloads .env, whose loader overwrites the keys it set itself.
        config(['reverb' => require config_path('reverb.php')]);
        $this->app->forgetInstance(ApplicationManager::class);
        $this->app->forgetInstance(ApplicationProvider::class);

        return $this->app->make(ApplicationProvider::class)->findByKey('limits-test-key');
    }

    /**
     * The Pusher server with the in-memory managers that `reverb:start` binds (Servers\Reverb\Factory).
     */
    private function server(): Server
    {
        $this->app->singleton(ChannelManager::class, fn () => new ArrayChannelManager);
        $this->app->bind(ChannelConnectionManager::class, fn () => new ArrayChannelConnectionManager);

        return $this->app->make(Server::class);
    }

    private function connection(Application $app, string $id): LimitsTestConnection
    {
        return new LimitsTestConnection($this->createStub(WebSocketConnection::class), $app, 'http://localhost', $id);
    }

    public function test_defaults_cap_connections_and_channels(): void
    {
        $app = $this->reverbApp(['REVERB_APP_MAX_CONNECTIONS' => null, 'REVERB_APP_MAX_CHANNELS_PER_CONNECTION' => null]);

        $this->assertTrue($app->hasMaxConnectionLimit());
        $this->assertSame(500, $app->maxConnections());
        $this->assertSame(20, $app->maxChannelsPerConnection());
        // Well under the ~1013 sockets at which Reverb's stream_select loop exits.
        $this->assertLessThanOrEqual(500, $app->maxConnections());
    }

    public function test_publishing_to_reverb_does_not_wait_30_seconds_per_event(): void
    {
        // The pusher client's default is 30 s; broadcasts run on the default queue ahead of alert evaluation.
        $this->assertSame(5, config('broadcasting.connections.reverb.options.timeout'));
        $this->assertSame(2, config('broadcasting.connections.reverb.client_options.connect_timeout'));
    }

    public function test_limits_can_be_changed_from_the_environment(): void
    {
        $app = $this->reverbApp(['REVERB_APP_MAX_CONNECTIONS' => '50', 'REVERB_APP_MAX_CHANNELS_PER_CONNECTION' => '5']);

        $this->assertSame(50, $app->maxConnections());
        $this->assertSame(5, $app->maxChannelsPerConnection());
    }

    public function test_the_subscription_over_the_channel_limit_is_refused(): void
    {
        $app = $this->reverbApp(['REVERB_APP_MAX_CHANNELS_PER_CONNECTION' => null]);
        $server = $this->server();
        $connection = $this->connection($app, '1.1');
        $server->open($connection);

        for ($i = 1; $i <= 21; $i++) {
            $server->message($connection, json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => "public-{$i}"]], JSON_THROW_ON_ERROR));
        }

        $this->assertCount(20, $connection->channels());
        $last = json_decode((string) end($connection->sent), true);
        $this->assertSame('pusher:subscription_error', $last['event'] ?? null);
        $this->assertStringContainsString('LimitReached', (string) json_encode($last));
        $this->assertFalse($connection->terminated, 'an over-quota subscription is refused, the connection stays open');

        // Subscribing again to a channel the connection already holds is not a new channel.
        $server->message($connection, json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => 'public-1']], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('LimitReached', (string) end($connection->sent));
    }

    public function test_the_connection_over_the_connection_limit_is_refused_and_closed(): void
    {
        $app = $this->reverbApp(['REVERB_APP_MAX_CONNECTIONS' => '3']);
        $server = $this->server();

        $open = [];
        for ($i = 1; $i <= 3; $i++) {
            $server->open($open[] = $this->connection($app, "2.{$i}"));
        }
        foreach ($open as $connection) {
            $this->assertStringContainsString('pusher:connection_established', (string) $connection->sent[0]);
            $this->assertFalse($connection->terminated);
        }

        $server->open($extra = $this->connection($app, '2.4'));

        $this->assertTrue($extra->terminated);
        $this->assertStringContainsString('4004', (string) $extra->sent[0]);
        $this->assertStringNotContainsString('connection_established', implode("\n", $extra->sent));

        // A closed connection frees its slot.
        $server->close($open[0]);
        $server->open($again = $this->connection($app, '2.5'));
        $this->assertFalse($again->terminated);
        $this->assertStringContainsString('pusher:connection_established', (string) $again->sent[0]);
    }
}

/**
 * Records what Reverb sends instead of writing to a socket.
 */
class LimitsTestConnection extends Connection
{
    /** @var list<string> */
    public array $sent = [];

    public bool $terminated = false;

    public function __construct(WebSocketConnection $connection, Application $application, ?string $origin, private readonly string $socketId)
    {
        parent::__construct($connection, $application, $origin);
    }

    public function identifier(): string
    {
        return $this->socketId;
    }

    public function id(): string
    {
        return $this->socketId;
    }

    public function send(string $message): void
    {
        $this->sent[] = $message;
    }

    public function control(string $type = Frame::OP_PING): void {}

    public function terminate(): void
    {
        $this->terminated = true;
    }
}
