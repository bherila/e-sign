<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Evidence\Finalization\ExportStaging;
use Illuminate\Support\Facades\File;

/**
 * Give each test its own export working directory, so a test that checks an export leaves
 * nothing behind sees only its own files.
 *
 * Parallel test processes share the system temporary directory, so a before-and-after listing of
 * `/tmp/esign-export-*` also catches another process's export that happens to be in flight. That
 * made "nothing is left behind" fail on its own now and then. A private directory removes that
 * race without weakening the assertion.
 */
trait UsesPrivateExportDirectory
{
    private string $exportDirectory;

    protected function setUpUsesPrivateExportDirectory(): void
    {
        $this->exportDirectory = sys_get_temp_dir().'/esign-test-exports-'.bin2hex(random_bytes(8));
        mkdir($this->exportDirectory, 0700);

        config(['esign.finalization.export_working_directory' => $this->exportDirectory]);
        $this->assertSame($this->exportDirectory, ExportStaging::workingDirectory());
    }

    protected function tearDownUsesPrivateExportDirectory(): void
    {
        File::deleteDirectory($this->exportDirectory);
    }
}
