/**
 * The editor's network calls: re-read a version, PATCH its field schema, and read back the
 * field schema the server stored.
 *
 * Written against `fetch` directly rather than `@/fetchWrapper`, and the reason is the whole
 * point of the save path: `fetchWrapper` collapses a failed response to `data.message` and
 * throws the string away from the body. The template endpoint answers a rejected field set
 * with a **structured** 422 — every problem at once, each with an RFC 6901 JSON Pointer and a
 * stable code (`docs/preparation/templates.md`) — and the editor exists to show all of them,
 * annotated onto the offending fields. A single "invalid document" string is exactly the
 * thing that list was designed to replace.
 *
 * Server messages are surfaced **verbatim**. The editor never rewrites, summarises, or
 * re-derives them: the codes are API surface, and a friendlier local paraphrase is a second
 * error vocabulary that drifts from the one the API returns.
 */

import { type FieldSchemaDocument, type PageSize, parseFieldSchema } from "@/schema/fieldSchema";

/** One problem, exactly as the server reported it. Not narrowed to the client's own code union. */
export interface ServerIssue {
  path: string;
  code: string;
  message: string;
}

export interface VersionState {
  status: string;
  fieldSchemaSha256: string;
  /** The version's contract term roles (issue #230), as sent; null when the response has none. */
  termRoles: unknown;
}

export type SaveOutcome =
  | { status: "saved"; version: VersionState }
  | { status: "rejected"; message: string; issues: ServerIssue[]; errors: Record<string, string[]> }
  | { status: "conflict"; message: string; code: string }
  | { status: "failed"; message: string };

/**
 * Re-read the version's digest.
 *
 * The optimistic lock: the editor loaded a document with a known
 * `field_schema_sha256`, and if the stored one has moved since, somebody else saved in the
 * meantime and a blind PATCH would overwrite their work. There is no `If-Match` on this
 * endpoint, so the check is a read immediately before the write — a narrow race remains and
 * the editor says so rather than claiming a lock it does not hold.
 */
export async function readVersion(url: string): Promise<VersionState | null> {
  const response = await fetch(url, {
    method: "GET",
    credentials: "include",
    headers: { Accept: "application/json" },
  });

  if (!response.ok) {
    return null;
  }

  const body: unknown = await response.json().catch(() => null);

  if (!isRecord(body)) {
    return null;
  }

  return {
    status: typeof body["status"] === "string" ? body["status"] : "",
    fieldSchemaSha256:
      typeof body["field_schema_sha256"] === "string" ? body["field_schema_sha256"] : "",
    termRoles: body["term_roles"] ?? null,
  };
}

/**
 * PATCH the field set and, when given, the version's contract term roles (issue #230) in the same
 * request, so the two are validated against each other and stored together or not at all.
 */
export async function saveFieldSchema(
  url: string,
  csrfToken: string,
  document: FieldSchemaDocument,
  termRoles?: Record<string, string>,
): Promise<SaveOutcome> {
  let response: Response;

  try {
    response = await fetch(url, {
      method: "PATCH",
      credentials: "include",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
        "X-CSRF-TOKEN": csrfToken,
      },
      body: JSON.stringify(
        termRoles === undefined ? { field_schema: document } : { field_schema: document, term_roles: termRoles },
      ),
    });
  } catch (error) {
    return { status: "failed", message: describeNetworkError(error) };
  }

  const body: unknown = await response.json().catch(() => null);

  if (response.ok) {
    return {
      status: "saved",
      version: {
        status: isRecord(body) && typeof body["status"] === "string" ? body["status"] : "",
        fieldSchemaSha256:
          isRecord(body) && typeof body["field_schema_sha256"] === "string"
            ? body["field_schema_sha256"]
            : "",
        termRoles: isRecord(body) ? (body["term_roles"] ?? null) : null,
      },
    };
  }

  const message = isRecord(body) && typeof body["message"] === "string"
    ? body["message"]
    : `${response.status} ${response.statusText}`;

  if (response.status === 409) {
    return {
      status: "conflict",
      message,
      code: isRecord(body) && typeof body["code"] === "string" ? body["code"] : "conflict",
    };
  }

  if (response.status === 422) {
    return {
      status: "rejected",
      message,
      issues: readIssues(body),
      errors: readErrors(body),
    };
  }

  return { status: "failed", message };
}

function readIssues(body: unknown): ServerIssue[] {
  return [...readFieldSchemaIssues(body), ...readTermRoleIssues(body)];
}

/** A refused term role, pointed at `/term_roles/<field id>` so it reads beside the field's own. */
function readTermRoleIssues(body: unknown): ServerIssue[] {
  if (!isRecord(body) || !Array.isArray(body["term_role_errors"])) {
    return [];
  }

  return body["term_role_errors"].flatMap((entry: unknown): ServerIssue[] => {
    if (!isRecord(entry)) {
      return [];
    }

    const fieldId = typeof entry["field_id"] === "string" ? entry["field_id"] : null;

    return [
      {
        path: fieldId === null ? "/term_roles" : `/term_roles/${fieldId.replace(/~/g, "~0").replace(/\//g, "~1")}`,
        code: typeof entry["code"] === "string" ? entry["code"] : "",
        message: typeof entry["message"] === "string" ? entry["message"] : "",
      },
    ];
  });
}

function readFieldSchemaIssues(body: unknown): ServerIssue[] {
  if (!isRecord(body) || !Array.isArray(body["field_schema_errors"])) {
    return [];
  }

  return body["field_schema_errors"].flatMap((entry: unknown): ServerIssue[] => {
    if (!isRecord(entry)) {
      return [];
    }

    return [
      {
        path: typeof entry["path"] === "string" ? entry["path"] : "",
        code: typeof entry["code"] === "string" ? entry["code"] : "",
        message: typeof entry["message"] === "string" ? entry["message"] : "",
      },
    ];
  });
}

function readErrors(body: unknown): Record<string, string[]> {
  if (!isRecord(body) || !isRecord(body["errors"])) {
    return {};
  }

  const errors: Record<string, string[]> = {};

  for (const [key, value] of Object.entries(body["errors"])) {
    errors[key] = Array.isArray(value) ? value.map((entry) => String(entry)) : [String(value)];
  }

  return errors;
}

function describeNetworkError(error: unknown): string {
  return error instanceof Error
    ? `The save request did not reach the server: ${error.message}`
    : "The save request did not reach the server.";
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

/**
 * The field schema exactly as the server stored it, or null when it cannot be read back.
 *
 * Used after a save that sent a 1.0 coordinate the server rounds (#105). A failure here is not a
 * failed save - the save already succeeded - so the caller keeps its own document rather than
 * reporting an error.
 */
export async function readSavedSchema(url: string, pageSizes: PageSize[]): Promise<FieldSchemaDocument | null> {
  try {
    const response = await fetch(url, {
      method: "GET",
      credentials: "include",
      headers: { Accept: "application/json" },
    });

    return response.ok ? parseFieldSchema(await response.text(), { pageSizes }) : null;
  } catch {
    return null;
  }
}
