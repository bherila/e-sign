<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

/**
 * The programs a draft is rendered with, and only these.
 *
 * Each is one whose file access the sandbox can actually confine (docs/preparation/drafting.md,
 * "Engines"). pdfTeX opens every file through kpathsea, so `openin_any=p` and `openout_any=p`
 * keep it inside the render directory and the TeX trees, and `shell_escape=f` with
 * `-no-shell-escape` stops `\write18`. Pandoc runs with `--sandbox`, reads no file but its
 * input, and drives the same pdfTeX for its PDF.
 *
 * Left out on purpose:
 *
 * - LuaLaTeX: Lua's `io` and `os` libraries open files without kpathsea, so the paranoid
 *   setting does not confine them.
 * - XeLaTeX and Tectonic: not verified here. Each opens images and fonts through more than
 *   kpathsea, and an engine is added only once its confinement has been tested like pdfTeX's.
 */
enum DraftEngine: string
{
    case Pandoc = 'pandoc';
    case Pdflatex = 'pdflatex';

    /**
     * The binaries this engine runs: Pandoc's PDF is pdfTeX's.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::Pandoc => [self::Pandoc, self::Pdflatex],
            self::Pdflatex => [self::Pdflatex],
        };
    }

    /** The argument that makes the binary print its version, for the availability probe. */
    public function versionArgument(): string
    {
        return '--version';
    }
}
