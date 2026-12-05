<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

/**
 * Placeholders in a draft and their substitution.
 *
 * A placeholder is `{{ name }}`, spaces optional, where `name` is a lowercase letter followed
 * by up to 63 lowercase letters, digits or underscores: the same vocabulary as a field's
 * `prefill.variable`. Anything else between double braces is left alone, so LaTeX's own
 * `{{...}}` keeps working unless what is inside happens to be a bare name; then it is a
 * placeholder, and a missing value says so rather than printing the name.
 *
 * Substitution fails closed. Every placeholder needs a value and every value needs a
 * placeholder, so a typo on either side is an error before anything is rendered, never a blank
 * in a signed document. It is one pass over the source: a value containing `{{ x }}` is escaped
 * text, not another placeholder. A placeholder somewhere its escaping would print wrongly, such
 * as code or YAML metadata, is refused by {@see DraftPlaceholderContexts}.
 */
final class DraftVariables
{
    public const NAME = '[a-z][a-z0-9_]{0,63}';

    private const PLACEHOLDER = '/\{\{\s*('.self::NAME.')\s*\}\}/';

    /**
     * Each variable the source names, once, in order of first use.
     *
     * @return list<string>
     */
    public static function names(string $source): array
    {
        preg_match_all(self::PLACEHOLDER, $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param  array<string, string>  $values
     *
     * @throws DraftRenderFailed
     */
    public static function substitute(string $source, DraftFormat $format, array $values, int $maxValueBytes, int $maxExpandedBytes = 1_048_576): string
    {
        $names = self::names($source);
        $missing = array_values(array_diff($names, array_keys($values)));

        if ($missing !== []) {
            throw DraftRenderFailed::missing($missing);
        }

        $unknown = array_values(array_diff(array_map('strval', array_keys($values)), $names));

        if ($unknown !== []) {
            throw DraftRenderFailed::unknown($unknown);
        }

        foreach ($values as $name => $value) {
            self::assertValue((string) $name, $value, $maxValueBytes);
        }

        DraftPlaceholderContexts::assertSubstitutable($format, $source);

        // Each value escaped once, and the filled-in size worked out before it is built: a short
        // source repeating one placeholder thousands of times, with a value that escaping
        // lengthens, would otherwise grow to gigabytes in this process before any limit on the
        // engine applied.
        $escaped = [];

        foreach ($names as $name) {
            $escaped[$name] = DraftEscaper::escape($format, $values[$name]);
        }

        preg_match_all(self::PLACEHOLDER, $source, $matches);
        $size = strlen($source);

        foreach ($matches[0] as $index => $placeholder) {
            $size += strlen($escaped[$matches[1][$index]]) - strlen($placeholder);
        }

        if ($size > $maxExpandedBytes) {
            throw new DraftRenderFailed(
                'With its values filled in, the draft would be longer than the '.$maxExpandedBytes.'-byte limit.',
                DraftRenderFailed::SOURCE_TOO_LARGE,
            );
        }

        return (string) preg_replace_callback(
            self::PLACEHOLDER,
            static fn (array $m): string => $escaped[$m[1]],
            $source,
        );
    }

    /**
     * @throws DraftRenderFailed
     */
    private static function assertValue(string $name, mixed $value, int $maxValueBytes): void
    {
        if (! is_string($value)) {
            throw DraftRenderFailed::invalidValue($name, 'must be text');
        }

        // Fail closed: a blank is what substitution exists to prevent.
        if (trim($value) === '') {
            throw DraftRenderFailed::invalidValue($name, 'is empty');
        }

        if (strlen($value) > $maxValueBytes) {
            throw DraftRenderFailed::invalidValue($name, 'is longer than '.$maxValueBytes.' bytes');
        }

        if (! mb_check_encoding($value, 'UTF-8')) {
            throw DraftRenderFailed::invalidValue($name, 'is not valid UTF-8');
        }

        // Line breaks and tabs are text; every other control character is not, and NUL in
        // particular ends a string somewhere downstream.
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw DraftRenderFailed::invalidValue($name, 'contains a control character');
        }
    }
}
