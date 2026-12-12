<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Templates;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Anchoring\AnchorDocumentUnavailable;
use App\Domain\Preparation\Anchoring\AnchorResolutionDefect;
use App\Domain\Preparation\Anchoring\AnchorResolutionFailed;
use App\Domain\Preparation\Anchoring\AnchorResolutionOutcome;
use App\Domain\Preparation\Anchoring\RevisionAnchorResolver;
use App\Domain\Preparation\Documents\DocumentSet;
use App\Domain\Preparation\Documents\DocumentSetPages;
use App\Domain\Preparation\Documents\Models\Document;
use App\Domain\Preparation\Documents\Models\DocumentRevision;
use App\Domain\Preparation\Documents\PreflightPageSizes;
use App\Domain\Preparation\Schema\FieldSchemaDocument;
use App\Domain\Preparation\Schema\FieldSchemaValidator;
use App\Domain\Preparation\Schema\InvalidFieldSchemaException;
use App\Domain\Preparation\Schema\PageSizes;
use App\Domain\Preparation\Schema\Recipient;
use App\Domain\Preparation\Templates\Models\Template;
use App\Domain\Preparation\Templates\Models\TemplateAlias;
use App\Domain\Preparation\Templates\Models\TemplateVersion;
use App\Domain\Preparation\Templates\Models\TemplateVersionDocument;
use App\Domain\Signing\Capture\ConsentPolicy;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Every mutation of a template, its versions, and its aliases.
 *
 * One service so the rules live in one place: the administrative UI, the native API, and the
 * Firma facade all come through here, and none of them can invent a second lifecycle
 * (AGENTS.md, "One state machine"). The rules it enforces:
 *
 *  1. **A version snapshots a review revision, never a document.** Binding to the document
 *     would let a re-upload change what a template means; architecture invariant 2 binds an
 *     acceptance to a specific immutable revision. The document must be `ready`, because
 *     nothing may be shown for assent that preflight did not accept.
 *  2. **A published version is never edited.** An edit after publishing produces the next
 *     draft version; the published row is untouched, so envelopes already sent from it are
 *     untouched too (docs/HANDOFF.md section 6).
 *  3. **The field set is validated before it is stored, and stored canonically.** Import
 *     goes through {@see FieldSchemaDocument::fromArray()}, which fails closed with every
 *     structural error at once, and what lands in the column is
 *     {@see FieldSchemaDocument::canonicalJson()} with its digest beside it.
 *  4. **Everything is audited.** Each mutation writes one `esign_audit_events` row inside
 *     the same transaction as the change, so the trail cannot disagree with the data.
 *
 * The service does not authorize. Callers resolve the workspace inside the actor's
 * memberships and run the workspace policy first — over HTTP that is
 * App\Http\Requests\Templates\WorkspaceTemplateRequest — so an unauthorized call is a
 * missing adapter, not a missing check here.
 */
