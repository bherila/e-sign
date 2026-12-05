<?php

declare(strict_types=1);

namespace App\Domain\Preparation\Drafting;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Preparation\Documents\DocumentIntake;
use App\Domain\Preparation\Documents\Models\Document;
use App\Domain\Preparation\Drafting\Models\DocumentDraft;
use App\Models\User;

/**
 * A draft, rendered and taken in as a document someone can be asked to sign.
 *
 * Rendering makes bytes (DraftRenderer); this hands them to the same intake an upload goes
 * through, with the person who rendered it as the uploader, so the PDF gets the same preflight,
 * review revision and storage as any other. From there it is an ordinary document: placed,
 * sent and sealed exactly like an uploaded one.
 *
 * The audit trail records where the document came from: the draft (when it was a saved one),
 * the format and engine, the variable names, and the digest of the rendered bytes. Not the
 * values: they are printed in the document itself, which is what gets signed and sealed.
 */
final readonly class DraftDocuments
{
    public function __construct(
        private DraftRenderer $renderer,
        private DocumentIntake $intake,
        private AuditRecorder $audit,
    ) {}

    /**
     * @param  array<string, string>  $values
     *
     * @throws DraftRenderFailed
     */
    public function toDocument(
        Workspace $workspace,
        User $user,
        DraftFormat $format,
        string $source,
        array $values,
        string $title,
        ?DocumentDraft $draft = null,
    ): Document {
        $rendered = $this->renderer->render($format, $source, $values);
        $actor = AuditActor::user($user);

        $document = $this->intake->intakeBytes($workspace, $rendered->bytes, $title, $actor, uploader: $user);

        $this->audit->record($actor, 'preparation.document_drafted', $document, [
            'workspace_id' => $workspace->public_id,
            'draft_id' => $draft?->public_id,
            'format' => $format->value,
            'engine' => $rendered->engine->value,
            'variables' => array_keys($values),
            'rendered_sha256' => $rendered->sha256(),
        ]);

        return $document;
    }
}
