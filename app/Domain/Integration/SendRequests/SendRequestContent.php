<?php

declare(strict_types=1);

namespace App\Domain\Integration\SendRequests;

use App\Domain\Contracts\Lifecycle\EnvelopeContractLinks;
use App\Domain\Delivery\Events\EnvelopeAudience;
use App\Domain\Delivery\Mail\MailContext;
use App\Domain\Preparation\Documents\DocumentSetEntry;
use App\Domain\Preparation\Schema\FieldDefinition;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Signing\Envelopes\SignerButtons;
use App\Domain\Signing\Models\Envelope;
use App\Domain\Signing\Models\EnvelopeFieldValue;
use App\Domain\Signing\Models\EnvelopeRecipient;
use App\Domain\Signing\Sessions\OtpRequirement;
use App\Mail\InvitationMail;
use Illuminate\Support\Collection;

/**
 * What an agent asked to send, as one digest and as the page an approver reads (issue #252).
 *
 * {@see sha256()} pins a draft: its title, its documents (the set digest and each member), its
 * field schema digest, its recipients (who, which role, in which order), every value already
 * filled in, the contract it is sent against, and the settings a recipient meets (signing mode,
 * assurance level, how long it stays open, the one-time code, the decline and save-for-later
 * buttons), resolved the way a recipient meets them, inherited ones included. A request remembers the digest of the draft as it stood when the agent asked; any edit
 * to any of these afterwards gives a different digest, and the request no longer describes the
 * draft, so it is invalidated rather than approved.
 *
 * {@see describe()} is the same draft for a person to read before approving: the documents with
 * their page counts, the recipients in order with their roles and the fields each will fill (and
 * what is already filled in), and the invitation's subject and message. It carries the digest it
 * was rendered from, which the person's Approve sends back: an approval of a page that no longer
 * describes the draft is refused ({@see SendRequests::approve()}).
 *
 * The canonical form is JSON with sorted keys, so the digest does not depend on the order rows
 * happen to be read in, only on what they say.
 */
