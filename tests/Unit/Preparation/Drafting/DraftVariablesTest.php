<?php

declare(strict_types=1);

namespace Tests\Unit\Preparation\Drafting;

use App\Domain\Preparation\Drafting\DraftEscaper;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftRenderFailed;
use App\Domain\Preparation\Drafting\DraftVariables;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DraftVariablesTest extends TestCase
{
    public function test_names_are_listed_once_in_order_of_first_use(): void
    {
        $this->assertSame(
            ['client', 'fee', 'start_date'],
            DraftVariables::names('{{client}} pays {{ fee }} from {{  start_date }} — {{ client }}'),
        );
    }

    public function test_only_a_bare_name_between_double_braces_is_a_placeholder(): void
    {
        $this->assertSame([], DraftVariables::names('\\textbf{{\\large x}} {{ Client }} {{ 9a }} {{ a-b }} {{}}'));
    }

    public function test_every_placeholder_is_filled_in_one_pass(): void
    {
        $out = DraftVariables::substitute(
            'Between {{ client }} and {{ vendor }}; {{client}} again.',
            DraftFormat::Latex,
            ['client' => '{{ vendor }}', 'vendor' => 'Acme'],
            100,
        );

        $this->assertSame('Between \\{\\{ vendor \\}\\} and Acme; \\{\\{ vendor \\}\\} again.', $out);
    }

    public function test_a_missing_value_is_refused_by_name(): void
    {
        try {
            DraftVariables::substitute('{{ a }} {{ b }} {{ c }}', DraftFormat::Markdown, ['b' => 'x'], 100);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::VARIABLES_MISSING, $e->reason);
            $this->assertSame(['variables' => ['a', 'c']], $e->details);
            $this->assertStringContainsString('{{ a }} and {{ c }}', $e->getMessage());
        }
    }

    public function test_a_value_the_draft_does_not_use_is_refused_by_name(): void
    {
        try {
            DraftVariables::substitute('{{ a }}', DraftFormat::Markdown, ['a' => 'x', 'clinet' => 'y'], 100);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::VARIABLES_UNKNOWN, $e->reason);
            $this->assertSame(['variables' => ['clinet']], $e->details);
        }
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function badValues(): array
    {
        return [
            'empty' => ['', 'is empty'],
            'blank' => [" \n ", 'is empty'],
            'too long' => [str_repeat('x', 11), 'longer than 10 bytes'],
            'NUL' => ["a\0b", 'control character'],
            'escape' => ["a\x1Bb", 'control character'],
            'not UTF-8' => ["\xC3\x28", 'not valid UTF-8'],
            'not text' => [12, 'must be text'],
        ];
    }

    #[DataProvider('badValues')]
    public function test_a_value_that_is_not_plain_text_is_refused(mixed $value, string $why): void
    {
        try {
            /** @phpstan-ignore argument.type */
            DraftVariables::substitute('{{ a }}', DraftFormat::Latex, ['a' => $value], 10);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::VALUE_INVALID, $e->reason);
            $this->assertStringContainsString($why, $e->getMessage());
        }
    }

    public function test_the_filled_in_size_is_bounded_before_it_is_built(): void
    {
        // 100 placeholders and a 64-byte value that escaping makes 1,024 bytes: about 100 KiB.
        $source = str_repeat('{{a}}', 100);

        try {
            DraftVariables::substitute($source, DraftFormat::Latex, ['a' => str_repeat('\\', 64)], 4096, 50_000);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::SOURCE_TOO_LARGE, $e->reason);
        }

        $this->assertSame(102_400, strlen(DraftVariables::substitute($source, DraftFormat::Latex, ['a' => str_repeat('\\', 64)], 4096, 102_400)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function metadataPlaceholders(): array
    {
        return [
            'at the top' => ["---\ntitle: {{ title }}\n---\n\nBody\n"],
            'closed with dots' => ["---\ntitle: x\nauthor: \"{{ title }}\"\n...\nBody\n"],
            'after a blank line' => ["Intro\n\n---\nsubtitle: {{ title }}\n---\n"],
            'CRLF' => ["---\r\ntitle: {{ title }}\r\n---\r\n"],
        ];
    }

    #[DataProvider('metadataPlaceholders')]
    public function test_a_placeholder_in_markdown_yaml_metadata_is_refused(string $source): void
    {
        try {
            DraftVariables::substitute($source, DraftFormat::Markdown, ['title' => 'Acme: Inc.'], 100);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::PLACEHOLDER_UNSUPPORTED, $e->reason);
            $this->assertSame(['variables' => ['title'], 'context' => 'yaml_metadata'], $e->details);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function markdownCodePlaceholders(): array
    {
        return [
            'backtick span' => ["Account `{{ account }}` is yours.\n"],
            'double backtick span' => ["See ``a ` {{account}} b``.\n"],
            'span across a line' => ["Use `the\n{{ account }}` value.\n"],
            'backtick fence' => ["Intro\n\n```text\n{{ account }}\n```\n"],
            'tilde fence, unclosed' => ["~~~~\nid: {{ account }}\n"],
            'indented block' => ["Intro\n\n    {{ account }}\n"],
            'tab-indented block' => ["\t{{ account }}\n"],
            'indented block after a code line' => ["Intro\n\n    one\n\n    {{ account }}\n"],
            'CRLF fence' => ["```\r\n{{ account }}\r\n```\r\n"],
        ];
    }

    #[DataProvider('markdownCodePlaceholders')]
    public function test_a_placeholder_in_markdown_code_is_refused(string $source): void
    {
        try {
            DraftVariables::substitute($source, DraftFormat::Markdown, ['account' => 'acme_01@example.test'], 100);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::PLACEHOLDER_UNSUPPORTED, $e->reason);
            $this->assertSame(['variables' => ['account'], 'context' => 'markdown_code'], $e->details);
            $this->assertStringContainsString('{{ account }}', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function markdownProsePlaceholders(): array
    {
        return [
            'beside a closed span' => ["`code` then {{ account }}\n", "`code` then acme\\_01\\@example\\.test\n"],
            'after a closed fence' => ["```\nx\n```\n\n{{ account }}\n", "```\nx\n```\n\nacme\\_01\\@example\\.test\n"],
            'unmatched backtick' => ["One ` tick, {{ account }}\n", "One ` tick, acme\\_01\\@example\\.test\n"],
            'spans do not cross paragraphs' => ["`open\n\n{{ account }}`\n", "`open\n\nacme\\_01\\@example\\.test`\n"],
            'escaped backtick' => ["\\`{{ account }}\\`\n", "\\`acme\\_01\\@example\\.test\\`\n"],
            'list continuation' => ["1. Item\n\n    {{ account }}\n", "1. Item\n\n    acme\\_01\\@example\\.test\n"],
            'indented line inside a paragraph' => ["Intro\n    {{ account }}\n", "Intro\n    acme\\_01\\@example\\.test\n"],
        ];
    }

    #[DataProvider('markdownProsePlaceholders')]
    public function test_a_placeholder_beside_markdown_code_is_text(string $source, string $expected): void
    {
        $this->assertSame($expected, DraftVariables::substitute($source, DraftFormat::Markdown, ['account' => 'acme_01@example.test'], 100));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function latexVerbatimPlaceholders(): array
    {
        return [
            'verb' => ['Id: \\verb|{{ account }}|'],
            'starred verb' => ['Id: \\verb*+{{account}}+'],
            'verbatim' => ["\\begin{verbatim}\n{{ account }}\n\\end{verbatim}"],
            'lstlisting' => ["\\begin{lstlisting}[language=sh]\nid={{ account }}\n\\end{lstlisting}"],
            'Verbatim, unclosed' => ["\\begin{Verbatim}\n{{ account }}"],
            'lstinline braces' => ['\\lstinline{{{ account }}}'],
            'lstinline delimiter' => ['\\lstinline[basicstyle=\\ttfamily]!{{ account }}!'],
            'url' => ['\\url{https://example.test/{{ account }}}'],
            'url delimiter' => ['\\url|https://example.test/{{ account }}|'],
            'href address' => ['\\href{mailto:{{ account }}}{write to us}'],
        ];
    }

    #[DataProvider('latexVerbatimPlaceholders')]
    public function test_a_placeholder_in_latex_verbatim_is_refused(string $source): void
    {
        try {
            DraftVariables::substitute($source, DraftFormat::Latex, ['account' => 'acme_01@example.test'], 100);
            $this->fail('Expected a refusal.');
        } catch (DraftRenderFailed $e) {
            $this->assertSame(DraftRenderFailed::PLACEHOLDER_UNSUPPORTED, $e->reason);
            $this->assertSame(['variables' => ['account'], 'context' => 'latex_verbatim'], $e->details);
        }
    }

    public function test_latex_text_beside_verbatim_and_the_href_label_are_substituted(): void
    {
        $this->assertSame(
            '\\verb|x| \\href{mailto:a@example.test}{acme\\_01@example.test} \\texttt{acme\\_01@example.test}',
            DraftVariables::substitute(
                '\\verb|x| \\href{mailto:a@example.test}{{{ account }}} \\texttt{{{ account }}}',
                DraftFormat::Latex,
                ['account' => 'acme_01@example.test'],
                100,
            ),
        );
    }

    public function test_horizontal_rules_and_latex_are_not_metadata(): void
    {
        $this->assertSame(
            "Intro\n\n---\n\nAcme\\: Inc\\.\n\n---\n",
            DraftVariables::substitute("Intro\n\n---\n\n{{ title }}\n\n---\n", DraftFormat::Markdown, ['title' => 'Acme: Inc.'], 100),
        );
        $this->assertSame(
            "---\ntitle: Fixed\n---\n\n# Acme\\: Inc\\.\n",
            DraftVariables::substitute("---\ntitle: Fixed\n---\n\n# {{ title }}\n", DraftFormat::Markdown, ['title' => 'Acme: Inc.'], 100),
        );
        $this->assertSame(
            "---\nAcme: Inc.\n---\n",
            DraftVariables::substitute("---\n{{ title }}\n---\n", DraftFormat::Latex, ['title' => 'Acme: Inc.'], 100),
        );
    }

    public function test_latex_specials_become_text_and_nothing_is_escaped_twice(): void
    {
        $this->assertSame(
            '\\textbackslash{}input\\{/etc/passwd\\} 100\\% \\$5 \\& \\#1 a\\_b \\textasciitilde{}\\textasciicircum{} \\textless{}\\textgreater{}\\textbar{}',
            DraftEscaper::escape(DraftFormat::Latex, '\\input{/etc/passwd} 100% $5 & #1 a_b ~^ <>|'),
        );
    }

    public function test_a_line_break_in_a_value_stays_a_line_break(): void
    {
        $this->assertSame('1 Main St\\newline{}Springfield', DraftEscaper::escape(DraftFormat::Latex, "1 Main St\r\nSpringfield"));
        $this->assertSame("1 Main St\\\nSpringfield", DraftEscaper::escape(DraftFormat::Markdown, "1 Main St\nSpringfield"));
    }

    public function test_markdown_punctuation_is_escaped_so_a_value_cannot_become_markup(): void
    {
        $this->assertSame(
            '\\[click\\]\\(https\\:\\/\\/x\\.test\\) \\*bold\\* \\# \\<b\\> \\`code\\` \\\\ Acme\\, Inc\\.',
            DraftEscaper::escape(DraftFormat::Markdown, '[click](https://x.test) *bold* # <b> `code` \\ Acme, Inc.'),
        );
    }

    public function test_leading_spaces_in_markdown_cannot_open_a_code_block(): void
    {
        $this->assertSame("\u{00A0}\u{00A0}\u{00A0}\u{00A0}indented", DraftEscaper::escape(DraftFormat::Markdown, '    indented'));
    }
}
