<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Lifecycle;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;

/**
 * A notice nobody signed, to record against a contract, parsed.
 *
 * - `kind`: `termination`, `non_renewal_notice` or `notice` ({@see InstrumentKind::RECORDABLE}).
 * - `effective_date`: the day it takes effect. Required: a termination without one cannot end
 *   anything, and a non-renewal notice is placed against the term end it falls before.
 * - `given_date`: the day the notice was given — sent or received. Optional; today when left out.
 *   It places the notice in the history, as an executed date places an imported document.
 * - `reason`: why, in a sentence, for the people who read the history. Required.
 * - The document — the letter itself — is optional: the caller's bytes, or `document_id`, an
 *   upload received through the upload-first route (ImportedDocuments::issue()), never both.
 */
final readonly class NoticeRequest
{
    public const MAX_REASON_LENGTH = TermsRecorder::MAX_NOTE_LENGTH;

    private function __construct(
        public InstrumentKind $kind,
        public TermDate $effectiveOn,
        public ?TermDate $givenOn,
        public string $reason,
        public ?string $documentBytes,
        public ?string $fileName,
        public ?string $documentId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws InvalidContractChange keyed by the input's own field names.
     */
    public static function fromInput(array $input, ?string $documentBytes = null, ?string $fileName = null): self
    {
        $errors = [];

        $kind = InstrumentKind::tryFrom((string) self::text($input['kind'] ?? null));

        if ($kind === null || ! in_array($kind, InstrumentKind::RECORDABLE, true)) {
            $errors['kind'][] = 'Record a termination, non_renewal_notice or notice. Anything signed is imported or sent instead.';
        }

        $effective = TermDate::tryParse(self::text($input['effective_date'] ?? null));

        if ($effective === null) {
            $errors['effective_date'][] = 'Give the day the notice takes effect, written as YYYY-MM-DD.';
        }

        $givenText = self::text($input['given_date'] ?? null);
        $given = TermDate::tryParse($givenText);

        if ($givenText !== null && $given === null) {
            $errors['given_date'][] = 'given_date must be a date written as YYYY-MM-DD.';
        }

        $reason = self::text($input['reason'] ?? null);

        if ($reason === null) {
            $errors['reason'][] = 'Say why the notice was given; it is shown in the contract\'s history.';
        } elseif (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            $errors['reason'][] = 'The reason may be at most '.self::MAX_REASON_LENGTH.' characters.';
        }

        $documentId = self::text($input['document_id'] ?? null);

        if ($documentId !== null && $documentBytes !== null) {
            $errors['document'][] = 'Send the letter inline in document, or name an upload by document_id: one of the two.';
        }

        if ($errors !== [] || $kind === null || $effective === null || $reason === null) {
            throw new InvalidContractChange($errors);
        }

        $fileName = self::text($fileName);

        return new self($kind, $effective, $given, $reason, $documentBytes, $fileName === null ? null : mb_substr($fileName, 0, 255), $documentId);
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