final readonly class TemplateService
{
    public function __construct(
        private FieldSchemaValidator $validator,
        private AuditRecorder $audit,
        private RevisionAnchorResolver $anchors,
    ) {}

    // ------------------------------------------------------------------ templates

    public function createTemplate(
        Workspace $workspace,
        User $actor,
        string $name,
        ?string $description = null,
    ): Template {
        return DB::transaction(function () use ($workspace, $actor, $name, $description): Template {
            $template = Template::create([
                'workspace_id' => $workspace->getKey(),
                'name' => $name,
                'description' => $description,
                'created_by' => $actor->getKey(),
            ]);

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_created',
                $template,
                [
                    'workspace_id' => $workspace->public_id,
                    'template_id' => $template->public_id,
                    'name' => $name,
                ],
            );

            return $template;
        });
    }

    /**
     * Rename or re-describe a template. Neither reaches a version, published or draft.
     *
     * Takes a change map rather than nullable arguments so "set the description to null" and
     * "leave the description alone" are different calls, which is what PATCH means.
     *
     * @param  array{name?: string, description?: string|null}  $changes
     */
    public function updateTemplate(Template $template, User $actor, array $changes): Template
    {
        return DB::transaction(function () use ($template, $actor, $changes): Template {
            $applied = [];

            if (array_key_exists('name', $changes)) {
                $template->name = $changes['name'];
                $applied['name'] = $changes['name'];
            }

            if (array_key_exists('description', $changes)) {
                $template->description = $changes['description'];
                $applied['description'] = $changes['description'];
            }

            // The signer's buttons (issue #165): copied onto envelopes built from this
            // template from now on, never onto ones that already exist.
            foreach (['allow_decline', 'show_save_for_later'] as $setting) {
                if (array_key_exists($setting, $changes)) {
                    $template->setAttribute($setting, $changes[$setting]);
                    $applied[$setting] = $changes[$setting];
                }
            }

            if ($applied === []) {
                return $template;
            }

            $template->save();

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_updated',
                $template,
                [
                    'workspace_id' => $template->workspace?->public_id,
                    'template_id' => $template->public_id,
                    'changed' => array_keys($applied),
                ],
            );

            return $template;
        });
    }

    /**
     * Retire a template from the picker, or restore it.
     *
     * Retiring deletes nothing and freezes nothing that is already out: envelopes sent from
     * this template's versions carry their own snapshot and are unaffected. What it stops is
     * drafting a new version, publishing one, and picking the template for a new envelope.
     */
    public function setRetired(Template $template, User $actor, bool $retired): Template
    {
        return DB::transaction(function () use ($template, $actor, $retired): Template {
            if ($template->isRetired() === $retired) {
                return $template;
            }

            $template->retired_at = $retired ? now() : null;
            $template->save();

            $this->audit->record(
                AuditActor::user($actor),
                $retired ? 'preparation.template_retired' : 'preparation.template_restored',
                $template,
                [
                    'workspace_id' => $template->workspace?->public_id,
                    'template_id' => $template->public_id,
                ],
            );

            return $template;
        });
    }

    // ------------------------------------------------------------------- versions

    /**
     * Draft the next version of a template from a document's review revision.
     *
     * This is also how a template is edited after a publish: there is no path that mutates a
     * published version, so "change the fields and send again" means drafting version n+1
     * and publishing that.
     *
     * @param  array<string, mixed>  $fieldSchema  A native field schema document (version 1.0).
     * @param  array<string, mixed>|null  $renderSettings  Null takes {@see RenderSettings::defaults()}.
     * @param  list<Document>  $additionalDocuments  A document set's further members, in order (issue #163).
     * @param  mixed  $termRoles  Field id to contract term role (issue #230); null or `[]` for none.
     *
     * @throws TemplateStateException When the template is retired, the document belongs to
     *                                another workspace, or the document has no review
     *                                revision to snapshot.
     * @throws InvalidFieldSchemaException With every structural error in the field set.
     * @throws InvalidTermRolesException With every problem in the term roles.
     * @throws InvalidArgumentException On an unknown or unsupported render setting.
     */
    public function createDraftVersion(
        Template $template,
        User $actor,
        Document $document,
        array $fieldSchema,
        ?array $renderSettings = null,
        array $additionalDocuments = [],
        mixed $termRoles = null,
    ): TemplateVersion {
        if ($template->isRetired()) {
            throw TemplateStateException::templateRetired($template);
        }

        $revision = $this->reviewRevisionOf($template, $document);
        $set = $this->documentSetOf($template, $document, $revision, $additionalDocuments);
        $schema = $this->importSchemaFor($fieldSchema, $set);
        $roles = TermRoles::fromInput($termRoles, $schema);
        $settings = $renderSettings === null ? RenderSettings::defaults() : RenderSettings::fromArray($renderSettings);
        // The notice this release shows. Publishing records it again, so a draft that waits
        // across an upgrade publishes under the text its agreements will display.
        $consent = ConsentPolicy::VERSION;
        $canonical = $schema->canonicalJson();

        return DB::transaction(function () use (
            $template,
            $actor,
            $document,
            $revision,
            $set,
            $schema,
            $settings,
            $consent,
            $canonical,
            $roles,
        ): TemplateVersion {
            // Read the counter inside the transaction; the unique key on
            // (template_id, version) is what makes a lost race a database error rather than
            // two versions quietly sharing a number.
            $next = 1 + (int) TemplateVersion::query()
                ->where('template_id', $template->getKey())
                ->lockForUpdate()
                ->max('version');

            $version = TemplateVersion::create([
                'template_id' => $template->getKey(),
                'version' => $next,
                'document_revision_id' => $revision->getKey(),
                'field_schema' => $schema->toArray(),
                'field_schema_sha256' => hash('sha256', $canonical),
                'recipients' => $this->recipientsOf($schema),
                'consent_policy_version' => $consent,
                'render_settings' => $settings->toArray(),
                'term_roles' => $roles->toStored(),
                'created_by' => $actor->getKey(),
            ]);

            // A document set (issue #163). A single document keeps no rows: its set is the
            // revision above, exactly as before.
            if ($set->isMultiple()) {
                foreach ($set->entries as $entry) {
                    TemplateVersionDocument::query()->create([
                        'template_version_id' => $version->getKey(),
                        'position' => $entry->position,
                        'document_revision_id' => $entry->revisionId,
                        'title' => $entry->title,
                        'sha256' => $entry->sha256,
                        'page_count' => $entry->pageCount,
                        'first_page' => $entry->firstPage,
                    ]);
                }
            }

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_version_drafted',
                $version,
                [
                    'workspace_id' => $template->workspace?->public_id,
                    'template_id' => $template->public_id,
                    'template_version_id' => $version->public_id,
                    'version' => $next,
                    'document_id' => $document->public_id,
                    'document_revision_id' => $revision->public_id,
                    'document_revision_sha256' => $revision->sha256,
                    'documents' => $set->count(),
                    'document_set_sha256' => $set->digest(),
                    'field_schema_sha256' => $version->field_schema_sha256,
                    'consent_policy_version' => $consent,
                    'term_roles' => $roles->toArray(),
                ],
            );

            return $version;
        });
    }

    /**
     * Edit a draft version in place.
     *
     * Only a draft: a published version is refused here as well as by the model, so the
     * caller gets a message that says what to do instead of a write that throws halfway
     * through a transaction.
     *
     * Term roles (issue #230) are checked against the field set the version will have. `$termRoles`
     * null leaves them alone — but a changed field set still keeps only the roles whose field is
     * still there and can still carry them, and the audit event names the ones it let go, so a
     * caller that edits only the fields never stores a role for a field that is gone. `[]` clears
     * them.
     *
     * @param  array<string, mixed>|null  $fieldSchema  Null leaves the stored field set alone.
     * @param  array<string, mixed>|null  $renderSettings
     * @param  array<mixed>|null  $termRoles  Field id to role; null leaves them alone, `[]` clears them.
     *
     * @throws PublishedVersionIsImmutableException When the version is published.
     * @throws InvalidFieldSchemaException With every structural error in the field set.
     * @throws InvalidTermRolesException With every problem in the term roles.
     */
    public function updateDraftVersion(
        TemplateVersion $version,
        User $actor,
        ?array $fieldSchema = null,
        ?array $renderSettings = null,
        ?array $termRoles = null,
    ): TemplateVersion {
        if ($version->isPublished()) {
            throw new PublishedVersionIsImmutableException($version->public_id);
        }

        $template = $version->template;
        $schema = null;

        if ($fieldSchema !== null) {
            $set = $version->documentSet();
            $schema = $set === null
                ? $this->importSchema($fieldSchema, null)
                : $this->importSchemaFor($fieldSchema, $set);
        }

        $settings = $renderSettings === null ? null : RenderSettings::fromArray($renderSettings);

        return DB::transaction(function () use (
            $version,
            $actor,
            $template,
            $schema,
            $settings,
            $termRoles,
        ): TemplateVersion {
            // Publish takes this same lock. Derive role changes from the current
            // draft and refuse an edit that waited behind publication.
            $version = TemplateVersion::query()->whereKey($version->getKey())->lockForUpdate()->firstOrFail();
            if ($version->isPublished()) {
                throw new PublishedVersionIsImmutableException($version->public_id);
            }

            $current = $version->termRoles();
            $roles = null;
            $dropped = [];

            if ($termRoles !== null) {
                $roles = TermRoles::fromInput($termRoles, $schema ?? $version->fieldSchemaDocument());
            } elseif ($schema instanceof FieldSchemaDocument && ! $current->isEmpty()) {
                [$roles, $dropped] = $current->keptFor($schema);
            }

            if ($roles instanceof TermRoles && $roles->equals($current)) {
                $roles = null;
            }

            $changed = [];

            if ($schema instanceof FieldSchemaDocument) {
                $version->field_schema = $schema->toArray();
                $version->field_schema_sha256 = hash('sha256', $schema->canonicalJson());
                $version->recipients = $this->recipientsOf($schema);
                $changed[] = 'field_schema';
            }

            if ($settings instanceof RenderSettings) {
                $version->render_settings = $settings->toArray();
                $changed[] = 'render_settings';
            }

            if ($roles instanceof TermRoles) {
                $version->term_roles = $roles->toStored();
                $changed[] = 'term_roles';
            }

            if ($changed === []) {
                return $version;
            }

            $version->save();

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_version_updated',
                $version,
                [
                    'workspace_id' => $template?->workspace?->public_id,
                    'template_id' => $template?->public_id,
                    'template_version_id' => $version->public_id,
                    'version' => $version->version,
                    'changed' => $changed,
                    'field_schema_sha256' => $version->field_schema_sha256,
                    ...($roles instanceof TermRoles ? ['term_roles' => $roles->toArray()] : []),
                    ...($dropped !== [] ? ['term_roles_dropped' => $dropped] : []),
                ],
            );

            return $version;
        });
    }

    /**
     * Publish a draft: resolve its anchors, then lock it forever and make it the template's
     * current version.
     *
     * The row is re-read `FOR UPDATE` inside the transaction and re-checked before the
     * stamp, so two concurrent publishes produce one published version and one
     * `version_already_published` error rather than two audit events and an ambiguous
     * `current_version_id` (architecture invariant 6).
     *
     * ## Why anchors resolve here
     *
     * Publishing is the last moment a template can be fixed cheaply, and the first moment a field
     * set and the exact bytes it will be placed on are both fixed: a version snapshots one
     * immutable review revision, and publishing freezes the field set against it. So an anchor
     * whose text is not in that document, or is in it twice, is discoverable *now* — while the
     * sender is still authoring — instead of when they try to send.
     *
     * It is not the authoritative resolution. Send is, because an envelope does not have to come
     * from a template at all. What publishing buys is the early failure, and a published version
     * whose rectangles are already concrete.
     *
     * An *optional* anchor that is absent is reported here and left unresolved rather than
     * omitted: which fields an envelope leaves out is a fact about that envelope, recorded on it
     * when it is sent.
     *
     * @throws TemplateStateException When the template is retired or the version is already published.
     * @throws InvalidFieldSchemaException When an anchor cannot be resolved, with one entry per
     *                                     unplaceable field and a JSON Pointer to each.
     * @throws AnchorDocumentUnavailable When the revision's bytes cannot be read: a retryable
     *                                   server failure, never a problem with the field set.
     * @throws AnchorResolutionDefect When resolution contradicted its own request: a defect in
     *                                this service, never in the document.
     */
    public function publish(TemplateVersion $version, User $actor): TemplateVersion
    {
        $template = $version->template;

        if ($template instanceof Template && $template->isRetired()) {
            throw TemplateStateException::templateRetired($template);
        }

        // Cheap refusal first. A repeat request against a published version would otherwise pay
        // for a document read and a full parse before the locked check told the caller what it
        // already knew. The authoritative check is still the one under the lock.
        if ($version->isPublished()) {
            throw TemplateStateException::versionAlreadyPublished($version->public_id);
        }

        // Outside the transaction: resolving reads a document object and parses its content
        // streams, and doing that under `lockForUpdate()` would hold the template-version row for
        // the length of a PDF parse. Safe out here because the result is confirmed against the
        // locked row below, and a draft nobody else is editing simply matches.
        $prepared = $this->resolveAnchors($version);

        return DB::transaction(function () use ($version, $actor, $template, $prepared): TemplateVersion {
            // The template first, and re-checked under its lock. The check above ran before a
            // resolution that can take as long as a PDF parse, and a template retired in that
            // window must not gain a published current version. `setRetired()` updates this row, so
            // it waits for this transaction rather than slipping in between; drafting locks only
            // version rows, so the order template-then-version cannot cycle with it.
            $lockedTemplate = $template instanceof Template
                ? Template::query()->whereKey($template->getKey())->lockForUpdate()->first()
                : null;

            if ($lockedTemplate instanceof Template && $lockedTemplate->isRetired()) {
                throw TemplateStateException::templateRetired($lockedTemplate);
            }

            /** @var TemplateVersion $locked */
            $locked = TemplateVersion::query()
                ->whereKey($version->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isPublished()) {
                throw TemplateStateException::versionAlreadyPublished($locked->public_id);
            }

            $resolution = $this->resolutionFor($locked, $prepared);

            // The same save that stamps `published_at` stores the placed field set: the model's
            // immutability guard reads the *original* value, so this write is the last one allowed.
            if ($resolution->changed()) {
                $schema = $resolution->schema;
                $locked->field_schema = $schema->toArray();
                $locked->field_schema_sha256 = hash('sha256', $schema->canonicalJson());
            }

            // The notice its agreements will show: a draft made before an upgrade recorded the
            // previous one, and nothing has been shown under a draft, so this is not a relabel.
            $locked->consent_policy_version = ConsentPolicy::VERSION;
            $locked->published_at = now();
            $locked->save();

            if ($lockedTemplate instanceof Template) {
                $lockedTemplate->current_version_id = $locked->getKey();
                $lockedTemplate->save();
            }

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_version_published',
                $locked,
                [
                    'workspace_id' => $template?->workspace?->public_id,
                    'template_id' => $template?->public_id,
                    'template_version_id' => $locked->public_id,
                    'version' => $locked->version,
                    'document_revision_id' => $locked->documentRevision?->public_id,
                    'field_schema_sha256' => $locked->field_schema_sha256,
                    'consent_policy_version' => $locked->consent_policy_version,
                    'term_roles' => $locked->termRoles()->toArray(),
                    'anchors_resolved' => count($resolution->resolved),
                    'anchor_fields_absent' => $resolution->omissionsToArray(),
                ],
            );

            if ($resolution->resolved !== [] || $resolution->omissions !== []) {
                $this->audit->record(
                    AuditActor::user($actor),
                    'preparation.template_version_anchors_resolved',
                    $locked,
                    [
                        'workspace_id' => $template?->workspace?->public_id,
                        'template_id' => $template?->public_id,
                        'template_version_id' => $locked->public_id,
                        'document_revision_id' => $locked->documentRevision?->public_id,
                    ] + $resolution->toAuditPayload(),
                );
            }

            return $locked;
        });
    }

    // -------------------------------------------------------------------- aliases

    /**
     * Map a foreign identifier onto this template.
     *
     * The pre-check gives a usable message; the caught unique violation is what actually
     * makes it safe, because between a check and an insert another request can take the
     * alias. Uniqueness is per workspace on purpose: two tenants migrating from the same
     * provider will legitimately present the same provider template id.
     *
     * @throws TemplateStateException When the alias is already mapped in this workspace.
     */
    public function addAlias(
        Template $template,
        User $actor,
        string $alias,
        TemplateAliasSource $source,
    ): TemplateAlias {
        $alias = trim($alias);

        if ($alias === '') {
            throw new InvalidArgumentException('A template alias cannot be empty.');
        }

        $taken = TemplateAlias::query()
            ->where('workspace_id', $template->workspace_id)
            ->where('alias', $alias)
            ->exists();

        if ($taken) {
            throw TemplateStateException::aliasAlreadyTaken($alias);
        }

        return DB::transaction(function () use ($template, $actor, $alias, $source): TemplateAlias {
            try {
                $record = TemplateAlias::create([
                    'template_id' => $template->getKey(),
                    'workspace_id' => $template->workspace_id,
                    'alias' => $alias,
                    'source' => $source->value,
                ]);
            } catch (QueryException $e) {
                if ($this->isUniqueViolation($e)) {
                    throw TemplateStateException::aliasAlreadyTaken($alias);
                }

                throw $e;
            }

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_alias_added',
                $template,
                [
                    'workspace_id' => $template->workspace?->public_id,
                    'template_id' => $template->public_id,
                    'alias' => $alias,
                    'source' => $source->value,
                ],
            );

            return $record;
        });
    }

    /** @throws TemplateStateException When this template has no such alias. */
    public function removeAlias(Template $template, User $actor, string $alias): void
    {
        $alias = trim($alias);

        DB::transaction(function () use ($template, $actor, $alias): void {
            $record = TemplateAlias::query()
                ->where('template_id', $template->getKey())
                ->where('alias', $alias)
                ->first();

            if (! $record instanceof TemplateAlias) {
                throw TemplateStateException::aliasNotFound($alias);
            }

            $source = $record->source;
            $record->delete();

            $this->audit->record(
                AuditActor::user($actor),
                'preparation.template_alias_removed',
                $template,
                [
                    'workspace_id' => $template->workspace?->public_id,
                    'template_id' => $template->public_id,
                    'alias' => $alias,
                    'source' => $source->value,
                ],
            );
        });
    }

    /**
     * Resolve a foreign identifier to a template, within one workspace.
     *
     * Scoped to the workspace, so an alias another tenant registered does not resolve at all
     * rather than resolving and then being forbidden — the same property
     * `Workspace::whereMemberOf()` gives the rest of the module.
     */
    public function resolveAlias(Workspace $workspace, string $alias): ?Template
    {
        $record = TemplateAlias::query()
            ->inWorkspace($workspace)
            ->where('alias', trim($alias))
            ->first();

        return $record?->template;
    }

    // -------------------------------------------------------------------- internals

    /**
     * The review revision a version will snapshot, with every reason it might not exist
     * reported as a state error rather than a null.
     */
    private function reviewRevisionOf(Template $template, Document $document): DocumentRevision
    {
        if ($document->workspace_id !== $template->workspace_id) {
            throw TemplateStateException::documentInAnotherWorkspace($document);
        }

        if (! $document->isReady()) {
            throw TemplateStateException::documentNotReady($document);
        }

        $revision = $document->reviewRevision();

        if (! $revision instanceof DocumentRevision) {
            throw TemplateStateException::documentHasNoReviewRevision($document);
        }

        return $revision;
    }

    /**
     * Validate and canonicalise a field set.
     *
     * Page sizes come from the document's own preflight report when there is one, so a
     * rectangle off the edge of a page is caught here rather than at send time. The prefill
     * variable check is deliberately not run: the variable set belongs to the sending
     * context, which a template does not have, and an omitted check is never reported as a
     * passed one (docs/preparation/field-schema.md).
     *
     * The field set's own `document_id` is preserved verbatim and is *not* required to equal
     * the document it is stored against: schemas arrive from imports that use the provider's
     * identifier. What binds a version to bytes is `document_revision_id`, never this value.
     *
     * @param  array<string, mixed>  $fieldSchema
     *
     * @throws InvalidFieldSchemaException
     */
    private function importSchema(array $fieldSchema, ?Document $document): FieldSchemaDocument
    {
        return $this->importSchemaWith($fieldSchema, $this->pageSizesFor($document));
    }

    /**
     * The same, against a document set's pages, numbered across the set (issue #163). A set of
     * one is the single document's own report, so nothing changes for one.
     *
     * @param  array<string, mixed>  $fieldSchema
     *
     * @throws InvalidFieldSchemaException
     */
    private function importSchemaFor(array $fieldSchema, DocumentSet $set): FieldSchemaDocument
    {
        return $this->importSchemaWith($fieldSchema, DocumentSetPages::pageSizes($set));
    }

    /**
     * @param  array<string, mixed>  $fieldSchema
     *
     * @throws InvalidFieldSchemaException
     */
    private function importSchemaWith(array $fieldSchema, ?PageSizes $pageSizes): FieldSchemaDocument
    {
        $result = $this->validator->validate($fieldSchema, $pageSizes);

        if ($result->hasErrors()) {
            throw new InvalidFieldSchemaException($result);
        }

        return FieldSchemaDocument::fromArray($fieldSchema);
    }

    /**
     * The version's documents as a set: the first, then every further one in order, each held
     * to what the first is (this workspace's, ready, with a review revision). Within the set's
     * limits. See docs/preparation/document-sets.md.
     *
     * @param  list<Document>  $additional
     *
     * @throws TemplateStateException
     */
    private function documentSetOf(Template $template, Document $first, DocumentRevision $revision, array $additional): DocumentSet
    {
        $members = [[$first, $revision]];
        $seen = [(int) $first->getKey() => true];

        foreach ($additional as $document) {
            if (isset($seen[(int) $document->getKey()])) {
                throw TemplateStateException::documentSetInvalid('a document appears in the set more than once.');
            }

            $seen[(int) $document->getKey()] = true;
            $members[] = [$document, $this->reviewRevisionOf($template, $document)];
        }

        if (count($members) > DocumentSet::MAX_DOCUMENTS) {
            throw TemplateStateException::documentSetInvalid('a document set holds at most '.DocumentSet::MAX_DOCUMENTS.' documents.');
        }

        $bytes = array_sum(array_map(static fn (array $member): int => (int) $member[1]->bytes, $members));

        if (count($members) > 1 && $bytes > DocumentSet::MAX_TOTAL_BYTES) {
            throw TemplateStateException::documentSetInvalid('a document set is at most '.intdiv(DocumentSet::MAX_TOTAL_BYTES, 1024 * 1024).' MB.');
        }

        foreach ($members as [$document, $memberRevision]) {
            if (count($members) > 1 && ($memberRevision->page_count === null || $memberRevision->page_count < 1)) {
                throw TemplateStateException::documentSetInvalid('document '.$document->public_id.' has no known page count.');
            }
        }

        $set = DocumentSet::of(array_map(static fn (array $member): array => [
            'revision_id' => (int) $member[1]->getKey(),
            'title' => (string) $member[0]->title,
            'sha256' => $member[1]->sha256,
            'page_count' => max(1, (int) $member[1]->page_count),
        ], $members));

        // Every agreement sent from this version is held to it again when it is created; this
        // refuses the version now rather than every send from it later (issue #298).
        if ($set->totalPages() > DocumentSet::maxPages()) {
            throw TemplateStateException::documentSetInvalid(
                'a document set has at most '.DocumentSet::maxPages().' pages in all, and this one has '.$set->totalPages().'.',
            );
        }

        return $set;
    }

    /**
     * The resolution to store, confirmed against the row actually holding the lock.
     *
     * {@see publish()} resolves before opening the transaction so a PDF parse does not happen under
     * the row lock. A draft can still be edited in between, so the digest of the field set the pass
     * ran against is compared with the locked row's, and a disagreement resolves again — inside
     * the lock this time, because correctness outranks the lock-duration saving and a racing edit is
     * rare.
     *
     * @throws InvalidFieldSchemaException
     * @throws AnchorDocumentUnavailable
     * @throws AnchorResolutionDefect
     */
    private function resolutionFor(TemplateVersion $locked, AnchorResolutionOutcome $prepared): AnchorResolutionOutcome
    {
        if (hash_equals((string) $locked->field_schema_sha256, $prepared->sourceSchemaSha256)) {
            return $prepared;
        }

        return $this->resolveAnchors($locked);
    }

    /**
     * Resolve the version's anchors against the revision it snapshots.
     *
     * Absent optional anchors are reported, not applied: see {@see publish()}. A field set that
     * cannot be placed becomes an {@see InvalidFieldSchemaException}, so publishing answers exactly
     * like drafting does — a 422 carrying every problem at once, each with a stable code and a JSON
     * Pointer to the offending field. The two server failures leave as themselves: neither is
     * something the sender can fix by editing the document.
     *
     * @throws InvalidFieldSchemaException
     * @throws AnchorDocumentUnavailable
     * @throws AnchorResolutionDefect
     */
    private function resolveAnchors(TemplateVersion $version): AnchorResolutionOutcome
    {
        $schema = $version->fieldSchemaDocument();
        $revision = $version->documentRevision;

        if (! $revision instanceof DocumentRevision || $schema->anchoredFields() === []) {
            return AnchorResolutionOutcome::unchanged($schema);
        }

        $set = $version->documentSet();

        try {
            // A document set resolves across every member, on absolute pages (issue #163).
            return $set !== null && $set->isMultiple()
                ? $this->anchors->resolveSet($set, $schema, omitAbsentFields: false)
                : $this->anchors->resolve($revision, $schema, omitAbsentFields: false);
        } catch (AnchorResolutionFailed $failed) {
            throw new InvalidFieldSchemaException($failed->toValidationResult());
        }
    }

    /**
     * Displayed page sizes from a document's preflight report, or null when the report does
     * not carry usable geometry (a document that never parsed, or a factory-made row).
     *
     * A report this application cannot read is not a reason to refuse a draft; it means the
     * page-fit check is not performed, which the validator's messages say.
     */
    private function pageSizesFor(?Document $document): ?PageSizes
    {
        return PreflightPageSizes::of($document);
    }

    /**
     * The recipients/roles list, denormalised out of the field set.
     *
     * Written from the schema and never independently, so the column and the schema cannot
     * disagree. `stage` is the 1-based signing stage from `signing_order`, so the Signing
     * module can read who signs when without parsing the whole field set.
     *
     * @return list<array{id: string, name: string, email: string, role: string|null, stage: int|null}>
     */
    private function recipientsOf(FieldSchemaDocument $schema): array
    {
        return array_map(
            static fn (Recipient $recipient): array => [
                'id' => $recipient->id,
                'name' => $recipient->name,
                'email' => $recipient->email,
                'role' => $recipient->role,
                'stage' => $schema->stageOf($recipient->id),
            ],
            $schema->recipients,
        );
    }

    /** SQLite, MySQL, and MariaDB all report a unique violation as SQLSTATE 23000. */
    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array($e->getCode(), ['23000', '23505'], true);
    }
}
