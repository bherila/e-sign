<?php

declare(strict_types=1);

namespace App\Domain\Integration\Firma;

use App\Domain\Preparation\Contracts\PdfTextLocator;
use App\Domain\Preparation\Documents\DocumentIntake;
use App\Domain\Preparation\Geometry\FacadeCoordinateTranslator;
use App\Domain\Preparation\Geometry\NativeRect;
use App\Domain\Preparation\Geometry\PageGeometry;
use App\Domain\Preparation\Schema\AnchorPlacement;
use App\Domain\Preparation\Schema\CanonicalNumber;
use App\Domain\Preparation\Schema\CoordinateSpaceDeclaration;
use App\Domain\Preparation\Schema\RecipientDesignation;
use App\Domain\Preparation\Text\Anchor;
use App\Domain\Preparation\Text\AnchorOccurrence;
use App\Domain\Preparation\Text\AnchorOrigin;
use App\Domain\Preparation\Text\AnchorResolutionException;
use App\Domain\Preparation\Text\AnchorResolver;
use App\Domain\Preparation\Text\ResolvedAnchor;
use App\Domain\Preparation\Text\TextExtractionException;
use App\Domain\Preparation\Text\TextRun;
use Closure;
use Illuminate\Support\Str;

/**
 * Turns the profile's `recipients[]` and `fields[]` into a native field schema.
 *
 * This is the one place a percentage becomes a point. Three rules govern it and none of them
 * is negotiable:
 *
 * 1. **The convention is declared, not detected.** {@see FirmaProfile::COORDINATES} says the
 *    profile speaks percentages of the displayed page, and
 *    {@see FacadeCoordinateTranslator} performs that exact conversion. Nothing looks at
 *    whether a number happens to be under 100 — `{"x": 60}` is 60% here and 60 pt on a
 *    different profile, and the two are indistinguishable without the declaration
 *    (AGENTS.md; `docs/preparation/coordinate-space.md`).
 * 2. **Out of range is refused, never reinterpreted.** The upstream schema constrains
 *    `x`, `y`, `width` and `height` to `0..100` with `x + width <= 100` and
 *    `y + height <= 100`. Its own examples violate that and read as PDF points
 *    (disagreement D4). The schema wins: `{"x": 100, "y": 500}` is rejected with a message
 *    saying so, rather than quietly treated as points and placed 500 pt down a page that is
 *    792 pt tall.
 * 3. **Percentages are of the *displayed* page.** A `/Rotate 90` Letter page is 792 pt wide
 *    as displayed, so 50% of `x` is 396 pt and not 306 pt. {@see PageGeometry} already
 *    accounts for rotation and for a CropBox that is not at the origin.
 *
 * ## Anchors
 *
 * `fields[].anchor` places a field relative to text in the document instead of at a fixed
 * coordinate. The text is located with {@see PdfTextLocator} — a real content-stream parse,
 * not a regex over the file — and resolved by {@see AnchorResolver}, which returns the
 * rectangle in native space. The field's own `position.width` and `position.height` are
 * still required, in percent, because an anchor says *where* a field goes and never how big
 * it is.
 *
 * This is a **documented compatibility extension**, not upstream's shape. Upstream places
 * anchors through a separate `anchor_tags[]` collection with its own type enum and its own
 * `offset_units: percent|pixels`; that collection is unsupported
 * ({@see UnsupportedOptions}), because reproducing a second coordinate system with a second
 * unit switch is exactly how a signature ends up in the wrong place. Here there is one unit,
 * the profile's own: offsets are percentages of the page, like every other number in the
 * request.
 *
 * An anchor that matches nothing, or matches more than the caller allowed for, is an error.
 * A field placed at a default position because its anchor was not found is a field nobody
 * agreed to sign in that spot.
 */
