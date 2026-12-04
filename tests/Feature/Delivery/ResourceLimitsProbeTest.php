<?php

declare(strict_types=1);

namespace Tests\Feature\Delivery;

use App\Domain\Delivery\Health\HealthStatus;
use App\Domain\Delivery\Health\Probes\Doctor\ResourceLimitsProbe;
use Tests\TestCase;

class ResourceLimitsProbeTest extends TestCase
{
    private string $originalMemoryLimit;

    private string $originalMaxExecutionTime;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalMemoryLimit = (string) ini_get('memory_limit');
        $this->originalMaxExecutionTime = (string) ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->originalMemoryLimit);
        ini_set('max_execution_time', $this->originalMaxExecutionTime);

        parent::tearDown();
    }

    public function test_is_ok_when_both_limits_meet_the_configured_minimums(): void
    {
        config()->set('esign.cpanel.min_memory_bytes', 256 * 1024 * 1024);
        config()->set('esign.cpanel.min_execution_seconds', 60);
        $this->limit('memory_limit', self::roomyMegabytes().'M');
        $this->limit('max_execution_time', '120');

        $result = $this->app->make(ResourceLimitsProbe::class)->check();

        $this->assertSame(HealthStatus::Ok, $result->status);
    }

    public function test_is_ok_when_both_limits_are_unlimited(): void
    {
        config()->set('esign.cpanel.min_memory_bytes', 256 * 1024 * 1024);
        config()->set('esign.cpanel.min_execution_seconds', 60);
        $this->limit('memory_limit', '-1');
        $this->limit('max_execution_time', '0');

        $result = $this->app->make(ResourceLimitsProbe::class)->check();

        $this->assertSame(HealthStatus::Ok, $result->status);
    }

    public function test_fails_when_memory_limit_is_below_the_minimum(): void
    {
        // The limit is raised rather than lowered (see roomyMegabytes()), so the minimum is set
        // above it.
        $limitMegabytes = self::roomyMegabytes();
        config()->set('esign.cpanel.min_memory_bytes', ($limitMegabytes + 256) * 1024 * 1024);
        config()->set('esign.cpanel.min_execution_seconds', 60);
        $this->limit('memory_limit', $limitMegabytes.'M');
        $this->limit('max_execution_time', '120');

        $result = $this->app->make(ResourceLimitsProbe::class)->check();

        $this->assertSame(HealthStatus::Fail, $result->status);
    }

    public function test_fails_when_max_execution_time_is_below_the_minimum(): void
    {
        config()->set('esign.cpanel.min_memory_bytes', 64 * 1024 * 1024);
        config()->set('esign.cpanel.min_execution_seconds', 300);
        $this->limit('memory_limit', self::roomyMegabytes().'M');
        $this->limit('max_execution_time', '30');

        $result = $this->app->make(ResourceLimitsProbe::class)->check();

        $this->assertSame(HealthStatus::Fail, $result->status);
    }

    /**
     * A memory limit PHP will accept now. It refuses one below what the process already uses,
     * and a long suite run can be using hundreds of megabytes by the time these tests run.
     */
    private static function roomyMegabytes(): int
    {
        return max(512, intdiv(memory_get_usage(true), 1024 * 1024) * 2);
    }

    /** Set a limit and fail loudly if PHP refused it, rather than probing the old value. */
    private function limit(string $directive, string $value): void
    {
        $this->assertNotFalse(ini_set($directive, $value), "PHP refused {$directive}={$value}.");
    }
}
