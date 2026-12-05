<?php

declare(strict_types=1);

namespace App\Http\Controllers\Drafting;

use App\Domain\Identity\Audit\AuditActor;
use App\Domain\Identity\Audit\AuditRecorder;
use App\Domain\Preparation\Contracts\DocumentReadUnavailable;
use App\Domain\Preparation\Documents\DocumentStatus;
use App\Domain\Preparation\Drafting\DraftDocuments;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftRenderer;
use App\Domain\Preparation\Drafting\DraftRenderFailed;
use App\Domain\Preparation\Drafting\Models\DocumentDraft;
use App\Http\Controllers\Controller;
use App\Http\Requests\Drafting\ReadDraftRequest;
use App\Http\Requests\Drafting\RenderDraftRequest;
use App\Http\Requests\Drafting\SaveDraftRequest;
use App\Http\Resources\Documents\DocumentResource;
use App\Http\Resources\Drafting\DocumentDraftResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Saved drafts, previews, and drafts rendered into documents (docs/preparation/drafting.md).
 *
 * Every action takes a Form Request that has resolved the workspace inside the caller's
 * memberships and checked the workspace permission, as the document routes do.
 */
class DraftController extends Controller
{
    public function __construct(
        private readonly DraftRenderer $renderer,
        private readonly AuditRecorder $audit,
    ) {}

    public function index(ReadDraftRequest $request): JsonResponse
    {
        $drafts = DocumentDraft::query()
            ->inWorkspace($request->workspace())
            ->with(['creator', 'editor'])
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return response()->json([
            'drafts' => DocumentDraftResource::collection($drafts)->toArray($request),
            'formats' => $this->formats(),
        ]);
    }

    public function show(ReadDraftRequest $request): JsonResponse
    {
        return (new DocumentDraftResource($request->draft()->load(['creator', 'editor'])))->response($request);
    }

    public function store(SaveDraftRequest $request): JsonResponse
    {
        $user = $request->currentUser();

        $draft = DocumentDraft::query()->create([
            'workspace_id' => $request->workspace()->getKey(),
            'name' => trim((string) $request->input('name')),
            'format' => (string) $request->input('format'),
            'source' => (string) $request->input('source'),
            'created_by' => $user->getKey(),
            'updated_by' => $user->getKey(),
        ]);

        $this->audit->record(AuditActor::user($user), 'preparation.draft_created', $draft, [
            'workspace_id' => $request->workspace()->public_id,
            'format' => $draft->format->value,
        ]);

        return (new DocumentDraftResource($draft->load(['creator', 'editor'])))->response($request)->setStatusCode(201);
    }

    public function update(SaveDraftRequest $request): JsonResponse
    {
        $draft = $request->draft();
        $user = $request->currentUser();

        $draft->fill(array_filter([
            'name' => $request->has('name') ? trim((string) $request->input('name')) : null,
            'format' => $request->input('format'),
            'source' => $request->input('source'),
        ], static fn (mixed $value): bool => $value !== null));
        $changed = array_keys($draft->getDirty());
        $draft->updated_by = $user->getKey();
        $draft->save();

        $this->audit->record(AuditActor::user($user), 'preparation.draft_updated', $draft, [
            'workspace_id' => $request->workspace()->public_id,
            'changed' => $changed,
        ]);

        return (new DocumentDraftResource($draft->load(['creator', 'editor'])))->response($request);
    }

    /**
     * Soft-deleted: documents made from it never pointed at it, so nothing else changes.
     */
    public function destroy(SaveDraftRequest $request): Response
    {
        $draft = $request->draft();
        $draft->delete();

        $this->audit->record(AuditActor::user($request->currentUser()), 'preparation.draft_deleted', $draft, [
            'workspace_id' => $request->workspace()->public_id,
        ]);

        return response()->noContent();
    }

    /**
     * The rendered PDF, shown and not kept: nothing is stored and no document is made.
     */
    public function preview(RenderDraftRequest $request): Response|JsonResponse
    {
        try {
            $rendered = $this->renderer->render($request->draftFormat(), $request->draftSource(), $request->draftValues());
        } catch (DraftRenderFailed $failed) {
            return $this->refusal($failed);
        }

        return response($rendered->bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="preview.pdf"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The draft, rendered and taken in as a document: 201 with the document, or 422 with the
     * preflight's reasons, exactly as an upload answers (DocumentController::store).
     */
    public function render(RenderDraftRequest $request, DraftDocuments $documents): JsonResponse
    {
        try {
            $document = $documents->toDocument(
                $request->workspace(),
                $request->currentUser(),
                $request->draftFormat(),
                $request->draftSource(),
                $request->draftValues(),
                $request->documentTitle(),
                $request->savedDraft(),
            );
        } catch (DraftRenderFailed $failed) {
            return $this->refusal($failed);
        } catch (DocumentReadUnavailable $unavailable) {
            report($unavailable);

            return response()->json(['message' => $unavailable->publicMessage(), 'code' => $unavailable->code()], 503);
        }

        $document->load(['revisions', 'workspace', 'uploader']);
        $resource = (new DocumentResource($document))->toArray($request);

        if ($document->status === DocumentStatus::PreflightFailed) {
            return response()->json([
                'message' => 'The rendered PDF was not accepted for preparation.',
                'errors' => $document->rejectionFindings(),
                'document' => $resource,
            ], 422);
        }

        return response()->json($resource, 201);
    }

    /**
     * A refusal as `{message, code, details}`. An engine that is off or missing is the
     * deployment's, so 503; everything else is about the draft or its values, so 422.
     */
    private function refusal(DraftRenderFailed $failed): JsonResponse
    {
        return response()->json([
            'message' => $failed->getMessage(),
            'code' => $failed->reason,
            'details' => $failed->details === [] ? null : $failed->details,
        ], $failed->reason === DraftRenderFailed::ENGINE_UNAVAILABLE ? 503 : 422);
    }

    /**
     * @return list<string>
     */
    private function formats(): array
    {
        return array_values(array_map(
            static fn (DraftFormat $format): string => $format->value,
            array_filter(DraftFormat::cases(), fn (DraftFormat $format): bool => $this->renderer->supports($format)),
        ));
    }
}