final readonly class FieldPlacement
{
    public function __construct(
        private PdfTextLocator $text,
        private AnchorResolver $anchors,
        private FacadeCoordinateTranslator $coordinates,
    ) {}

    /**
     * Resolve the inbound recipients into schema parties.
     *
     * @param  list<array<string, mixed>>  $recipients  Validated request recipients.
     * @return list<PlannedRecipient>
     *
     * @throws FirmaException
     */
    public function recipients(array $recipients): array
    {
        $planned = [];

        foreach (array_values($recipients) as $index => $recipient) {
            $designation = FirmaProfile::designationFrom((string) ($recipient['designation'] ?? FirmaProfile::DESIGNATION));

            if ($designation === null) {
                throw FirmaException::of(
                    FirmaErrorCode::InvalidRequest,
                    'Recipient '.($index + 1).' has a `designation` upstream does not define. Use one of '
                    .implode(', ', FirmaProfile::DESIGNATIONS).'.',
                    ['recipient_index' => $index + 1, 'designations' => array_values(FirmaProfile::DESIGNATIONS)],
                );
            }

            // Disagreement D3: upstream's prose says every recipient must have an explicit
            // order and its schema does not list `order` as required. Fail closed and
            // require it: an implied order is an implied signing sequence.
            $order = $recipient['order'] ?? null;

            if (! is_int($order) && ! (is_string($order) && ctype_digit($order))) {
                throw FirmaException::of(
                    FirmaErrorCode::InvalidRequest,
                    'Recipient '.($index + 1).' has no explicit `order`. Every recipient must have one: '
                    .'the signing sequence is never inferred from the order they appear in the request.',
                    ['recipient_index' => $index + 1],
                );
            }

            $order = (int) $order;

            if ($order < 1) {
                throw FirmaException::of(
                    FirmaErrorCode::InvalidRequest,
                    'Recipient '.($index + 1).' has `order` '.$order.'; signing order is 1-based.',
                    ['recipient_index' => $index + 1],
                );
            }

            $email = trim((string) ($recipient['email'] ?? ''));
            $schemaId = 'r'.($index + 1);
            $temporaryId = trim((string) ($recipient['id'] ?? $recipient['temp_id'] ?? ''));

            $copied = $designation === RecipientDesignation::Cc;

            $planned[] = new PlannedRecipient(
                schemaId: $schemaId,
                name: self::displayName($recipient),
                email: $email,
                order: $order,
                reference: array_values(array_unique(array_filter([
                    mb_strtolower($schemaId),
                    mb_strtolower($temporaryId),
                    mb_strtolower($email),
                    // A cc recipient's `order` is a place in upstream's separate cc sequence, not
                    // a signing position, so it never answers for one: "order 1" names the first
                    // signer, never the first cc recipient.
                    $copied ? '' : (string) $order,
                ]))),
                designation: $designation,
            );
        }

        if ($planned === []) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'A signing request needs at least one recipient.',
            );
        }

        // Upstream's rule and the field schema's (`no_signer`): approvers approve and cc
        // recipients are copied, so an agreement with no signer is not an agreement.
        if (array_filter($planned, static fn (PlannedRecipient $r): bool => $r->designation === RecipientDesignation::Signer) === []) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'A signing request needs at least one recipient with `designation` Signer. Approvers approve '
                .'and CC recipients are copied; an agreement nobody signs is not an agreement.',
            );
        }

        // Participants keep the order they were given in; cc recipients follow, in their own
        // sequence. The recipients are created in this order, so a cc recipient's place among
        // them is what `order` reports back for them (FirmaProfile::orderOf()).
        $participants = array_values(array_filter($planned, static fn (PlannedRecipient $r): bool => ! $r->isCopied()));
        $copies = array_values(array_filter($planned, static fn (PlannedRecipient $r): bool => $r->isCopied()));
        usort($copies, static fn (PlannedRecipient $a, PlannedRecipient $b): int => $a->order <=> $b->order);

        return [...$participants, ...$copies];
    }

    /**
     * The checks that do not need the document, run before it is stored.
     *
     * `schema()` cannot run until the page sizes are known, and the page sizes are not known
     * until the bytes have been parsed — which, on `create-and-send`, means after
     * {@see DocumentIntake} has written them. Most bad
     * requests do not need the page, though: a percentage outside 0..100, a field type this
     * build cannot place, a recipient with no `order`, an approver. Refusing those first means
     * the common mistakes leave nothing behind at all, rather than an uploaded document
     * attached to a signing request that was never created.
     *
     * What is left over is genuinely document-dependent — a page the document does not have,
     * an anchor whose text is not in it — and for those the document is retained with its
     * preflight report, which is intake's own rule.
     *
     * @param  list<array<string, mixed>>  $fields
     *
     * @throws FirmaException
     */
    public function validateWithoutDocument(array $fields): void
    {
        if ($fields === []) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'A signing request needs at least one field: a document with nothing to sign cannot be signed.',
            );
        }

        foreach (array_values($fields) as $index => $field) {
            if (! is_array($field)) {
                throw FirmaException::of(
                    FirmaErrorCode::InvalidRequest,
                    'Field '.($index + 1).' is not an object.',
                    ['field_index' => $index + 1],
                );
            }

            // Throws 501 for a type upstream declares and this build cannot place.
            FirmaFieldType::inbound((string) ($field['type'] ?? ''));

            if (! self::locatesItsPage($field, $index)) {
                self::pageNumber($field, $index);
            }

            self::assertPercentages(self::position($field, $index), $index);
        }
    }

    /**
     * Build the native field schema.
     *
     * @param  array<int, PageGeometry>  $pages  Keyed by 1-based page number.
     * @param  list<PlannedRecipient>  $recipients
     * @param  list<array<string, mixed>>  $fields  Validated request fields.
     * @param  Closure(): string  $documentBytes  Opens the PDF, lazily: only a request with
     *                                            at least one anchor pays for the parse.
     * @return array<string, mixed> Native field schema: 1.0, or 1.2 when a party is an approver or cc.
     *
     * @throws FirmaException
     */
    public function schema(
        string $documentId,
        array $pages,
        array $recipients,
        array $fields,
        Closure $documentBytes,
        bool $useSigningOrder = true,
    ): array {
        $runs = null;
        $ids = [];
        $placed = [];

        foreach (array_values($fields) as $index => $field) {
            $owner = $this->owner($recipients, $field, $index);

            if (self::locatesItsPage($field, $index)) {
                $runs ??= $this->extract($documentBytes);
                $pageNumber = $this->locatePage($runs, $field['anchor'], $index);
            } else {
                $pageNumber = self::pageNumber($field, $index);
            }

            $page = $pages[$pageNumber] ?? throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' is on page '.$pageNumber.' and the document has '.count($pages).'.',
                ['field_index' => $index + 1, 'page_number' => $pageNumber, 'page_count' => count($pages)],
            );

            $position = self::position($field, $index);
            $rect = $this->rect($page, $position, $index);
            $anchor = is_array($field['anchor'] ?? null) ? $field['anchor'] : null;
            $resolved = null;

            if ($anchor !== null) {
                $runs ??= $this->extract($documentBytes);
                $resolved = $this->anchored($runs, $page, $anchor, $rect, $pageNumber, $index);
                $rect = $resolved->resolvedRect;
            }

            $id = self::identifier($field, $index, $ids);
            $ids[] = $id;
            $variableName = self::variableName($field);

            $definition = [
                'id' => $id,
                'recipient_id' => $owner->schemaId,
                'type' => FirmaFieldType::inbound((string) ($field['type'] ?? ''))->value,
                'page' => $pageNumber,
                'rect' => [
                    'x' => CanonicalNumber::encode($rect->x),
                    'y' => CanonicalNumber::encode($rect->y),
                    'width' => CanonicalNumber::encode($rect->width),
                    'height' => CanonicalNumber::encode($rect->height),
                ],
                'required' => (bool) ($field['required'] ?? true),
                'read_only' => (bool) ($field['read_only'] ?? false),
            ];

            if ($variableName !== null) {
                // The caller's `variable_name` verbatim in `label`, and a normalised copy in
                // `alias`. The native schema's `alias` is an identifier — no spaces, no
                // slashes — and real consumer variable names have both ("Company/Individual
                // Name"). Keeping the original is what lets `/fields` echo back the exact
                // string the caller sent and lets a PATCH address it by that string.
                $definition['label'] = Str::limit($variableName, 200, '');
                $definition['alias'] = self::normaliseVariableName($variableName);
            }

            if ($anchor !== null && $resolved instanceof ResolvedAnchor) {
                $definition['anchor'] = self::storedAnchor($resolved->anchor, $anchor);
            }

            $placed[] = $definition;
        }

        if ($placed === []) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'A signing request needs at least one field: a document with nothing to sign cannot be signed.',
            );
        }

        $designated = array_filter(
            $recipients,
            static fn (PlannedRecipient $r): bool => $r->designation !== RecipientDesignation::Signer,
        ) !== [];

        return [
            // 1.0 unless a party is an approver or a cc recipient, which only 1.2 can say. A
            // request that uses neither keeps exactly the document, and the digest, it had.
            'schema_version' => $designated ? '1.2' : '1.0',
            'document_id' => $documentId,
            // Always the native tuple. The schema records the space its numbers are in, and
            // by the time a definition reaches here they are native points.
            'coordinate_space' => CoordinateSpaceDeclaration::native()->toArray(),
            'recipients' => array_map(
                static fn (PlannedRecipient $recipient): array => $recipient->toSchemaRecipient(),
                $recipients,
            ),
            'signing_order' => self::signingOrder($recipients, $useSigningOrder),
            'fields' => $placed,
        ];
    }

    /**
     * The signing stages.
     *
     * Grouped by the recipients' own `order`, ascending, so two parties given the same order
     * sign in parallel and a party given a later one waits — which is what `order` means
     * upstream. With `settings.use_signing_order: false` everyone is in one stage, because
     * that is what turning the order off asks for.
     *
     * @param  list<PlannedRecipient>  $recipients
     * @return list<list<string>>
     */
    public static function signingOrder(array $recipients, bool $useSigningOrder = true): array
    {
        // A cc recipient is outside the signing order (schema 1.2): never staged.
        $recipients = array_values(array_filter($recipients, static fn (PlannedRecipient $r): bool => ! $r->isCopied()));

        if (! $useSigningOrder) {
            return [array_map(static fn (PlannedRecipient $r): string => $r->schemaId, $recipients)];
        }

        $stages = [];

        foreach ($recipients as $recipient) {
            $stages[$recipient->order][] = $recipient->schemaId;
        }

        ksort($stages);

        return array_values($stages);
    }

    /**
     * @param  list<PlannedRecipient>  $recipients
     * @param  array<string, mixed>  $field
     *
     * @throws FirmaException
     */
    private function owner(array $recipients, array $field, int $index): PlannedRecipient
    {
        $references = array_filter([
            $field['recipient_id'] ?? null,
            $field['recipient'] ?? null,
            $field['recipient_email'] ?? null,
            $field['signer_order'] ?? null,
            $field['order'] ?? null,
        ], static fn (mixed $value): bool => is_string($value) || is_int($value));

        foreach ($references as $reference) {
            foreach ($recipients as $recipient) {
                if ($recipient->answersTo((string) $reference)) {
                    if ($recipient->isCopied()) {
                        // Upstream: "CC recipients receive a completed copy but cannot sign or have
                        // fields assigned."
                        throw FirmaException::of(
                            FirmaErrorCode::InvalidRequest,
                            'Field '.($index + 1).' is assigned to a CC recipient. A CC recipient is copied on '
                            .'the completed agreement and has no fields; assign it to a Signer or an Approver.',
                            ['field_index' => $index + 1],
                        );
                    }

                    return $recipient;
                }
            }
        }

        $owners = array_values(array_filter($recipients, static fn (PlannedRecipient $r): bool => ! $r->isCopied()));

        if ($references === [] && count($owners) === 1) {
            // One party who can own a field, one possible owner. Not a guess: there is nothing
            // to choose between.
            return $owners[0];
        }

        throw FirmaException::of(
            FirmaErrorCode::InvalidRequest,
            'Field '.($index + 1).' does not name a recipient this request declares. A field belongs to a '
            .'recipient, never to a position in the signing order, so it cannot be assigned by elimination.',
            [
                'field_index' => $index + 1,
                'declared_recipients' => array_map(
                    static fn (PlannedRecipient $r): array => ['order' => $r->order, 'email' => $r->email],
                    $recipients,
                ),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $position
     *
     * @throws FirmaException
     */
    private function rect(PageGeometry $page, array $position, int $index): NativeRect
    {
        [$x, $y, $width, $height] = self::assertPercentages($position, $index);

        return $this->coordinates->toNative(
            FirmaProfile::COORDINATES,
            $page,
            $x,
            $y,
            $width,
            $height,
            FirmaProfile::NAME,
        );
    }

    /**
     * Every rule the profile's own schema states about a `position`, and nothing about the page.
     *
     * `0..100` on each member, `x + width <= 100`, `y + height <= 100`, and a positive area.
     * Out of range is refused rather than reinterpreted as points: the unit is declared by the
     * profile and is never guessed from a value's magnitude (disagreement D4, `AGENTS.md`).
     *
     * @param  array<string, mixed>  $position
     * @return array{float, float, float, float}
     *
     * @throws FirmaException
     */
    private static function assertPercentages(array $position, int $index): array
    {
        foreach (['x', 'y', 'width', 'height'] as $key) {
            $value = $position[$key] ?? null;

            if (! is_int($value) && ! is_float($value)) {
                throw FirmaException::of(
                    FirmaErrorCode::InvalidRequest,
                    'Field '.($index + 1).' has no numeric `position.'.$key.'`.',
                    ['field_index' => $index + 1],
                );
            }

            if ($value < 0.0 || $value > 100.0) {
                throw self::outOfRange($index, $key, (float) $value);
            }
        }

        $x = (float) $position['x'];
        $y = (float) $position['y'];
        $width = (float) $position['width'];
        $height = (float) $position['height'];

        if ($width <= 0.0 || $height <= 0.0) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has a zero or negative size. A field with no area cannot be filled in.',
                ['field_index' => $index + 1],
            );
        }

        if ($x + $width > 100.0 || $y + $height > 100.0) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' extends past the edge of its page. This profile requires '
                .'`x + width <= 100` and `y + height <= 100`, both as percentages of the page.',
                ['field_index' => $index + 1],
            );
        }

        return [$x, $y, $width, $height];
    }

    /**
     * The anchor as the schema stores it: everything sending needs to place the field again.
     *
     * Sending resolves every anchor afresh from what the schema holds (docs/preparation/anchors.md),
     * never from the rectangle computed here. An anchor stored without its corner and offset is
     * re-placed at the bare top-left corner of its text, so the field moves between the create
     * response and the envelope anybody signs. So the stored anchor is the one the rectangle was
     * computed from: its trimmed text, its corner, and its offset in native points at the precision
     * the schema keeps. A default corner and a zero offset are omitted, as the canonical form omits
     * them.
     *
     * @param  array<string, mixed>  $request  The caller's `anchor` object.
     * @return array<string, mixed>
     */
    private static function storedAnchor(Anchor $anchor, array $request): array
    {
        $stored = [
            'text' => $anchor->text,
            'occurrence' => self::occurrenceValue($request),
        ];

        if ($anchor->origin !== AnchorOrigin::TopLeft) {
            $stored['origin'] = $anchor->origin->value;
        }

        if ($anchor->offsetX !== 0.0 || $anchor->offsetY !== 0.0) {
            $stored['offset'] = [
                'dx' => CanonicalNumber::encode($anchor->offsetX),
                'dy' => CanonicalNumber::encode($anchor->offsetY),
            ];
        }

        return $stored;
    }

    /**
     * @param  array<int, TextRun>  $runs
     * @param  array<string, mixed>  $anchor
     *
     * @throws FirmaException
     */
    private function anchored(
        array $runs,
        PageGeometry $page,
        array $anchor,
        NativeRect $sized,
        int $pageNumber,
        int $index,
    ): ResolvedAnchor {
        $text = trim((string) ($anchor['text'] ?? ''));

        if ($text === '') {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has an `anchor` with no `text` to look for.',
                ['field_index' => $index + 1],
            );
        }

        // Offsets are percentages of the page, like every other number in this profile.
        // A second unit switch is how a signature lands in the wrong place.
        $offsetPercentX = self::offset($anchor, 'offset_x', $index);
        $offsetPercentY = self::offset($anchor, 'offset_y', $index);

        // Rounded to the precision the schema stores, before anything is placed with them: send
        // re-places the field from the stored offset, and a rectangle computed here from a more
        // precise one could differ from the rectangle the signers are shown.
        $resolved = $this->resolve($runs, new Anchor(
            text: $text,
            occurrence: self::occurrence($anchor, $index),
            page: $pageNumber,
            offsetX: CanonicalNumber::round($offsetPercentX / 100.0 * $page->nativeWidth()),
            offsetY: CanonicalNumber::round($offsetPercentY / 100.0 * $page->nativeHeight()),
            width: $sized->width,
            height: $sized->height,
            origin: self::origin($anchor, $index),
        ), $index);

        self::assertOnPage($resolved->resolvedRect, $page, $index);

        return $resolved;
    }

    /**
     * One anchor offset, in percent of the page.
     *
     * Read and checked rather than cast. `(float) "not-a-number"` is `0.0`, which would place
     * the field at the bare anchor origin and report success — the same silent
     * reinterpretation `assertPercentages()` refuses for `position.x`, and there is no reason
     * for the two coordinate inputs to fail differently.
     *
     * The range is `-100..100` rather than `0..100`: an offset is a displacement, and nudging
     * a field *above* the text it is anchored to is an ordinary thing to ask for. Where the
     * field ends up is then checked against the page by {@see assertOnPage()}.
     *
     * @param  array<string, mixed>  $anchor
     *
     * @throws FirmaException
     */
    private static function offset(array $anchor, string $key, int $index): float
    {
        if (! array_key_exists($key, $anchor) || $anchor[$key] === null) {
            return 0.0;
        }

        $value = $anchor[$key];

        if (! is_int($value) && ! is_float($value)) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has a non-numeric `anchor.'.$key.'`. An anchor offset is a '
                .'percentage of the page and is never guessed from a value this service cannot read.',
                ['field_index' => $index + 1, 'property' => 'anchor.'.$key],
            );
        }

        if ($value < -100.0 || $value > 100.0) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has `anchor.'.$key.'` = '.$value.'. An anchor offset is a '
                .'percentage of the page and must be between -100 and 100.',
                ['field_index' => $index + 1, 'property' => 'anchor.'.$key, 'value' => (float) $value],
            );
        }

        return (float) $value;
    }

    /**
     * An anchored field still has to land on the page.
     *
     * The percent path is bounded by {@see assertPercentages()}, but an anchored rectangle is
     * built from where the text turned out to be plus the caller's offset, so nothing upstream
     * of here knows whether it fits. And nothing downstream checks either: the native schema
     * validator's page-fit rule needs `PageSizes`, which
     * `FieldSchemaDocument::fromArray()` does not supply, so a field placed past the edge
     * would be stored, drawn nowhere a signer can reach, and then reported by `/fields` as a
     * percentage over 100 — a value this same facade refuses on the way in.
     *
     * @throws FirmaException
     */
    private static function assertOnPage(NativeRect $rect, PageGeometry $page, int $index): NativeRect
    {
        $width = $page->nativeWidth();
        $height = $page->nativeHeight();
        $tolerance = 1.0e-6;

        if ($rect->x < -$tolerance
            || $rect->y < -$tolerance
            || $rect->right() > $width + $tolerance
            || $rect->bottom() > $height + $tolerance) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' is anchored to text on page '.$page->pageNumber.' but its offset '
                .'puts it off the page. A field a signer cannot reach is refused rather than stored.',
                [
                    'field_index' => $index + 1,
                    'page_number' => $page->pageNumber,
                    'resolved_rect' => $rect->toArray(),
                    'page_size' => [$width, $height],
                ],
            );
        }

        return $rect;
    }

    /**
     * @param  array<int, TextRun>  $runs
     *
     * @throws FirmaException
     */
    private function resolve(array $runs, Anchor $anchor, int $index): ResolvedAnchor
    {
        try {
            $resolved = $this->anchors->resolve($runs, $anchor);
        } catch (AnchorResolutionException $failure) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' could not be anchored: '.$failure->getMessage().' A field placed at a '
                .'fallback position is a field nobody agreed to sign there, so the request is refused.',
                ['field_index' => $index + 1, 'anchor_text' => $anchor->text],
            );
        }

        return $resolved[0];
    }

    /**
     * @param  Closure(): string  $documentBytes
     * @return array<int, TextRun>
     *
     * @throws FirmaException
     */
    private function extract(Closure $documentBytes): array
    {
        try {
            return $this->text->extract($documentBytes());
        } catch (TextExtractionException $failure) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'The document\'s text could not be read, so no anchor in this request can be resolved: '
                .$failure->getMessage(),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     *
     * @throws FirmaException
     */
    private static function position(array $field, int $index): array
    {
        if (is_array($field['position'] ?? null)) {
            return $field['position'];
        }

        // The flat spelling upstream deprecates but still documents on the create body.
        $flat = array_filter([
            'x' => $field['x_position'] ?? $field['x_postion'] ?? null,
            'y' => $field['y_position'] ?? null,
            'width' => $field['width'] ?? null,
            'height' => $field['height'] ?? $field['heigh'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        if ($flat !== []) {
            return $flat;
        }

        throw FirmaException::of(
            FirmaErrorCode::InvalidRequest,
            'Field '.($index + 1).' has no `position`. Even an anchored field needs `position.width` and '
            .'`position.height`: an anchor says where a field goes, never how big it is.',
            ['field_index' => $index + 1],
        );
    }

    /**
     * @param  array<string, mixed>  $field
     *
     * @throws FirmaException
     */
    /**
     * Whether an anchored field leaves its page to be found, as upstream's `anchor_tags[]` do.
     *
     * A field with an `anchor` and no `page_number` is looked for in the whole document. That is
     * only accepted for `occurrence: "sole"`: the text must appear exactly once in the document,
     * and the field is stored on the page it was found on. Sending re-resolves an anchor on its
     * field's page (docs/preparation/anchors.md), and text that is sole in the document is also
     * sole on that page, so the two resolutions cannot disagree. A numbered occurrence counts on
     * one page, so it still needs the page it counts on.
     *
     * @param  array<string, mixed>  $field
     *
     * @throws FirmaException
     */
    private static function locatesItsPage(array $field, int $index): bool
    {
        $anchor = $field['anchor'] ?? null;

        if (! is_array($anchor) || array_key_exists('page_number', $field) || array_key_exists('page', $field)) {
            return false;
        }

        if (self::occurrenceValue($anchor) !== AnchorPlacement::OCCURRENCE_SOLE) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has an `anchor` with a numbered `occurrence` and no `page_number`. '
                .'A numbered occurrence is counted on one page, so give that page; or use "sole" for text '
                .'that appears exactly once in the document, and the page is found for you.',
                ['field_index' => $index + 1],
            );
        }

        return true;
    }

    /**
     * The page an anchor's text is on, when its field did not say: the one page in the whole
     * document where the text appears, exactly once. Missing or repeated text is a `400`, as it
     * is on a stated page.
     *
     * @param  array<int, TextRun>  $runs
     * @param  array<string, mixed>  $anchor
     *
     * @throws FirmaException
     */
    private function locatePage(array $runs, array $anchor, int $index): int
    {
        $text = trim((string) ($anchor['text'] ?? ''));

        if ($text === '') {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has an `anchor` with no `text` to look for.',
                ['field_index' => $index + 1],
            );
        }

        return $this->resolve($runs, new Anchor(
            text: $text,
            occurrence: AnchorOccurrence::sole(),
            page: null,
            offsetX: 0.0,
            offsetY: 0.0,
            width: 1.0,
            height: 1.0,
        ), $index)->page;
    }

    private static function pageNumber(array $field, int $index): int
    {
        $page = $field['page_number'] ?? $field['page'] ?? null;

        if ((! is_int($page) && ! (is_string($page) && ctype_digit($page))) || (int) $page < 1) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has no 1-based `page_number`.',
                ['field_index' => $index + 1],
            );
        }

        return (int) $page;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function variableName(array $field): ?string
    {
        foreach (['variable_name', 'variable_defined_name', 'name'] as $key) {
            $value = $field[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * A native schema identifier derived from the caller's variable name.
     *
     * Lower-cased, with every character the identifier pattern does not allow collapsed to an
     * underscore. Deterministic, so the same variable name always normalises to the same
     * alias and a PATCH addressing either spelling resolves.
     */
    public static function normaliseVariableName(string $variableName): string
    {
        $normalised = preg_replace('/[^a-z0-9._-]+/', '_', mb_strtolower(trim($variableName))) ?? '';
        $normalised = trim($normalised, '_');

        // The pattern requires an alphanumeric first character.
        if ($normalised === '' || preg_match('/^[a-z0-9]/', $normalised) !== 1) {
            $normalised = 'v'.$normalised;
        }

        return substr($normalised, 0, 64);
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<string>  $taken
     */
    private static function identifier(array $field, int $index, array $taken): string
    {
        $variableName = self::variableName($field);
        $base = $variableName === null
            ? 'field_'.($index + 1)
            : self::normaliseVariableName($variableName);

        if (! in_array($base, $taken, true)) {
            return $base;
        }

        // Two fields with the same variable name are legitimate — the fixtures show
        // `full_name` twice on one agreement, once read-only and once editable — so the id is
        // suffixed rather than the request refused.
        $candidate = $base.'_'.($index + 1);

        return in_array($candidate, $taken, true) ? $base.'_f'.($index + 1) : $candidate;
    }

    /**
     * @param  array<string, mixed>  $anchor
     *
     * @throws FirmaException
     */
    private static function occurrence(array $anchor, int $index): AnchorOccurrence
    {
        $value = self::occurrenceValue($anchor);

        if ($value === 'sole') {
            return AnchorOccurrence::sole();
        }

        if (is_int($value) && $value >= 1) {
            return AnchorOccurrence::index($value);
        }

        throw FirmaException::of(
            FirmaErrorCode::InvalidRequest,
            'Field '.($index + 1).' has an `anchor.occurrence` of "'.(string) $value.'". Use "sole" for text '
            .'that appears exactly once, or a 1-based number. "all" is not accepted: one field cannot be in '
            .'two places.',
            ['field_index' => $index + 1],
        );
    }

    /**
     * @param  array<string, mixed>  $anchor
     */
    private static function occurrenceValue(array $anchor): string|int
    {
        $value = $anchor['occurrence'] ?? 'sole';

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return is_string($value) ? mb_strtolower(trim($value)) : 'sole';
    }

    /**
     * @param  array<string, mixed>  $anchor
     *
     * @throws FirmaException
     */
    private static function origin(array $anchor, int $index): AnchorOrigin
    {
        $value = $anchor['origin'] ?? AnchorOrigin::TopLeft->value;
        $origin = is_string($value) ? AnchorOrigin::tryFrom(mb_strtolower(trim($value))) : null;

        if ($origin === null) {
            throw FirmaException::of(
                FirmaErrorCode::InvalidRequest,
                'Field '.($index + 1).' has an unknown `anchor.origin`.',
                [
                    'field_index' => $index + 1,
                    'accepted' => array_map(static fn (AnchorOrigin $o): string => $o->value, AnchorOrigin::cases()),
                ],
            );
        }

        return $origin;
    }

    /**
     * @param  array<string, mixed>  $recipient
     */
    private static function displayName(array $recipient): string
    {
        $joined = trim(implode(' ', array_filter([
            trim((string) ($recipient['first_name'] ?? '')),
            trim((string) ($recipient['last_name'] ?? '')),
        ])));

        if ($joined !== '') {
            return $joined;
        }

        $supplied = trim((string) ($recipient['name'] ?? ''));

        return $supplied !== '' ? $supplied : trim((string) ($recipient['email'] ?? ''));
    }

    private static function outOfRange(int $index, string $key, float $value): FirmaException
    {
        return FirmaException::of(
            FirmaErrorCode::InvalidRequest,
            'Field '.($index + 1).' has `position.'.$key.'` = '.$value.'. This profile\'s coordinates are '
            .'percentages of the page and must be between 0 and 100. The value is refused rather than '
            .'reinterpreted as points: a coordinate\'s unit is declared by the profile and is never guessed '
            .'from its magnitude.',
            ['field_index' => $index + 1, 'property' => 'position.'.$key, 'value' => $value],
        );
    }
}
