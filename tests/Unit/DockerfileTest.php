<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Release builds must use exactly the base images their tests ran on (SC-011, B-04, AC-09): every stage and the
 * Dockerfile frontend are pinned to a digest, and the base labels name the runtime base that is actually used.
 */
class DockerfileTest extends TestCase
{
    private function dockerfile(): string
    {
        $content = file_get_contents(dirname(__DIR__, 2).'/docker/Dockerfile');
        $this->assertIsString($content);

        return $content;
    }

    public function test_every_stage_and_the_frontend_are_pinned_to_a_digest(): void
    {
        preg_match_all('/^FROM\s+(?:--platform=\S+\s+)?(\S+)/m', $this->dockerfile(), $from);
        $this->assertCount(3, $from[1]);
        foreach ($from[1] as $image) {
            $this->assertMatchesRegularExpression('/^[a-z0-9.\/_-]+:[\w.-]+@sha256:[0-9a-f]{64}$/', $image, "{$image} is not tag@digest");
        }

        $this->assertMatchesRegularExpression('/^# syntax=docker\/dockerfile:1@sha256:[0-9a-f]{64}$/m', $this->dockerfile());
    }

    public function test_base_labels_match_the_runtime_stage(): void
    {
        $dockerfile = $this->dockerfile();
        preg_match_all('/^FROM\s+(?:--platform=\S+\s+)?(\S+)/m', $dockerfile, $from);
        $runtime = end($from[1]);
        $this->assertIsString($runtime);
        [$name, $digest] = explode('@', $runtime);

        $this->assertStringContainsString("org.opencontainers.image.base.name=\"docker.io/{$name}\"", $dockerfile);
        $this->assertStringContainsString("org.opencontainers.image.base.digest=\"{$digest}\"", $dockerfile);
    }

    /**
     * Build hosts with umask 0002 (and git archive, which defaults to it) produce 664/775 files; the image must not
     * inherit them, or a process running with group 0 (as on OpenShift) could rewrite the application.
     */
    public function test_the_application_and_its_configuration_are_not_group_or_world_writable(): void
    {
        $dockerfile = $this->dockerfile();
        $this->assertMatchesRegularExpression('/^\s+&& chmod -R go-w \/app$/m', $dockerfile);

        preg_match_all('/^COPY\s+(?!--from)(.*)$/m', substr($dockerfile, (int) strrpos($dockerfile, "\nFROM ")), $copies);
        $this->assertNotEmpty($copies[1]);
        foreach ($copies[1] as $copy) {
            $this->assertMatchesRegularExpression('/^--chmod=0[0-7]?[0-7][45][45] /', $copy, "runtime COPY without a fixed mode: {$copy}");
        }
    }
}
