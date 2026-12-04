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
