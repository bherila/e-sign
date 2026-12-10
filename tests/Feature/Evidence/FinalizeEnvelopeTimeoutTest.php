<?php

declare(strict_types=1);

namespace Tests\Feature\Evidence;

use App\Domain\Evidence\Finalization\Jobs\FinalizeEnvelope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The finalization job carries its own timeout (issue #280, docs/operations/capacity.md).
 *
 * `esign:queue:work-bounded` starts `queue:work` without `--timeout`, so a job that names none
 * gets the framework default of 60 seconds wherever pcntl is loaded. A finalization at the
 * admitted ceilings can need most of that on a fast host, and a job killed at its timeout is
 * re-dispatched by the resume sweep into the same timeout. The timeout therefore travels with
 * the job, in the payload every worker reads it from.
 */
class FinalizeEnvelopeTimeoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_queued_payload_names_the_job_timeout_so_no_worker_default_applies(): void
    {
        config(['queue.default' => 'database']);

        FinalizeEnvelope::dispatch('env_synthetic_timeout');

        $payload = json_decode((string) DB::table('jobs')->value('payload'), true, 32, JSON_THROW_ON_ERROR);

        // The Docker worker's own --timeout (.docker/scripts/entrypoint.sh), now on every profile.
        $this->assertSame(600, $payload['timeout']);
    }

    public function test_the_bounded_workers_lease_outlasts_its_time_budget_plus_the_job_timeout(): void
    {
        $timeout = (new FinalizeEnvelope('env_synthetic_timeout'))->timeout;

        // config/esign.php: lease_ttl MUST exceed max_time plus the longest job's own timeout, or a
        // later cron tick declares a worker still sealing abandoned and starts a second one.
        $this->assertGreaterThan(
            (int) config('esign.queue.max_time') + $timeout,
            (int) config('esign.queue.lease_ttl'),
        );
    }
}
