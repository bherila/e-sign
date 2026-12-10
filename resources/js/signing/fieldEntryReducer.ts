/**
 * The signing form's state, as one reducer.
 *
 * A signing page has more moving parts than it looks: values the signer is typing, values
 * other parties already supplied, which of their own edits have reached the server, whether a
 * save is in flight, and the review digest the acceptance will be bound to. Spreading those
 * across half a dozen `useState` calls is how a page ends up letting somebody sign with an
 * unsaved edit on screen — the form looks complete and the database disagrees.
 *
 * Two rules are worth stating because they are the ones a test pins:
 *
 * 1. **A field the signer does not own cannot be changed here.** The server enforces
 *    ownership regardless (`EnvelopeStateMachine::submitValues()`, docs/ARCHITECTURE.md
 *    invariant 1), so this is not the security boundary — it is what stops the *displayed*
 *    document diverging from the one that will be submitted, which would be its own kind of
 *    lie.
 * 2. **`reviewed` only ever comes from the server.** It is refreshed by a successful save and
 *    by nothing else. Recomputing it on the client would satisfy the staleness check and
 *    defeat its entire purpose. A save the server refuses as a stale review (the agreement
 *    changed since the page loaded) leaves it untouched and marks the page `stale`: the page
 *    must reload and show the current terms, never adopt a review of terms it has not shown.
 *
 * And one about saves racing edits. Inputs stay editable while a save is in flight, so a field
 * can be changed again before the server acknowledges the value that was sent. Every edit
 * bumps that field's `generations` counter, the save records the generation it sent, and an
 * acknowledgement clears a field's dirty mark only if its generation has not moved since. An
 * acknowledgement of `1000` must not mark a field now showing `10000` as saved.
 */

import type { FieldValue, ReviewedState } from "./types";

export interface FieldEntryState {
  /** Every value on the agreement, the signer's own and everybody else's. */
  values: Readonly<Record<string, FieldValue>>;
  /** Field ids this recipient may write. Fixed for the life of the page. */
  ownFieldIds: readonly string[];
  /** Own fields edited since the last successful save, in the order they were first edited. */
  dirty: readonly string[];
  /** Per field, how many edits it has had on this page. Only ever increases. */
  generations: Readonly<Record<string, number>>;
  /** The generation of each field the in-flight save sent; `null` when nothing is in flight. */
  inFlight: Readonly<Record<string, number>> | null;
  saving: boolean;
  error: string | null;
  /**
   * The server refused a save because the agreement changed after this page loaded. Nothing
   * on the page may be saved or signed until it is reloaded and the current terms are shown.
   */
  stale: boolean;
  reviewed: ReviewedState;
}

export type FieldEntryAction =
  | { type: "set"; fieldId: string; value: FieldValue }
  | { type: "save_started"; generations: Readonly<Record<string, number>> }
  | { type: "save_succeeded"; fieldIds: readonly string[]; reviewed: ReviewedState }
  | { type: "save_failed"; message: string }
  | { type: "save_stale"; message: string }
  | { type: "dismiss_error" };

export function initialFieldEntryState(
  values: Record<string, FieldValue>,
  ownFieldIds: readonly string[],
  reviewed: ReviewedState,
): FieldEntryState {
  return {
    values: { ...values },
    ownFieldIds: [...ownFieldIds],
    dirty: [],
    generations: {},
    inFlight: null,
    saving: false,
    error: null,
    stale: false,
    reviewed,
  };
}