final readonly class SendRequestContent
{
    public const ENCODING = 'esign.send_request.v1';

    public function __construct(
        private EnvelopeContractLinks $links,
        private OtpRequirement $otp,
        private SignerButtons $buttons,
    ) {}

    /** The digest of the draft as it stands in the database now. */
    public function sha256(Envelope $envelope): string
    {
        return hash('sha256', json_encode(
            self::sorted($this->canonical($envelope)),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    /**
     * The approver's view of exactly what would be sent.
     *
     * @return array{
     *     sha256: string,
     *     title: string,
     *     documents: list<array{position: int, title: string, page_count: int, sha256: string, revision_id: int}>,
     *     recipients: list<array<string, mixed>>,
     *     invitations: list<array{designation: string, subject: string, message: string}>,
     *     settings: array<string, mixed>
     * }
     */
    public function describe(Envelope $envelope): array
    {
        $envelope = $this->fresh($envelope);
        $schema = $envelope->fieldSchema();
        $values = $this->values($envelope)->keyBy('schema_field_id');
        $senderName = EnvelopeAudience::senderName($envelope);

        $recipients = [];

        foreach ($this->recipients($envelope) as $recipient) {
            $recipients[] = [
                'id' => $recipient->public_id,
                'schema_recipient_id' => $recipient->schema_recipient_id,
                'name' => $recipient->name,
                'email' => $recipient->email,
                'designation' => $recipient->designation->value,
                'order_index' => $recipient->order_index,
                'fields' => array_map(static function (FieldDefinition $field) use ($values): array {
                    $value = $values->get($field->id);

                    return [
                        'id' => $field->id,
                        'label' => $field->label ?? $field->alias ?? $field->id,
                        'type' => $field->type->value,
                        'page' => $field->page,
                        'required' => $field->required,
                        'read_only' => $field->readOnly,
                        'value' => $value instanceof EnvelopeFieldValue ? self::display($value->value) : null,
                    ];
                }, $schema->fieldsFor($recipient->schema_recipient_id)),
            ];
        }

        $designations = array_values(array_unique(array_map(
            static fn (EnvelopeRecipient $recipient): string => $recipient->designation->value,
            $this->recipients($envelope),
        )));

        $invitations = [];

        foreach ([RecipientDesignation::Signer, RecipientDesignation::Approver] as $designation) {
            if (! in_array($designation->value, $designations, true)) {
                continue;
            }

            $approve = $designation === RecipientDesignation::Approver;
            $invitations[] = [
                'designation' => $designation->value,
                'subject' => (new InvitationMail(new MailContext(
                    recipientName: 'Recipient',
                    senderName: $senderName,
                    agreementTitle: $envelope->title,
                    actionUrl: url('/'),
                    requestedAction: $approve ? MailContext::ACTION_APPROVE : null,
                )))->subjectLine(),
                'message' => sprintf(
                    '%s has asked you to review and %s %s. The message carries a personal link to the documents and no other text.',
                    $senderName,
                    $approve ? 'approve' : 'sign',
                    $envelope->title,
                ),
            ];
        }

        return [
            'sha256' => $this->sha256($envelope),
            'title' => $envelope->title,
            'documents' => array_map(static fn (DocumentSetEntry $entry): array => [
                'position' => $entry->position,
                'title' => $entry->title,
                'page_count' => $entry->pageCount,
                'sha256' => $entry->sha256,
                'revision_id' => $entry->revisionId,
            ], $envelope->documentSet()->entries),
            'recipients' => $recipients,
            'invitations' => $invitations,
            'settings' => [
                'signing_mode' => $envelope->signing_mode->value,
                'expires_in_hours' => $envelope->expiration_hours,
                'require_otp' => $this->otp->for($envelope),
                'allow_decline' => $this->buttons->allowDecline($envelope),
                'show_save_for_later' => $this->buttons->showSaveForLater($envelope),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function canonical(Envelope $envelope): array
    {
        $envelope = $this->fresh($envelope);

        return [
            'encoding' => self::ENCODING,
            'title' => $envelope->title,
            'documents' => [
                'set_sha256' => $envelope->document_sha256,
                'members' => array_map(static fn (DocumentSetEntry $entry): array => [
                    'position' => $entry->position,
                    'title' => $entry->title,
                    'sha256' => $entry->sha256,
                    'page_count' => $entry->pageCount,
                ], $envelope->documentSet()->entries),
            ],
            'field_schema_sha256' => $envelope->field_schema_sha256,
            'recipients' => array_map(static fn (EnvelopeRecipient $recipient): array => [
                'id' => $recipient->schema_recipient_id,
                'designation' => $recipient->designation->value,
                'name' => $recipient->name,
                'email' => $recipient->email,
                'order_index' => $recipient->order_index,
            ], $this->recipients($envelope)),
            'values' => $this->values($envelope)
                ->map(static fn (EnvelopeFieldValue $value): array => [
                    'field' => $value->schema_field_id,
                    'sha256' => $value->value_sha256,
                ])
                ->sortBy('field')
                ->values()
                ->all(),
            'contract' => $this->links->describe($envelope),
            'settings' => [
                'signing_mode' => $envelope->signing_mode->value,
                'assurance_level' => $envelope->assurance_level->value,
                'expiration_hours' => $envelope->expiration_hours,
                // As a recipient meets them, not as the envelope's columns hold them: a column
                // left null inherits from the workspace or the deployment, and a change there
                // changes what approving sends just as an edit to the draft does.
                'require_otp' => $this->otp->for($envelope),
                'allow_decline' => $this->buttons->allowDecline($envelope),
                'show_save_for_later' => $this->buttons->showSaveForLater($envelope),
            ],
        ];
    }

    /** Read from the database, never from a copy a caller may have changed in memory. */
    private function fresh(Envelope $envelope): Envelope
    {
        /** @var Envelope */
        return Envelope::query()->whereKey($envelope->getKey())->firstOrFail();
    }

    /**
     * @return list<EnvelopeRecipient>
     */
    private function recipients(Envelope $envelope): array
    {
        return array_values(EnvelopeRecipient::query()
            ->where('envelope_id', $envelope->getKey())
            ->orderBy('order_index')
            ->orderBy('schema_recipient_id')
            ->get()
            ->all());
    }

    /**
     * @return Collection<int, EnvelopeFieldValue>
     */
    private function values(Envelope $envelope): Collection
    {
        return EnvelopeFieldValue::query()->where('envelope_id', $envelope->getKey())->get()->toBase();
    }

    private static function display(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? 'Yes' : 'No',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null,
        };
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }
}
