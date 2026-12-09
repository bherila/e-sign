<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting\Console;

use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftRenderer;
use Illuminate\Console\Command;

/**
 * What drafting can render on this deployment, and why not when it cannot. Renders nothing.
 */
class DraftingEnginesCommand extends Command
{
    protected $signature = 'esign:drafting:engines';

    protected $description = 'Show whether drafting is on and which draft formats this deployment can render.';

    public function handle(DraftRenderer $renderer): int
    {
        $this->line('Drafting is '.($renderer->enabled() ? 'switched on' : 'switched off (ESIGN_DRAFTING_ENABLED)').'.');

        $this->table(
            ['Engine', 'Binary', 'Version'],
            array_map(
                static fn (string $name, array $engine): array => [
                    $name,
                    $engine['binary'] ?? '(not an absolute path)',
                    $engine['available'] ? (string) $engine['version'] : 'not installed',
                ],
                array_keys($renderer->engines()),
                $renderer->engines(),
            ),
        );

        $this->table(
            ['Format', 'Renders here'],
            array_map(
                static fn (DraftFormat $format): array => [$format->label(), $renderer->supports($format) ? 'yes' : 'no'],
                DraftFormat::cases(),
            ),
        );

        $this->line($renderer->confinesFiles()
            ? 'The renderer is confined by Landlock to its own install, the system libraries and its render directory.'
            : 'The renderer cannot be confined here (setpriv from util-linux 2.40+ and a kernel with Landlock are needed), so nothing is rendered.');

        $this->line($renderer->capsFileSize()
            ? 'File sizes written by an engine are capped by prlimit.'
            : 'prlimit is not configured: only the deadline bounds how much an engine can write.');

        return self::SUCCESS;
    }
}
