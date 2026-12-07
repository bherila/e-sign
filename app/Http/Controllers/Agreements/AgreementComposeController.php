<?php

declare(strict_types=1);

namespace App\Http\Controllers\Agreements;

use App\Domain\Contracts\Enums\InstrumentKind;
use App\Domain\Contracts\Models\Contract;
use App\Domain\Identity\Enums\WorkspacePermission;
use App\Domain\Identity\Models\Workspace;
use App\Domain\Integration\Native\EnvelopeService;
use App\Domain\Integration\Native\EnvelopeValueReader;
use App\Domain\Integration\Native\FieldValueView;
use App\Domain\Preparation\Drafting\DraftFormat;
use App\Domain\Preparation\Drafting\DraftRenderer;
use App\Domain\Preparation\Templates\Models\Template;
use App\Domain\Preparation\Templates\Models\TemplateVersion;
use App\Domain\Preparation\Templates\TemplateService;
use App\Domain\Signing\Envelopes\EnvelopeSourceSnapshot;
use App\Domain\Signing\Envelopes\EnvelopeState;
use App\Domain\Signing\Exceptions\SendPreconditionsFailed;
use App\Domain\Signing\Models\Envelope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Agreements\ComposeAgreementRequest;
use App\Http\Requests\Agreements\ManageAgreementRequest;
use App\Http\Requests\Agreements\StoreAgreementRequest;
use App\Http\Requests\Agreements\UpdateAgreementRequest;
use App\Http\Resources\Api\V1\EnvelopeResource;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starting an agreement, and correcting a draft, from the sender's pages.
 *
 * Creation and correction are {@see EnvelopeService}'s, exactly as for the native API, with the
 * signed-in person as the envelope's creator and the audit actor. "Create and send" is two
 * calls, create then send, so when the send gate refuses, the draft is kept and the answer says
 * so with every problem, instead of discarding what the sender entered.
 */
class AgreementComposeController extends Controller
{
    use RespondsWithDomainErrors;

    public function __construct(
        private readonly EnvelopeService $envelopes,
        private readonly EnvelopeValueReader $values,
        private readonly TemplateService $templates,
        private readonly DraftRenderer $drafting,
    ) {}

    public function create(ComposeAgreementRequest $request): View
    {
        $workspace = $request->workspace();
        $page = $this->page($workspace, $request);
        $contract = $this->contractToSendAgainst($request, $workspace);

        // An uploaded PDF or a rendered draft goes through the editor and comes back by this
        // URL; it carries the contract, or the agreement would return as one of its own.
        if ($contract !== null) {
            $page['urls']['resume'] .= '&contract='.rawurlencode($contract['id']);
        }

        return view('agreements.compose', [
            'title' => 'New agreement',
            'page' => $page + [
                'mode' => 'create',
                'preselectTemplate' => is_string($request->query('template')) ? $request->query('template') : null,
                'oneOffTemplate' => is_string($request->query('oneoff')) ? $request->query('oneoff') : null,
                'contract' => $contract,
            ],
        ]);
    }

