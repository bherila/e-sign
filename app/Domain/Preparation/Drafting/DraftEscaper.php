<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

/**
 * Makes a substituted value literal text in the draft's language.
 *
 * A value is data, never markup: whoever fills in "Client name" must not be able to start a
 * LaTeX command, open a Markdown link, or end the paragraph the author put the placeholder
 * in. Each format escapes every character that means something to it, in one pass, so an
 * escape is never itself escaped again. A line break in a value is kept as a line break.
 */
final class DraftEscaper
{
    /**
     * TeX's ten special characters, plus the three that the default OT1 font encoding prints
     * as something else (`<`, `>`, `|`). The `{}` after a control word ends it, so a letter
     * following the value is not read into the command's name.
     */
    private const LATEX = [
        '\\' => '\\textbackslash{}',
        '{' => '\\{',
        '}' => '\\}',
        '$' => '\\$',
        '&' => '\\&',
        '#' => '\\#',
        '_' => '\\_',
        '%' => '\\%',
        '~' => '\\textasciitilde{}',
        '^' => '\\textasciicircum{}',
        '<' => '\\textless{}',
        '>' => '\\textgreater{}',
        '|' => '\\textbar{}',
        "\n" => '\\newline{}',
    ];

    public static function escape(DraftFormat $format, string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);

        return match ($format) {
            DraftFormat::Latex => strtr($value, self::LATEX),
            DraftFormat::Markdown => self::markdown($value),
        };
    }

    /**
     * Pandoc's Markdown lets a backslash escape any ASCII punctuation (`all_symbols_escapable`),
     * so every one is escaped: that covers emphasis, links, headings and lists at the start of
     * a line, tables, and anything a later Pandoc release makes meaningful. A backslash before a
     * newline is a hard line break (`escaped_line_breaks`). Leading spaces are kept as
     * non-breaking ones, so an indented value cannot become a code block.
     */
    private static function markdown(string $value): string
    {
        $escaped = (string) preg_replace('/([!-\/:-@\[-`{-~])/', '\\\\$1', $value);
        $lines = explode("\n", $escaped);
        $lines = array_map(static fn (string $line): string => (string) preg_replace_callback(
            '/^[ \t]+/',
            static fn (array $m): string => str_repeat("\u{00A0}", strlen($m[0])),
            $line,
        ), $lines);

        return implode("\\\n", $lines);
    }
}
