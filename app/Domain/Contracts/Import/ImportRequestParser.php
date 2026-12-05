<?php

declare(strict_types=1);

namespace App\Domain\Contracts\Import;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Enums\TermField;
use App\Domain\Contracts\Terms\TermDate;
use App\Domain\Contracts\Terms\TermsRecorder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Turns an untrusted import request — the API's JSON body, a manifest line, the web form — into
 * an {@see ImportRequest}, or refuses it with every problem keyed by field.
 *
 * One set of rules for all three, so a line in a manifest is refused for exactly the reasons the
 * same request would be refused on its own. The Form Requests reuse {@see rules()}; what a rule
 * table cannot say (a date that is not a real date, a digest of the wrong length for its
 * algorithm, `restates` on anything but an amendment) is checked here.
 */
final class ImportRequestParser
{
    /** The digests a source system may give, by the name `hash()` knows them by. */
    public const HASH_ALGORITHMS = ['md5', 'sha1', 'sha224', 'sha256', 'sha384', 'sha512', 'sha3-256', 'sha3-512'];

    /** A PDF sent as base64 in a JSON body: at most 4.5 MB once decoded. Larger ones go upload-first. */
    public const MAX_INLINE_BYTES = 4_718_592;

    public const MAX_COUNTERPARTIES = 50;

    /**
     * The validation rules, for a Form Request and for a manifest line alike.
     *
     * @param  bool  $allowInline  False for a manifest line, which names only uploaded documents.
     * @return array<string, mixed>
     */
    public static function rules(bool $allowInline = true): array
    {
        $rules = [
            'kind' => ['required', 'string', Rule::in(array_map(static fn (InstrumentKind $kind): string => $kind->value, InstrumentKind::cases()))],
            'restates' => ['sometimes', 'nullable', 'boolean'],
            'executed_date' => ['required', 'string', 'max:10'],
            'effective_date' => ['sometimes', 'nullable', 'string', 'max:10'],
            'contract_id' => ['sometimes', 'nullable', 'string', 'ulid'],
            'contract_reference' => ['sometimes', 'nullable', 'string', 'max:191'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'counterparties' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_COUNTERPARTIES],
            'counterparties.*' => ['array'],
            'counterparties.*.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'counterparties.*.email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'document_id' => ['sometimes', 'nullable', 'string', 'ulid'],
            'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'source_system' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9._:\/@ -]*$/D'],
            'source_id' => ['required', 'string', 'max:191', 'not_regex:/[\x00-\x1F\x7F]/'],
            'source_hash' => ['sometimes', 'nullable', 'string', 'max:128', 'regex:/^[0-9A-Fa-f]+$/D'],
            'source_hash_algorithm' => ['nullable', 'required_with:source_hash', 'string', Rule::in(self::HASH_ALGORITHMS)],
            'terms' => ['sometimes', 'nullable', 'array', 'max:16'],
            'note' => ['sometimes', 'nullable', 'string', 'max:'.TermsRecorder::MAX_NOTE_LENGTH],
        ];

        if ($allowInline) {
            $rules['document'] = ['sometimes', 'nullable', 'string'];
        } else {
            $rules['document'] = ['prohibited'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'source_system.regex' => 'source_system is a short name such as legacy-dms: letters, digits, and . _ : / @ - or spaces, starting with a letter or digit.',
            'source_hash.regex' => 'source_hash is the hex digest the source system gave.',
            'document.prohibited' => 'A manifest line names an uploaded document by document_id; inline documents are not accepted here.',
        ];
    }

    /**
     * Validate and normalise untrusted input.
     *
     * `$file` is a document that arrived beside the input rather than in it — the contracts page's
     * multipart upload — and takes the place of `document` and `document_id`, which must then be
     * absent. Its size is the store's to refuse, not the inline limit's.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws InvalidImport
     */
    public static function parse(array $input, bool $allowInline = true, ?string $file = null): ImportRequest
    {
        $validator = Validator::make($input, self::rules($allowInline), self::messages());

        if ($validator->fails()) {
            /** @var array<string, list<string>> $errors */
            $errors = $validator->errors()->toArray();

            throw new InvalidImport($errors);
        }

        return self::fromValidated($validator->validated(), $file);
    }

