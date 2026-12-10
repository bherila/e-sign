<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The deploy workflow's contract with the shared deploy action, targeting a dedicated account on
 * a plain Linux host (nginx, the account's own PHP-FPM pool, host-owned cron), and the host hooks
 * it runs.
 */
final class DeployWorkflowTest extends TestCase
{
    private const ACTION = 'bherila/shared-cpanel-deployment@2093f492aa232b61a305f7fd188192d1c5c6117b';

    private string $workflow;

    /** @var array<string, string> */
    private array $with;

    protected function setUp(): void
    {
        $this->workflow = (string) file_get_contents(self::root().'/.github/workflows/deploy.yml');
        $this->with = $this->deployInputs();
    }

    public function test_the_shared_action_is_pinned_to_a_full_commit(): void
    {
        self::assertStringContainsString('uses: '.self::ACTION.' # v2.8.0', $this->workflow);
    }

    public function test_it_deploys_atomically_with_workers_quiesced(): void
    {
        self::assertSame('atomic', $this->with['deployment-mode']);
        self::assertSame('stable-directory', $this->with['atomic-layout']);
        self::assertSame('storage', $this->with['persistent-paths']);
        self::assertSame('e-sign-laravel', $this->with['deploy-dir']);
        self::assertSame('maintenance', $this->with['failure-policy']);

        foreach (['quiesce-script', 'post-deploy-script', 'post-activate-script', 'verification-script'] as $hook) {
            $path = self::root().'/'.$this->with[$hook];
            self::assertFileExists($path);
            self::assertTrue(is_executable($path), $this->with[$hook].' is not executable');
        }
    }

    public function test_it_targets_a_plain_linux_host_without_cpanel_assumptions(): void
    {
        self::assertSame('linux', $this->with['host-profile']);
        // The action's default php-binary for linux is the system PHP; a cPanel path must not come
        // back through any input, cron line or hook.
        self::assertArrayNotHasKey('php-binary', $this->with);
        self::assertArrayNotHasKey('set-php-handler', $this->with);
        foreach (['.github/workflows/deploy.yml', 'scripts/deploy/quiesce.sh', 'scripts/deploy/verify-candidate.sh', 'scripts/deploy/verify-live.sh'] as $file) {
            $contents = (string) file_get_contents(self::root().'/'.$file);
            self::assertStringNotContainsString('/opt/cpanel', $contents, $file);
            self::assertStringNotContainsString('ea-php', $contents, $file);
        }
        // nginx serves <deploy-dir>/public directly; a cPanel-style webroot symlink would only
        // leave a stray link in the account home.
        self::assertArrayNotHasKey('webroot-symlink', $this->with);
        // The vhost executes only index.php, so the temporary probe file could never run.
        self::assertSame("'false'", $this->with['verify-web-php']);
        self::assertSame('${{ secrets.ESIGN_PRODUCTION_SSH_KEY }}', $this->with['ssh-private-key']);
        // A new site: nothing to convert from.
        self::assertSame('${{ vars.ATOMIC_INITIAL_LIVE_COMMIT }}', $this->with['initial-live-commit']);
        self::assertSame('${{ vars.DEPLOY_ENV_SOURCE }}', $this->with['env-source']);
    }

    public function test_health_checks_reach_the_host_over_loopback(): void
    {
        // The action's /up check and verify-live.sh's readiness request share one origin.
        self::assertSame('${{ env.ESIGN_ORIGIN_URL }}', $this->with['origin-url']);
        self::assertMatchesRegularExpression('/^      ESIGN_ORIGIN_URL: https:\/\/127\.0\.0\.1$/m', $this->workflow);
    }

    public function test_host_owned_cron_is_paused_through_its_gate_marker(): void
    {
        // The host's crontab calls a wrapper that does nothing unless the marker exists. Without
        // the gate, install-cron false would leave the scheduler and worker running through
        // quiescence and migration; with install-cron true they would run twice.
        self::assertSame("'false'", $this->with['install-cron']);
        self::assertSame('.config/esign/cron-enabled', $this->with['cron-gate-file']);
        foreach (['cron-lines', 'extra-cron-lines', 'scheduler-log', 'cron-memory-limit'] as $input) {
            self::assertArrayNotHasKey($input, $this->with, "$input has no effect with host-owned cron");
        }
    }

    public function test_the_environment_is_checked_before_migrating(): void
    {
        $keys = explode("\n", $this->with['required-env-keys']);

        foreach (['APP_KEY', 'DB_HOST', 'MAIL_MAILER', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET', 'ESIGN_SEAL_KEY_ID', 'ESIGN_SEAL_CERTIFICATE_PATH', 'ESIGN_SEAL_PRIVATE_KEY_PATH', 'ESIGN_HEALTH_TOKEN'] as $key) {
            self::assertContains($key, $keys);
        }
        // Every required key is one the application documents (some only as commented examples).
        $example = (string) file_get_contents(self::root().'/.env.example');
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^(# )?'.preg_quote($key, '/').'=/m', $example, "$key is not in .env.example");
        }
        self::assertSame(['APP_ENV=production', 'APP_DEBUG=false', 'DB_HOST=127.0.0.1'], explode("\n", $this->with['env-assert']));
        // Process isolation's PHP binary is the server's to set, not the repository's.
        self::assertStringNotContainsString('ESIGN_DOCUMENTS_ISOLATION_PHP_BINARY', $this->workflow);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hookTests(): iterable
    {
        yield 'web server ACLs' => ['grant-web-server-read-test.sh', 'grant-web-server-read.sh checks passed'];
        yield 'quiescence' => ['quiesce-test.sh', 'quiesce.sh checks passed'];
        yield 'live verification' => ['verify-live-test.sh', 'verify-live.sh checks passed'];
    }

    #[DataProvider('hookTests')]
    public function test_the_host_hooks_behave(string $script, string $passed): void
    {
        $process = new Process(['bash', self::root().'/tests/scripts/'.$script]);
        $process->setTimeout(60);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString($passed, $process->getOutput());
    }

    /**
     * The deploy step's `with:` inputs: scalars as written, block scalars joined by newlines.
     *
     * @return array<string, string>
     */
    private function deployInputs(): array
    {
        $lines = explode("\n", $this->workflow);
        $start = null;
        foreach ($lines as $index => $line) {
            if (str_contains($line, 'uses: '.self::ACTION)) {
                $start = $index;
                break;
            }
        }
        self::assertNotNull($start, 'The pinned shared action step was not found.');
        self::assertSame('        with:', $lines[$start + 1]);

        $inputs = [];
        $block = null;
        for ($index = $start + 2; $index < count($lines); $index++) {
            $line = $lines[$index];
            if ($block !== null && str_starts_with($line, '            ')) {
                $inputs[$block][] = trim($line);

                continue;
            }
            $block = null;
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }
            if (preg_match('/^          ([a-z-]+): ?(.*)$/', $line, $match) !== 1) {
                break;
            }
            if ($match[2] === '|') {
                $block = $match[1];
                $inputs[$block] = [];

                continue;
            }
            $inputs[$match[1]] = $match[2];
        }

        return array_map(static fn (string|array $value): string => is_array($value) ? implode("\n", $value) : $value, $inputs);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
