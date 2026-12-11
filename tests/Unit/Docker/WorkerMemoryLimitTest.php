<?php

declare(strict_types=1);

namespace Tests\Unit\Docker;

use PHPUnit\Framework\TestCase;

/**
 * The shipped Docker profile gives the worker role alone a 1280M PHP memory limit, and the web and
 * scheduler roles keep 512M (issue #297, docs/operations/capacity.md). The capacity harness's
 * `docker` profile measures the worker at the limit the image actually ships, so a change to one
 * without the other is a measurement of a deployment nobody runs.
 */
final class WorkerMemoryLimitTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    public function test_the_image_keeps_512m_for_every_role_but_the_worker(): void
    {
        $ini = (string) file_get_contents(self::ROOT.'/.docker/php/php.ini');

        $this->assertMatchesRegularExpression('/^memory_limit = 512M$/m', $ini);
    }

    public function test_the_worker_alone_runs_with_its_own_limit_defaulting_to_1280m(): void
    {
        $roles = $this->roles();

        $this->assertSame('1280M', $this->workerDefault(), 'The worker role no longer runs queue:work with -d memory_limit="${ESIGN_WORKER_MEMORY_LIMIT:-1280M}".');

        foreach (['web', 'scheduler', 'release', 'artisan'] as $role) {
            $this->assertArrayHasKey($role, $roles);
            $this->assertStringNotContainsString('memory_limit', $roles[$role], "The {$role} role must keep the image's 512M.");
        }
    }

    public function test_the_capacity_harness_measures_the_docker_worker_at_the_shipped_limit(): void
    {
        $script = (string) file_get_contents(self::ROOT.'/scripts/finalization-capacity.php');

        $this->assertSame(1, preg_match("/'docker' => \\[\\s*'memory_limit' => '([^']+)'/", $script, $match), 'The docker profile is no longer readable.');
        $this->assertSame($this->workerDefault(), $match[1]);
    }

    public function test_the_production_example_gives_the_worker_container_room_for_it(): void
    {
        $compose = (string) file_get_contents(self::ROOT.'/docker-compose.prod.example.yml');

        // The esign-worker service, up to the next service at the same indentation.
        $this->assertSame(1, preg_match('/^  esign-worker:\n(.*?)(?=^  \S)/ms', $compose, $worker), 'No esign-worker service.');
        $this->assertSame(1, preg_match('/^ {4}deploy:\n {6}resources:\n {8}limits:\n(?: {10}#.*\n)* {10}memory: (\d+)M$/m', $worker[1], $memory), 'esign-worker has no container memory limit.');

        // The PHP peak plus the document-read child process and /tmp: at least 1.5 GiB.
        $this->assertGreaterThanOrEqual(1536, (int) $memory[1]);
        $this->assertGreaterThan((int) $this->workerDefault(), (int) $memory[1]);
    }

    private function workerDefault(): ?string
    {
        $worker = $this->roles()['worker'] ?? '';

        return preg_match('/^\s*exec php -d memory_limit="\$\{ESIGN_WORKER_MEMORY_LIMIT:-([^}]+)\}" artisan queue:work /m', $worker, $match) === 1
            ? $match[1]
            : null;
    }

    /** @return array<string, string> each role's branch of the entrypoint's case statement */
    private function roles(): array
    {
        $entrypoint = (string) file_get_contents(self::ROOT.'/.docker/scripts/entrypoint.sh');
        preg_match_all('/^    ([a-z*]+)\)\n(.*?)^        ;;$/ms', $entrypoint, $matches, PREG_SET_ORDER);

        $roles = [];

        foreach ($matches as $match) {
            $roles[$match[1]] = $match[2];
        }

        return $roles;
    }
}
