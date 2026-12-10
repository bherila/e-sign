<?php

declare(strict_types=1);

namespace Tests\Unit\Docker;

use PHPUnit\Framework\TestCase;

/**
 * Every input the production Dockerfile fetches is pinned (issue #37).
 *
 * A tag such as `php:8.5-fpm` is re-pointed upstream without notice, so two builds of one commit
 * can start from different bytes. A `tag@sha256:…` reference cannot. A stage that builds on an
 * earlier stage (`FROM base`) names no registry image and needs no pin.
 *
 * The same holds for the apt layer: deb.debian.org serves whatever is current, so the layer reads
 * one dated snapshot.debian.org timestamp instead.
 */
final class BaseImagePinTest extends TestCase
{
    public function test_every_external_base_image_is_pinned_by_digest(): void
    {
        $dockerfile = (string) file_get_contents(__DIR__.'/../../../.docker/Dockerfile');
        preg_match_all('/^FROM(?:\s+--platform=\S+)?\s+(\S+)(?:\s+AS\s+(\S+))?/mi', $dockerfile, $matches, PREG_SET_ORDER);

        $stages = [];
        $unpinned = [];
        $external = 0;

        foreach ($matches as $match) {
            $image = $match[1];

            if (! in_array($image, $stages, true)) {
                $external++;

                if (preg_match('/^[^@\s]+:[^@\s]+@sha256:[0-9a-f]{64}$/D', $image) !== 1) {
                    $unpinned[] = $image;
                }
            }

            if (isset($match[2])) {
                $stages[] = $match[2];
            }
        }

        $this->assertGreaterThan(0, $external, 'No external base image found; the pattern no longer reads the Dockerfile.');
        $this->assertSame([], $unpinned, 'Pin these as tag@sha256:<index digest> (scripts/refresh-base-image-digests.sh).');
    }

    /**
     * The Compose files pin their third-party images the same way, so the example stacks start
     * from the same bytes the Dockerfile does. `${ESIGN_IMAGE}` is the operator's own digest
     * (docker-compose.prod.example.yml) or the image CI just built, so a substituted reference is
     * left to whoever sets it.
     */
    public function test_every_compose_image_is_pinned_by_digest(): void
    {
        $files = [
            'docker-compose.yml',
            'docker-compose.prod.example.yml',
            'tests/EndToEnd/compose/docker-compose.yml',
        ];

        $images = 0;
        $unpinned = [];

        foreach ($files as $file) {
            $compose = file_get_contents(__DIR__.'/../../../'.$file);
            $this->assertIsString($compose, "{$file} is missing.");
            preg_match_all('/^\s*image:\s*["\']?([^"\'\s#]+)/m', $compose, $matches);

            foreach ($matches[1] as $image) {
                $images++;

                if (str_contains($image, '${')) {
                    continue;
                }

                if (preg_match('/^[^@\s]+:[^@\s]+@sha256:[0-9a-f]{64}$/D', $image) !== 1) {
                    $unpinned[] = "{$file}: {$image}";
                }
            }
        }

        $this->assertGreaterThan(0, $images, 'No image: line found; the pattern no longer reads the Compose files.');
        $this->assertSame([], $unpinned, 'Pin these as tag@sha256:<index digest> (scripts/refresh-base-image-digests.sh).');
    }

    public function test_the_apt_layer_installs_from_a_dated_debian_snapshot(): void
    {
        $dockerfile = (string) file_get_contents(__DIR__.'/../../../.docker/Dockerfile');

        $this->assertSame(
            1,
            preg_match_all('/^ARG DEBIAN_SNAPSHOT=(\d{8}T\d{6}Z)$/m', $dockerfile, $pins),
            'The base stage must declare exactly one ARG DEBIAN_SNAPSHOT=<YYYYMMDDTHHMMSSZ> (scripts/refresh-base-image-digests.sh).',
        );
        $snapshot = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $pins[1][0], new \DateTimeZone('UTC'));
        $this->assertNotFalse($snapshot, "DEBIAN_SNAPSHOT {$pins[1][0]} is not a timestamp.");

        foreach (['debian', 'debian-security'] as $archive) {
            $this->assertStringContainsString(
                "URIs: http://snapshot.debian.org/archive/{$archive}/\${DEBIAN_SNAPSHOT}",
                $dockerfile,
                "The {$archive} archive must be read from the pinned snapshot.",
            );
        }

        // A snapshot's Release files are past Valid-Until by design; without this apt refuses them.
        $this->assertStringContainsString('Acquire::Check-Valid-Until "false";', $dockerfile);
        $this->assertStringNotContainsString('deb.debian.org', $dockerfile, 'Nothing may read the moving Debian mirrors.');

        $sources = strpos($dockerfile, '> /etc/apt/sources.list.d/debian.sources');
        $update = strpos($dockerfile, 'apt-get update');
        $this->assertNotFalse($sources, 'The Dockerfile no longer rewrites the Debian sources.');
        $this->assertNotFalse($update, 'No apt-get update found; the pattern no longer reads the Dockerfile.');
        $this->assertLessThan($update, $sources, 'The snapshot sources must be written before the first apt-get update.');
    }
}
