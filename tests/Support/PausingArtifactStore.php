<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Evidence\Finalization\Artifacts\ArtifactStorageKey;
use App\Domain\Evidence\Finalization\Artifacts\ArtifactStore;
use Closure;
use Fiber;

/**
 * The real {@see ArtifactStore}, interrupted the first time anything asks about an object.
 *
 * A purge touches the store only once it has decided to destroy, so this is the moment
 * "destruction has begun": inside a Fiber the call suspends there and the test acts while the
 * purger waits. `$instead`, when given, runs in place of the suspension, which is how a test
 * makes the purge fail at that point (a crash between the decision and the deletes).
 */
final class PausingArtifactStore implements ArtifactStore
{
    private bool $interrupted = false;

    /**
     * @param  Closure(): void|null  $instead
     */
    public function __construct(
        private readonly ArtifactStore $inner,
        private readonly ?Closure $instead = null,
    ) {}

    public function putVerified(string $disk, ArtifactStorageKey $key, string $bytes, string $sha256): void
    {
        $this->inner->putVerified($disk, $key, $bytes, $sha256);
    }

    public function move(string $disk, string $from, string $to): void
    {
        $this->inner->move($disk, $from, $to);
    }

    public function digestOf(string $disk, string $path): string
    {
        return $this->inner->digestOf($disk, $path);
    }

    public function exists(string $disk, string $path): bool
    {
        $this->interrupt();

        return $this->inner->exists($disk, $path);
    }

    public function get(string $disk, string $path): string
    {
        return $this->inner->get($disk, $path);
    }

    public function readStream(string $disk, string $path)
    {
        return $this->inner->readStream($disk, $path);
    }

    public function listWithTimestamps(string $disk, string $prefix): array
    {
        return $this->inner->listWithTimestamps($disk, $prefix);
    }

    public function delete(string $disk, string $path): void
    {
        $this->interrupt();

        $this->inner->delete($disk, $path);
    }

    private function interrupt(): void
    {
        if ($this->interrupted) {
            return;
        }

        $this->interrupted = true;

        if ($this->instead instanceof Closure) {
            ($this->instead)();

            return;
        }

        if (Fiber::getCurrent() !== null) {
            Fiber::suspend('store');
        }
    }
}
