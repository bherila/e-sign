<?php

declare(strict_types=1);

namespace Tests\Unit\Evidence;

use App\Domain\Evidence\Finalization\CompletionReport;
use App\Domain\Evidence\Finalization\FinalizationInput;
use App\Domain\Evidence\Sealing\AssuranceLevel;
use PHPUnit\Framework\TestCase;

/**
 * The completion report names who sent the agreement, as the workspace presents itself, and
 * carries its support line. Neither is a claim the service makes, and neither moves the seal
 * language: the seal is still the service's own.
 */
final class CompletionReportBrandingTest extends TestCase
{
    public function test_the_sender_and_support_line_are_named(): void
    {
        $text = $this->reportText('Synthetic Legal', "Questions? Contact legal@example.test\nWeekdays only.");

        $this->assertStringContainsString('Sent by           Synthetic Legal', $text);
        $this->assertStringContainsString("Contact\nQuestions? Contact legal@example.test\nWeekdays only.", $text);
        $this->assertStringContainsString('under its own organizational certificate', $text);
    }

    public function test_without_a_brand_the_report_is_unchanged(): void
    {
        $text = $this->reportText(null, null);

        $this->assertStringNotContainsString('Sent by', $text);
        $this->assertStringNotContainsString("\nContact\n", $text);
    }

    public function test_a_control_character_cannot_add_a_line(): void
    {
        $text = $this->reportText("Synthetic\rLegal", null);

        $this->assertStringContainsString('Sent by           Synthetic Legal', $text);
    }

    private function reportText(?string $brandName, ?string $supportText): string
    {
        $input = new FinalizationInput(
            envelopePublicId: '01JSYNTHETICENVELOPE000000',
            workspacePublicId: '01JSYNTHETICWORKSPACE00000',
            envelopeTitle: 'Synthetic agreement',
            documentRevisionId: 1,
            documentRevisionPublicId: '01JSYNTHETICREVISION000000',
            documentSha256: str_repeat('a', 64),
            fieldSchemaSha256: str_repeat('b', 64),
            materialValuesSha256: str_repeat('c', 64),
            consentPolicyVersion: 'synthetic-v1',
            assuranceLevel: AssuranceLevel::PadesBB,
            valueDigests: [],
            values: [],
            attestations: [[
                'recipient' => '01JSYNTHETICRECIPIENT00000',
                'schema_recipient_id' => 'buyer',
                'name' => 'Dana Buyer',
                'email' => 'dana@buyer.example.test',
                'order_index' => 0,
                'signed_at' => '2026-11-08T00:00:00Z',
                'attestation' => '01JSYNTHETICATTESTATION000',
                'attestation_sha256' => str_repeat('d', 64),
                'prev_attestation_sha256' => null,
                'accepted_at' => '2026-11-08T00:00:00Z',
                'verification_method' => 'email_link',
                'otp_challenge' => null,
                'document_sha256' => str_repeat('a', 64),
                'field_schema_sha256' => str_repeat('b', 64),
                'material_values_sha256' => str_repeat('c', 64),
                'consent_policy_version' => 'synthetic-v1',
                'session_ref_sha256' => str_repeat('e', 64),
            ]],
            capturedAt: '2026-11-08T00:00:00Z',
            brandName: $brandName,
            brandSupportText: $supportText,
        );

        $report = CompletionReport::build($input, 'synthetic-key', str_repeat('f', 64));

        return implode("\n", array_column($report->lines, 'text'));
    }
}