    public function store(StoreAgreementRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $this->envelopes->create(
                $request->workspace(),
                $request->envelopeInput(),
                null,
                $request->currentUser(),
            );

            $this->retireOneOffTemplate($request, $envelope);

            return $this->afterSave($request, $envelope, $request->sendNow(), Response::HTTP_CREATED);
        });
    }

    public function edit(ManageAgreementRequest $request): View|Response
    {
        $envelope = $request->envelope();
        $workspace = $request->workspace();

        if ($envelope->state !== EnvelopeState::Draft) {
            return redirect()->route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id]);
        }

        return view('agreements.compose', [
            'title' => 'Edit draft',
            'page' => $this->page($workspace, $request) + [
                'mode' => 'edit',
                'draft' => [
                    'envelope' => EnvelopeResource::make($envelope)->forConsoleViewer($request->currentUser(), $workspace)->resolve($request),
                    'fieldSchema' => $envelope->fieldSchema()->toArray(),
                    'values' => $this->senderValues($envelope),
                    'updateUrl' => route('agreements.update', ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id]),
                    'detailUrl' => route('agreements.show', ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id]),
                ],
            ],
        ]);
    }

    public function update(UpdateAgreementRequest $request): JsonResponse
    {
        return $this->answering(function () use ($request): JsonResponse {
            $envelope = $this->envelopes->updateDraft(
                $request->envelope(),
                $request->prefills(),
                $request->recipientCorrections(),
                null,
                $request->currentUser(),
            );

            return $this->afterSave($request, $envelope, $request->sendNow(), Response::HTTP_OK);
        });
    }

    /**
     * The contract named by `?contract=`, when the agreement is being prepared from a contract's
     * page as an amendment, renewal, termination or notice of it. Offered only to someone who may
     * write contracts; anyone else simply starts an agreement of its own.
     *
     * @return array{id: string, title: string, reference: string|null, kinds: list<array{value: string, label: string}>}|null
     */
    private function contractToSendAgainst(ComposeAgreementRequest $request, Workspace $workspace): ?array
    {
        $id = $request->query('contract');

        if (! is_string($id) || $id === '' || ! $request->can(WorkspacePermission::ManageContracts)) {
            return null;
        }

        $contract = Contract::query()->where('workspace_id', $workspace->getKey())->where('public_id', $id)->first();

        if ($contract === null) {
            return null;
        }

        return [
            'id' => $contract->public_id,
            'title' => $contract->title,
            'reference' => $contract->reference,
            'kinds' => array_map(
                static fn (InstrumentKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
                InstrumentKind::SENDABLE_AGAINST,
            ),
        ];
    }

    /**
     * The upload flow builds a one-off template so the PDF can use the field editor. Once the
     * agreement has copied it, the template is retired so it does not crowd the library; it is
     * not deleted, and a template author can restore it to reuse it.
     */
    private function retireOneOffTemplate(StoreAgreementRequest $request, Envelope $envelope): void
    {
        if (! $request->oneOff() || $envelope->source_template_version_id === null
            || ! $request->can(WorkspacePermission::CreateTemplates)) {
            return;
        }

        $template = TemplateVersion::query()
            ->where('public_id', $envelope->source_template_version_id)
            ->first()?->template;

        if ($template instanceof Template && $template->workspace_id === $request->workspace()->getKey() && $template->retired_at === null) {
            $this->templates->setRetired($template, $request->currentUser(), true);
        }
    }

    /**
     * Send when asked to, and say where the agreement now is. A refused send keeps the draft
     * and answers 422 with every problem and the draft's address, so the page can show both.
     */
    private function afterSave(Request $request, Envelope $envelope, bool $send, int $status): JsonResponse
    {
        $workspace = $envelope->workspace()->firstOrFail();
        $ids = ['workspace' => $workspace->public_id, 'envelope' => $envelope->public_id];

        if ($send) {
            try {
                $envelope = $this->envelopes->send($envelope);
            } catch (SendPreconditionsFailed $refused) {
                return response()->json([
                    'error' => [
                        'code' => 'send_preconditions_failed',
                        'message' => 'The draft was saved, but it cannot be sent yet.',
                        'details' => [
                            'problems' => $refused->problems,
                            'draft_url' => route('agreements.show', $ids),
                            // Where the sender corrects and sends the kept draft, so a retry
                            // never creates a second one.
                            'edit_url' => route('agreements.edit', $ids),
                        ],
                    ],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        return response()->json([
            'envelope' => EnvelopeResource::make($envelope)->forConsoleViewer($request->user(), $workspace)->resolve($request),
            'url' => route('agreements.show', $ids),
        ], $status);
    }

    /**
     * What the sender has already filled in, by field id. Recipients' own answers are not the
     * sender's to edit and are not offered (a draft has none, but the rule does not depend on it).
     *
     * @return array<string, mixed>
     */
    private function senderValues(Envelope $envelope): array
    {
        $values = [];

        foreach ($this->values->read($envelope, false) as $view) {
            /** @var FieldValueView $view */
            if ($view->source === 'sender' && $view->value !== null) {
                $values[$view->fieldId] = $view->value;
            }
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function page(Workspace $workspace, Request $request): array
    {
        $ids = ['workspace' => $workspace->public_id];

        return [
            'workspace' => ['publicId' => $workspace->public_id, 'name' => $workspace->name],
            'defaults' => [
                'expiresInHours' => EnvelopeSourceSnapshot::DEFAULT_EXPIRATION_HOURS,
                'requireOtp' => $workspace->require_otp,
                'allowDecline' => $workspace->allow_decline,
                'showSaveForLater' => $workspace->show_save_for_later,
            ],
            'urls' => [
                'list' => route('agreements.index', $ids),
                'store' => route('agreements.store', $ids),
                'templates' => route('templates.index', $ids),
                'template' => route('templates.show', $ids + ['template' => '__TEMPLATE__']),
                'version' => route('templates.versions.show', $ids + ['template' => '__TEMPLATE__', 'version' => '__VERSION__']),
                'documents' => route('documents.store', $ids),
                'templatesStore' => route('templates.store', $ids),
                'versions' => route('templates.versions.store', $ids + ['template' => '__TEMPLATE__']),
                'publish' => route('templates.versions.publish', $ids + ['template' => '__TEMPLATE__', 'version' => '__VERSION__']),
                'editor' => route('editor.show', $ids + ['template' => '__TEMPLATE__', 'version' => '__VERSION__']),
                'resume' => route('agreements.create', $ids).'?oneoff=__TEMPLATE__',
                'drafts' => route('drafts.index', $ids),
                'draftsStore' => route('drafts.store', $ids),
                'draft' => route('drafts.update', $ids + ['draft' => '__DRAFT__']),
                'draftsPreview' => route('drafts.preview', $ids),
                'draftsRender' => route('drafts.render', $ids),
            ],
            // Markdown and LaTeX drafting is offered only where it is switched on and its
            // engines are installed (docs/preparation/drafting.md).
            'drafting' => [
                'formats' => array_values(array_map(
                    static fn (DraftFormat $format): string => $format->value,
                    array_filter(DraftFormat::cases(), fn (DraftFormat $format): bool => $this->drafting->supports($format)),
                )),
            ],
        ];
    }
}
