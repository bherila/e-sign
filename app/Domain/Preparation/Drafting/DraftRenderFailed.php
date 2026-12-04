<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

use RuntimeException;

/**
 * A draft was not rendered. Nothing is produced in part: there is no PDF unless every step
 * succeeded.
 *
 * `reason` is a stable token for a page or an API to branch on; the message is a sentence for
 * a person. `details` carries what the person needs to fix it: the variable names, or the
 * engine's own first errors.
 */
final class DraftRenderFailed extends RuntimeException
{
    /** The source names a variable no value was given for. */
    public const VARIABLES_MISSING = 'variables_missing';

    /** A value was given for a variable the source does not name: a typo, most likely. */
    public const VARIABLES_UNKNOWN = 'variables_unknown';

    /** A value is too long, or holds a control character. */
    public const VALUE_INVALID = 'value_invalid';

    /** A placeholder is somewhere its value cannot be escaped exactly (Markdown YAML metadata). */
    public const PLACEHOLDER_UNSUPPORTED = 'placeholder_unsupported';

    /** The source is larger than `esign.drafting.max_source_bytes`, or would be once filled in. */
    public const SOURCE_TOO_LARGE = 'source_too_large';

    /** The engine for this format is not installed, or drafting is switched off. */
    public const ENGINE_UNAVAILABLE = 'engine_unavailable';

    /** The engine ran and reported an error in the source. */
    public const RENDER_FAILED = 'render_failed';

    /** The engine ran past `esign.drafting.timeout_seconds` and was stopped. */
    public const TIMED_OUT = 'timed_out';

    /** The engine produced more than `esign.drafting.max_output_bytes`, or nothing PDF-shaped. */
    public const OUTPUT_INVALID = 'output_invalid';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(string $message, public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $names
     */
    public static function missing(array $names): self
    {
        return new self(
            'No value was given for '.self::list($names).'. Give every variable the draft uses a value.',
            self::VARIABLES_MISSING,
            ['variables' => $names],
        );
    }

    /**
     * @param  list<string>  $names
     */
    public static function unknown(array $names): self
    {
        return new self(
            'The draft does not use '.self::list($names).'. Check the spelling, or remove the value.',
            self::VARIABLES_UNKNOWN,
            ['variables' => $names],
        );
    }

    public static function invalidValue(string $name, string $why): self
    {
        return new self('The value for '.$name.' '.$why.'.', self::VALUE_INVALID, ['variable' => $name]);
    }

    /**
     * @param  list<string>  $names
     */
    private static function list(array $names): string
    {
        $quoted = array_map(static fn (string $n): string => '{{ '.$n.' }}', $names);

        return count($quoted) === 1 ? $quoted[0] : implode(', ', array_slice($quoted, 0, -1)).' and '.end($quoted);
    }
}
