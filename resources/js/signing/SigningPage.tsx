import { useCallback, useEffect, useMemo, useReducer, useRef, useState } from "react";

import { type FieldDefinition, type FieldSchemaDocument, parseFieldSchema } from "@/schema/fieldSchema";

import { isStaleReview, saveValues, SigningApiError } from "./api";
import { ConsentPanel } from "./ConsentPanel";
import { DocumentReview } from "./DocumentReview";
import { postSigningEvent } from "./embedEvents";
import { FieldEntry } from "./FieldEntry";
import {
  fieldEntryReducer,
  initialFieldEntryState,
  missingFieldIds,
  pendingSave,
  readyToSign,
} from "./fieldEntryReducer";
import type { SigningPayload } from "./types";

/**
 * The signer's whole page: the document, the fields they own, and the decision.
 *
 * Laid out as one column in reading order — read it, fill it in, then agree — rather than as
 * a document pane beside a form. On a 375px phone a two-pane layout collapses into one anyway
 * and the collapse decides the order for you; deciding it deliberately means the order is the
 * same on every screen, and it is the order the act itself has: nobody agrees to a contract
 * before reading it.
 *
 * ## Saving
 *
 * Values are saved explicitly and the accept button stays disabled until every one of them
 * has landed. Autosaving on every keystroke was the alternative and is worse here: each save
 * bumps the envelope version, which invalidates every other party's in-flight review
 * (docs/signing/state-machine.md), so a signer typing a paragraph into a text field would
 * force everybody else to re-read the agreement a hundred times.
 *
 * `readyToSign` is what enforces the important half of that. The server binds an acceptance
 * to the values it holds, so signing with an unsaved edit on screen would bind somebody to a
 * document that differs from the one in front of them. Inputs stay editable during a save; an
 * edit made to a field while its save is in flight keeps that field unsaved (the reducer's
 * edit generations), so the acknowledgement of the older value does not enable signing.
 *
 * Every save quotes the review the page is displaying. If the agreement changed since the page
 * loaded, the server refuses the save as a stale review and returns no review to adopt; the page
 * then says so, keeps assent and saving disabled, and offers a reload, which shows the current
 * terms and asks for a fresh review.
 *
 * ## The document has to be on screen
 *
 * Assent is also disabled until `DocumentReview` reports that every page is displayed. A
 * document that failed to load, or a page that failed to render, is one the signer has not
 * been shown; the review offers a retry in place.
 *
 * ## Where the authority is
 *
 * Nowhere here. Ownership, eligibility, types, image re-encoding, the freeze, and the
 * staleness check are all server-side, and every one of them refuses independently of what
 * this component believes. What this component owes the signer is that the page in front of
 * them describes what will happen — not that it can prevent anything.
 */
export interface SigningPageProps {
  payload: SigningPayload;
}

