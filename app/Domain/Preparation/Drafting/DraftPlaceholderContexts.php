<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

/**
 * Where in a draft a placeholder may not go, because its escaped value would print wrongly.
 *
 * A value is escaped for the format's ordinary text. Some parts of a source are not ordinary
 * text, and there that escaping is either printed as written or means something else:
 *
 * - Markdown YAML metadata is YAML, a different language: `Acme: Inc.` escaped for Markdown is
 *   still a mapping in a plain scalar, and `\,` is an invalid escape in a quoted one.
 * - Markdown code (backtick spans, ``` or ~~~ fences, indented blocks) prints every character
 *   as written, so `a_b` escaped as `a\_b` shows its backslash.
 * - In LaTeX, `\verb`, `\lstinline`, the verbatim and listing environments, and the URL
 *   commands (`\url`, `\path`, `\nolinkurl`, the address of `\href`) do the same.
 *
 * No single escaping is right in all of them, so a placeholder there is refused before anything
 * is rendered, never printed wrongly in a document someone signs. Detection follows how Pandoc
 * and LaTeX read the source closely enough for drafts people write; where it is unsure it
 * leaves the placeholder alone, which costs a visible backslash in the preview, not a wrong
 * value read as markup.
 */
final class DraftPlaceholderContexts
{
    /** Stands in for a placeholder while the source is scanned: no brace or backtick in it. */
    private const MARK = "\x1A";

    public const YAML_METADATA = 'yaml_metadata';

    public const MARKDOWN_CODE = 'markdown_code';

    public const LATEX_VERBATIM = 'latex_verbatim';

    /**
     * @throws DraftRenderFailed
     */
    public static function assertSubstitutable(DraftFormat $format, string $source): void
    {
        $text = (string) preg_replace(
            '/\{\{\s*('.DraftVariables::NAME.')\s*\}\}/',
            self::MARK.'$1'.self::MARK,
            str_replace(["\r\n", "\r"], "\n", $source),
        );

        if ($format === DraftFormat::Markdown) {
            [$metadata, $text] = self::markdownMetadata($text);
            self::refuse(self::YAML_METADATA, $metadata);
            self::refuse(self::MARKDOWN_CODE, self::markdownCode($text));

            return;
        }

        self::refuse(self::LATEX_VERBATIM, self::latexVerbatim($text));
    }

    /**
     * The YAML blocks, and the text with them blanked out.
     *
     * A block is what Pandoc reads as one: `---` on a line of its own, at the very start or
     * after a blank line, with something other than a blank line next, up to a closing `---` or
     * `...`.
     *
     * @return array{list<string>, string}
     */
    private static function markdownMetadata(string $text): array
    {
        $blocks = [];
        $rest = (string) preg_replace_callback(
            '/(\A|\n[ \t]*\n)---[ \t]*\n(?![ \t]*\n)(.*?)\n(?:---|\.\.\.)[ \t]*(?=\n|\z)/s',
            static function (array $m) use (&$blocks): string {
                $blocks[] = $m[2];

                return $m[1]."\n";
            },
            $text,
        );

        return [$blocks, $rest];
    }

