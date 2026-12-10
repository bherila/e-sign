<?php

declare(strict_types=1);

namespace Tests\Support\Capacity;

use RuntimeException;

/**
 * Normal admission refused a capacity workload: intake rejected a document, or the envelope
 * factory rejected the set. A measured outcome, recorded as such, never a harness error.
 */
final class AdmissionRefused extends RuntimeException {}
