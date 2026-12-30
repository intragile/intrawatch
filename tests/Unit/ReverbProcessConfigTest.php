<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Keeps a flood of websocket clients away from the check workers (SC-013 / G0-SEC-01): Reverb runs with its own
 * memory ceiling and with enough start retries that crashing it cannot stop the container (supervisord's FATAL
 * listener stops the container when any program runs out of retries).
 */
class ReverbProcessConfigTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function program(string $name): array
    {
        $ini = parse_ini_file(dirname(__DIR__, 2).'/docker/supervisord.conf', true, INI_SCANNER_RAW);
        $this->assertIsArray($ini);
        $this->assertArrayHasKey("program:{$name}", $ini);

        /** @var array<string, string> */
        return $ini["program:{$name}"];
    }

    public function test_reverb_runs_with_its_own_memory_limit(): void
    {
        $this->assertStringStartsWith('php -d memory_limit=%(ENV_REVERB_MEMORY_LIMIT)s artisan reverb:start ', $this->program('reverb')['command']);

        $dockerfile = (string) file_get_contents(dirname(__DIR__, 2).'/docker/Dockerfile');
        $this->assertMatchesRegularExpression('/^\s+REVERB_MEMORY_LIMIT=256M \\\\$/m', $dockerfile, 'the image must define the variable supervisord expands');
    }

    public function test_reverb_gets_more_start_retries_than_the_fatal_threshold_of_the_workers(): void
    {
        $this->assertGreaterThanOrEqual(10, (int) $this->program('reverb')['startretries']);
        $this->assertSame('true', $this->program('reverb')['autorestart']);
        // The check workers keep their own policy: a checker that cannot start still stops the container.
        $this->assertSame('3', $this->program('checker')['startretries']);
    }
}