    /**
     * Fenced and indented code blocks, then the backtick spans in what is left.
     *
     * @return list<string>
     */
    private static function markdownCode(string $text): array
    {
        $code = [];
        $prose = [];
        $fence = null;
        $indented = false;
        $inList = false;
        $previousBlank = true;

        foreach (explode("\n", $text) as $line) {
            $blank = trim($line) === '';

            if ($fence !== null) {
                $code[] = $line;

                if (preg_match('/^[ \t]*('.preg_quote($fence[0], '/').'{'.strlen($fence).',})[ \t]*\z/', $line) === 1) {
                    $fence = null;
                }

                $prose[] = '';
                $previousBlank = true;

                continue;
            }

            if (preg_match('/^[ \t]*(`{3,}(?=[^`]*\z)|~{3,})/', $line, $open) === 1) {
                $fence = $open[1];
                $code[] = $line;
                $prose[] = '';
                $indented = false;
                $previousBlank = true;

                continue;
            }

            $isIndented = preg_match('/^(?: {4}| {0,3}\t)/', $line) === 1 && ! $blank;

            if ($isIndented && ! $inList && ($indented || $previousBlank)) {
                $indented = true;
                $code[] = $line;
                $prose[] = '';
                $previousBlank = false;

                continue;
            }

            if (! $blank) {
                $indented = false;

                if (self::isListItem($line)) {
                    $inList = true;
                } elseif ($previousBlank && preg_match('/^\S/', $line) === 1) {
                    // Unindented text after a blank line ends a list; without the blank line
                    // it is a lazy continuation of the item.
                    $inList = false;
                }
            }

            $prose[] = $line;
            $previousBlank = $blank;
        }

        // A backtick span ends at the next run of exactly as many backticks, within a paragraph.
        // An escaped backtick opens nothing.
        preg_match_all('/(?<![`\\\\])(`+)(?!`)((?:(?!\n[ \t]*\n).)*?)(?<!`)\1(?!`)/s', implode("\n", $prose), $spans);

        return [...$code, ...$spans[2]];
    }

    private static function isListItem(string $line): bool
    {
        return preg_match('/^ {0,3}(?:[-+*]|\(?(?:\d+|#|@\w*|[a-zA-Z]|[ivxlcdmIVXLCDM]+)[.)]|[:~])(?:[ \t]|$)/', $line) === 1;
    }

    /**
     * @return list<string>
     */
    private static function latexVerbatim(string $text): array
    {
        $patterns = [
            '/\\\\begin\s*\{((?:verbatim|Verbatim|BVerbatim|LVerbatim|lstlisting|minted)\*?)\}(.*?)(?:\\\\end\s*\{\1\}|\z)/s' => 2,
            '/\\\\verb\*?([^a-zA-Z\s*])(.*?)(?:\1|\n|\z)/' => 2,
            '/\\\\lstinline\s*(?:\[[^\]]*\])?\s*(?:\{([^}]*)\}|([^a-zA-Z\s{\[])(.*?)\2)/' => [1, 3],
            '/\\\\(?:url|path|nolinkurl|href)\s*\{([^{}]*)\}/' => 1,
            '/\\\\(?:url|path)\s*([^a-zA-Z\s{])(.*?)\1/' => 2,
        ];

        $found = [];

        foreach ($patterns as $pattern => $groups) {
            preg_match_all($pattern, $text, $matches);

            foreach ((array) $groups as $group) {
                array_push($found, ...array_filter($matches[$group]));
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $texts
     *
     * @throws DraftRenderFailed
     */
    private static function refuse(string $context, array $texts): void
    {
        preg_match_all('/'.self::MARK.'('.DraftVariables::NAME.')'.self::MARK.'/', implode("\n", $texts), $matches);
        $names = array_values(array_unique($matches[1]));

        if ($names === []) {
            return;
        }

        $list = '{{ '.implode(' }}, {{ ', $names).' }}';

        $message = match ($context) {
            self::YAML_METADATA => 'A variable cannot go in the YAML metadata between the --- lines at the top of a Markdown draft. '
                .'Move '.$list.' into the body, for example as a # heading.',
            self::MARKDOWN_CODE => 'A variable cannot go inside Markdown code (backticks, a ``` or ~~~ fence, or an indented block): '
                .'code is printed exactly as written, so the value would show escape characters. Move '.$list.' out of the code.',
            default => 'A variable cannot go inside \\verb, \\lstinline, a verbatim or listing environment, or a URL command '
                .'such as \\url or the address of \\href: their text is printed as written, so the value would show escape '
                .'characters. Move '.$list.' out of it.',
        };

        throw new DraftRenderFailed($message, DraftRenderFailed::PLACEHOLDER_UNSUPPORTED, [
            'variables' => $names,
            'context' => $context,
        ]);
    }
}