export function fieldEntryReducer(
  state: FieldEntryState,
  action: FieldEntryAction,
): FieldEntryState {
  switch (action.type) {
    case "set": {
      if (!state.ownFieldIds.includes(action.fieldId)) {
        // Not an error the signer needs to see: no control on the page can produce it, so
        // reaching here means a bug, and the safe response is to change nothing.
        return state;
      }

      const current = state.values[action.fieldId] ?? null;
      const next = action.value;

      if (current === next) {
        // Re-selecting the same option, or a controlled input echoing its own value, is not
        // an edit. Marking it dirty would make the Save button light up for nothing and would
        // resubmit a value the server already has.
        return state;
      }

      return {
        ...state,
        values: { ...state.values, [action.fieldId]: next },
        dirty: state.dirty.includes(action.fieldId)
          ? state.dirty
          : [...state.dirty, action.fieldId],
        generations: {
          ...state.generations,
          [action.fieldId]: (state.generations[action.fieldId] ?? 0) + 1,
        },
        // An edit invalidates the last failure: the signer has done something about it. Not a
        // stale review, though: only a reload with the current terms answers that.
        error: state.stale ? state.error : null,
      };
    }

    case "save_started":
      return { ...state, saving: true, error: null, inFlight: { ...action.generations } };

    case "save_succeeded": {
      // Only fields the server confirms, *and* that have not been edited since they were sent,
      // are cleared. An edit made while the request was in flight — to another field or to the
      // same one — is still unsaved, and dropping it from `dirty` here is exactly how a page
      // comes to believe it has persisted something it has not.
      const confirmed = new Set(action.fieldIds);
      const sent = state.inFlight ?? {};
      const saved = (fieldId: string): boolean =>
        confirmed.has(fieldId) &&
        sent[fieldId] !== undefined &&
        sent[fieldId] === (state.generations[fieldId] ?? 0);

      return {
        ...state,
        saving: false,
        inFlight: null,
        error: null,
        dirty: state.dirty.filter((fieldId) => !saved(fieldId)),
        reviewed: action.reviewed,
      };
    }

    case "save_failed":
      // `dirty` is untouched: the values are still only in the browser, and the next save has
      // to send them again.
      return { ...state, saving: false, inFlight: null, error: action.message };

    case "save_stale":
      // Nothing was written and no review came back. `reviewed` stays what the page displayed,
      // and `stale` holds the page closed until it is reloaded with the current terms.
      return { ...state, saving: false, inFlight: null, error: action.message, stale: true };

    case "dismiss_error":
      return { ...state, error: null };

    default:
      return state;
  }
}

/** Whether a value counts as supplied. Empty strings and `false` are not. */
export function hasValue(value: FieldValue): boolean {
  if (value === null) {
    return false;
  }

  if (typeof value === "boolean") {
    return value;
  }

  return value.trim() !== "";
}

/** Ids among `fieldIds` that still have no value. */
export function missingFieldIds(
  state: FieldEntryState,
  fieldIds: readonly string[],
): string[] {
  return fieldIds.filter((fieldId) => !hasValue(state.values[fieldId] ?? null));
}

/**
 * Whether the signer may be offered the accept button.
 *
 * Everything required has a value *and* nothing is waiting to be saved. The second half is
 * the one that matters: the server binds the acceptance to the values it holds, so signing
 * with an unsaved edit on screen would bind the signer to a document that differs from the
 * one in front of them.
 */
export function readyToSign(
  state: FieldEntryState,
  requiredFieldIds: readonly string[],
): boolean {
  return (
    !state.stale &&
    !state.saving &&
    state.dirty.length === 0 &&
    missingFieldIds(state, requiredFieldIds).length === 0
  );
}

/**
 * Whether an edited value is sent as a clear rather than as a value.
 *
 * `null` (an emptied box, a cleared signature pad) and a string of nothing but spaces are not
 * values: the server refuses `null` and would trim the spaces to nothing. Both mean "this box
 * is empty", which the save says with `clear`. An unticked checkbox is different — `false` is
 * stored as the answer it is.
 */
function isCleared(value: FieldValue): boolean {
  return value === null || (typeof value === "string" && value.trim() === "");
}

/**
 * The values to send: the signer's own, only the ones that changed, and only those that hold
 * something. Emptied fields go in `pendingClears` instead.
 *
 * Sending everything they own would rewrite untouched fields on every save, bumping the
 * envelope version and invalidating other parties' reviews for no reason.
 */
export function pendingValues(state: FieldEntryState): Record<string, Exclude<FieldValue, null>> {
  const pending: Record<string, Exclude<FieldValue, null>> = {};

  for (const fieldId of state.dirty) {
    const value = state.values[fieldId] ?? null;

    if (value !== null && !isCleared(value)) {
      pending[fieldId] = value;
    }
  }

  return pending;
}

/** The changed fields the signer emptied, in the order they were first edited. */
export function pendingClears(state: FieldEntryState): string[] {
  return state.dirty.filter((fieldId) => isCleared(state.values[fieldId] ?? null));
}

/**
 * Everything one save sends, captured from one state: the changed values, the fields emptied,
 * the generation of each, and the review the page is displaying.
 *
 * Taken together so the generations recorded by `save_started` describe exactly the values in
 * the request, and the review is the one the request quotes back to the server.
 */
export interface PendingSave {
  values: Record<string, Exclude<FieldValue, null>>;
  /** Fields whose saved value is removed. Acknowledged, and marked saved, like a value. */
  clear: string[];
  generations: Record<string, number>;
  reviewed: ReviewedState;
}

export function pendingSave(state: FieldEntryState): PendingSave {
  const generations: Record<string, number> = {};

  for (const fieldId of state.dirty) {
    generations[fieldId] = state.generations[fieldId] ?? 0;
  }

  return { values: pendingValues(state), clear: pendingClears(state), generations, reviewed: state.reviewed };
}
