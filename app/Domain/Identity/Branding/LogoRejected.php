<?php

declare(strict_types=1);

namespace App\Domain\Identity\Branding;

use RuntimeException;

/** A logo upload that cannot be used, with a message the uploader can act on. */
final class LogoRejected extends RuntimeException {}