    /**
     * Build the request from input the rules have already passed.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws InvalidImport
     */
    public static function fromValidated(array $data, ?string $file = null): ImportRequest
    {
        $errors = [];
        $kind = InstrumentKind::from((string) $data['kind']);
        $restates = (bool) filter_var($data['restates'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($restates && $kind !== InstrumentKind::Amendment) {
            $errors['restates'][] = 'Only an amendment can restate the earlier terms.';
        }

        $executed = TermDate::tryParse(self::text($data['executed_date'] ?? null));

        if ($executed === null) {
            $errors['executed_date'][] = 'executed_date must be a date written as YYYY-MM-DD.';
        }

        $effectiveText = self::text($data['effective_date'] ?? null);
        $effective = $effectiveText === null ? null : TermDate::tryParse($effectiveText);

        if ($effectiveText !== null && $effective === null) {
            $errors['effective_date'][] = 'effective_date must be a date written as YYYY-MM-DD.';
        }

        $contractId = self::text($data['contract_id'] ?? null);
        $reference = self::text($data['contract_reference'] ?? null);

        if ($contractId !== null && $reference !== null) {
            $errors['contract_id'][] = 'Name the contract by contract_id or by contract_reference, not both.';
        }

        if ($kind !== InstrumentKind::Original && $contractId === null && $reference === null) {
            $errors['contract_id'][] = sprintf(
                'A %s belongs to a contract: name it by contract_id or contract_reference.',
                mb_strtolower($kind->label()),
            );
        }

        $counterparties = [];

        foreach (array_values(is_array($data['counterparties'] ?? null) ? $data['counterparties'] : []) as $index => $party) {
            $name = self::text(is_array($party) ? ($party['name'] ?? null) : null);
            $email = self::text(is_array($party) ? ($party['email'] ?? null) : null);

            if ($name === null && $email === null) {
                $errors['counterparties.'.$index][] = 'A counterparty needs a name or an email address.';

                continue;
            }

            $counterparties[] = ['name' => $name, 'email' => $email === null ? null : mb_strtolower($email)];
        }

        $inline = self::text($data['document'] ?? null);
        $documentId = self::text($data['document_id'] ?? null);
        $bytes = null;

        if ($file !== null) {
            if ($inline !== null || $documentId !== null) {
                $errors['document'][] = 'The document was uploaded as a file; do not also send document or document_id.';
            } elseif ($file === '') {
                $errors['document'][] = 'The uploaded file is empty.';
            } else {
                $bytes = $file;
            }
        } elseif (($inline === null) === ($documentId === null)) {
            $errors['document'][] = 'Send the PDF as base64 in document, or name an upload by document_id: exactly one of the two.';
        } elseif ($inline !== null) {
            try {
                $bytes = self::decode($inline);
            } catch (InvalidArgumentException $invalid) {
                $errors['document'][] = $invalid->getMessage();
            }
        }

        $hash = self::text($data['source_hash'] ?? null);
        $algorithm = self::text($data['source_hash_algorithm'] ?? null);

        if ($hash !== null && $algorithm !== null && strlen($hash) !== strlen(hash($algorithm, ''))) {
            $errors['source_hash'][] = sprintf('A %s digest is %d hex characters; this one has %d.', $algorithm, strlen(hash($algorithm, '')), strlen($hash));
        }

        $terms = [];

        foreach (is_array($data['terms'] ?? null) ? $data['terms'] : [] as $name => $value) {
            $field = TermField::tryFrom((string) $name);

            if ($field === null) {
                $errors['terms.'.$name][] = 'Unknown term. Use one of '.implode(', ', TermField::values()).'.';

                continue;
            }

            if (! $field->allowedOn($kind)) {
                $errors['terms.'.$field->value][] = $field->label().' can only be set on a termination.';

                continue;
            }

            try {
                $terms[$field->value] = $field->normalise($value);
            } catch (InvalidArgumentException $invalid) {
                $errors['terms.'.$field->value][] = $invalid->getMessage();
            }
        }

        if ($errors !== [] || $executed === null) {
            throw new InvalidImport($errors);
        }

        $note = self::text($data['note'] ?? null);

        return new ImportRequest(
            kind: $kind,
            restates: $restates,
            executedOn: $executed,
            effectiveOn: $effective,
            contractId: $contractId,
            contractReference: $reference,
            title: self::text($data['title'] ?? null),
            counterparties: $counterparties,
            inlineBytes: $bytes,
            documentId: $documentId,
            fileName: self::text($data['file_name'] ?? null),
            sourceSystem: (string) self::text($data['source_system'] ?? null),
            sourceId: (string) self::text($data['source_id'] ?? null),
            sourceHash: $hash === null ? null : strtolower($hash),
            sourceHashAlgorithm: $hash === null ? null : $algorithm,
            terms: $terms,
            note: $note === null ? null : mb_substr($note, 0, TermsRecorder::MAX_NOTE_LENGTH),
        );
    }

    /**
     * A base64 PDF from a JSON body. A data URL prefix is tolerated; anything that does not decode,
     * or decodes to more than {@see MAX_INLINE_BYTES}, is refused.
     *
     * @throws InvalidArgumentException
     */
    public static function decode(string $base64): string
    {
        $payload = preg_replace('#^data:application/pdf;base64,#i', '', trim($base64)) ?? $base64;
        $bytes = base64_decode(strtr($payload, '-_', '+/'), true);

        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('document is not valid base64.');
        }

        if (strlen($bytes) > self::MAX_INLINE_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'The inline document decodes to %d bytes, over the %d-byte limit for a document sent in a JSON body. '
                .'Upload it first: POST /contracts/import/uploads, PUT the bytes to the upload_url it returns, then name it by document_id.',
                strlen($bytes),
                self::MAX_INLINE_BYTES,
            ));
        }

        return $bytes;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