export function SigningPage({ payload }: SigningPageProps) {
  const [state, dispatch] = useReducer(
    fieldEntryReducer,
    initialFieldEntryState(payload.values, payload.own_field_ids, payload.reviewed),
  );
  const entries = useRef<Map<string, HTMLDivElement>>(new Map());

  const schema = useMemo<FieldSchemaDocument | null>(() => {
    try {
      return parseFieldSchema(payload.field_schema);
    } catch {
      return null;
    }
  }, [payload.field_schema]);

  const ownFields = useMemo<FieldDefinition[]>(
    () =>
      (schema?.fields ?? []).filter((field) => payload.own_field_ids.includes(field.id)),
    [schema, payload.own_field_ids],
  );

  const [finishingLater, setFinishingLater] = useState(false);
  const [documentAvailable, setDocumentAvailable] = useState(false);
  const announcedStart = useRef(false);

  // The embedding contract (docs/signing/embedded-events.md): a no-op unless the deployment
  // allowlisted an origin. Ids and a count only — never an address or a value.
  const announce = useCallback(
    (detail: Omit<Parameters<typeof postSigningEvent>[0], "envelope_id" | "recipient_id">): void => {
      postSigningEvent({ ...detail, envelope_id: payload.envelope.id, recipient_id: payload.recipient.id });
    },
    [payload.envelope.id, payload.recipient.id],
  );

  const announcedLoad = useRef(false);

  useEffect(() => {
    // Once per page load, including under StrictMode's double-invoked effects.
    if (!announcedLoad.current) {
      announcedLoad.current = true;
      announce({ type: "signing.loaded", total_fields: ownFields.length });
    }
  }, [announce, ownFields.length]);

  const requiredFieldIds = useMemo<string[]>(
    () => ownFields.filter((field) => field.required).map((field) => field.id),
    [ownFields],
  );

  const save = useCallback(async (): Promise<void> => {
    if (state.stale || state.saving) {
      return;
    }

    // One snapshot: the values sent, the generation of each, and the review they are quoted
    // against all describe the same moment.
    const pending = pendingSave(state);

    if (Object.keys(pending.values).length === 0 && pending.clear.length === 0) {
      return;
    }

    dispatch({ type: "save_started", generations: pending.generations });

    try {
      const result = await saveValues(
        payload.urls.values,
        payload.csrf_token,
        pending.values,
        pending.reviewed,
        pending.clear,
      );
      dispatch({ type: "save_succeeded", fieldIds: result.field_ids, reviewed: result.reviewed });
    } catch (cause) {
      if (isStaleReview(cause)) {
        announce({ type: "signing.error", code: "review_stale" });
        dispatch({
          type: "save_stale",
          message:
            "This agreement was changed after you opened it, so nothing was saved and you cannot sign this version. Reload the page to read the current version. Anything you had not saved will need to be entered again.",
        });

        return;
      }

      announce({ type: "signing.error", code: "save_failed" });
      dispatch({
        type: "save_failed",
        message:
          cause instanceof SigningApiError
            ? cause.message
            : "Your changes could not be saved. Nothing has been lost — try again.",
      });
    }
  }, [payload.urls.values, payload.csrf_token, state, announce]);

  const focusField = useCallback((fieldId: string): void => {
    const element = entries.current.get(fieldId);

    element?.scrollIntoView({ block: "center" });
    element?.querySelector<HTMLElement>("input, textarea, button")?.focus();
  }, []);

  if (schema === null) {
    return (
      <p className="text-destructive rounded-md border border-destructive/40 p-4 text-sm" role="alert">
        This agreement's field layout could not be read, so the page cannot show you what you
        are being asked to complete. Nothing has been signed. Reload the page, and tell the
        sender if it happens again.
      </p>
    );
  }

  const missing = missingFieldIds(state, requiredFieldIds);
  // "Finish later" saves what is unsaved and then says how to come back. Values already
  // persist on every save, so there is no separate draft to keep (issue #165).
  const finishedForNow =
    finishingLater && !state.saving && state.dirty.length === 0 && state.error === null;
  const ready = readyToSign(state, requiredFieldIds) && documentAvailable;
  // An approver approves rather than signs (issue #169). Wording only: what this person may
  // do is decided by the server.
  const approving = payload.recipient.designation === "approver";

  return (
    <div>
      <header>
        <h1 className="text-2xl font-semibold tracking-tight">{payload.envelope.title}</h1>
        <p className="text-muted-foreground mt-1 text-sm">
          Sent by {payload.envelope.sender}. You are {approving ? "approving" : "signing"} as{" "}
          {payload.recipient.name}.
        </p>
        <ul className="text-muted-foreground mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs">
          {payload.parties.map((party) => (
            <li key={party.schema_recipient_id}>
              {party.name}
              {party.role === null ? "" : ` (${party.role})`}
              {party.designation === "signer" ? "" : `, ${party.designation}`}
              {party.is_you ? " — you" : ""} · {party.state}
            </li>
          ))}
        </ul>
      </header>

      <section className="mt-8" aria-label="The agreement">
        <DocumentReview
          payload={payload}
          fields={schema.fields}
          values={state.values}
          ownFieldIds={payload.own_field_ids}
          onFocusField={focusField}
          onAvailabilityChange={setDocumentAvailable}
        />
      </section>

      <section className="mt-10" aria-label="What you need to complete">
        <h2 className="text-xl font-semibold tracking-tight">What you need to complete</h2>

        {ownFields.length === 0 ? (
          <p className="mt-4 text-sm">
            There is nothing for you to fill in on this agreement — only your{" "}
            {approving ? "approval" : "signature"} is being asked for below.
          </p>
        ) : (
          <div className="mt-4 space-y-6">
            {ownFields.map((field) => (
              <div
                key={field.id}
                ref={(element) => {
                  if (element === null) {
                    entries.current.delete(field.id);
                  } else {
                    entries.current.set(field.id, element);
                  }
                }}
              >
                <FieldEntry
                  field={field}
                  value={state.values[field.id] ?? null}
                  recipientName={payload.recipient.name}
                  maxSignatureBytes={payload.limits.max_signature_image_bytes}
                  onChange={(value) => {
                    if (!announcedStart.current) {
                      announcedStart.current = true;
                      announce({ type: "signing.started" });
                    }

                    dispatch({ type: "set", fieldId: field.id, value });
                  }}
                />
              </div>
            ))}
          </div>
        )}

        {payload.service_supplied_field_ids.length === 0 ? null : (
          <p className="text-muted-foreground mt-4 text-xs">
            The date you {approving ? "approved" : "signed"} is recorded by the service from its
            own clock when you agree, and is not something you or the sender can type.
          </p>
        )}

        {state.error === null && !state.stale ? null : (
          <div className="text-destructive mt-4 rounded-md border border-destructive/40 p-3 text-sm" role="alert">
            <p>
              {state.error ??
                "This agreement changed after this page loaded. Reload to review the current version before saving or signing."}
            </p>
            {state.stale ? (
              <a
                href={payload.urls.reload}
                className="mt-3 inline-flex min-h-11 items-center justify-center rounded-md border border-black/20 px-4 text-base font-medium text-foreground dark:border-white/20"
              >
                Reload and review the current version
              </a>
            ) : null}
          </div>
        )}

        <div className="mt-6 flex flex-col gap-3 sm:flex-row sm:items-center">
          <button
            type="button"
            onClick={() => void save()}
            disabled={state.saving || state.stale || state.dirty.length === 0}
            className="inline-flex min-h-11 items-center justify-center rounded-md border border-black/20 px-4 text-base font-medium disabled:opacity-50 dark:border-white/20"
          >
            {state.saving ? "Saving…" : "Save what I have filled in"}
          </button>

          {payload.buttons.show_save_for_later ? (
            <button
              type="button"
              onClick={() => {
                setFinishingLater(true);
                void save();
              }}
              disabled={state.saving || state.stale}
              className="inline-flex min-h-11 items-center justify-center rounded-md border border-black/20 px-4 text-base font-medium disabled:opacity-50 dark:border-white/20"
            >
              Save and finish later
            </button>
          ) : null}

          <p className="text-muted-foreground text-sm" aria-live="polite">
            {state.dirty.length > 0
              ? `${state.dirty.length} unsaved ${state.dirty.length === 1 ? "change" : "changes"}.`
              : "Everything you have filled in is saved."}
          </p>
        </div>

        {finishedForNow ? (
          <p className="mt-4 rounded-md border border-black/10 p-3 text-sm dark:border-white/10" role="status">
            Your entries are saved and nothing has been signed. You can close this page. To
            finish, come back to it on this device while your signing session lasts, or ask the
            sender to send you a new signing link.
          </p>
        ) : null}
      </section>

      <ConsentPanel
        payload={payload}
        reviewed={state.reviewed}
        ready={ready}
        blockedReason={blockedReason({
          stale: state.stale,
          documentAvailable,
          unsaved: state.dirty.length,
          saving: state.saving,
          missing: missing.length,
          approving,
        })}
      />
    </div>
  );
}

interface BlockedReasonInput {
  stale: boolean;
  documentAvailable: boolean;
  unsaved: number;
  saving: boolean;
  missing: number;
  approving: boolean;
}

function blockedReason({
  stale,
  documentAvailable,
  unsaved,
  saving,
  missing,
  approving,
}: BlockedReasonInput): string | null {
  const acting = approving ? "approving" : "signing";

  if (stale) {
    return `This agreement has changed. Reload the page and read the current version before ${acting}.`;
  }

  if (!documentAvailable) {
    return `The whole agreement has to be displayed above before ${acting}.`;
  }

  if (missing > 0) {
    return `Complete the ${missing} remaining required ${missing === 1 ? "field" : "fields"} above before ${acting}.`;
  }

  if (unsaved > 0 || saving) {
    return approving
      ? "Save your changes before approving, so what you approve is what you filled in."
      : "Save your changes before signing, so what you sign is what you filled in.";
  }

  return null;
}
