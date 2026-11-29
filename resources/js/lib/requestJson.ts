/**
 * One JSON call to a signed-in workspace route, with the server's own words on failure.
 *
 * Laravel answers a validation failure as `{message, errors: {field: [..]}}` and the envelope
 * service as `{error: {code, message, details}}`; both are normalised into {@link RequestError}
 * so a page can show the sentence the server wrote and, where there is one, put each message
 * beside its field.
 */
export class RequestError extends Error {
  readonly status: number;
  readonly code: string | null;
  readonly fieldErrors: Record<string, string[]>;
  readonly details: Record<string, unknown>;

  constructor(
    message: string,
    status: number,
    code: string | null = null,
    fieldErrors: Record<string, string[]> = {},
    details: Record<string, unknown> = {},
  ) {
    super(message);
    this.name = 'RequestError';
    this.status = status;
    this.code = code;
    this.fieldErrors = fieldErrors;
    this.details = details;
  }

  /** The first message for a field, if the server named one. */
  forField(field: string): string | undefined {
    return this.fieldErrors[field]?.[0];
  }
}

export function csrfToken(): string {
  return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function toFieldErrors(value: unknown): Record<string, string[]> {
  if (!isRecord(value)) {
    return {};
  }

  const errors: Record<string, string[]> = {};

  for (const [key, messages] of Object.entries(value)) {
    if (Array.isArray(messages)) {
      errors[key] = messages.filter((message): message is string => typeof message === 'string');
    } else if (typeof messages === 'string') {
      errors[key] = [messages];
    }
  }

  return errors;
}

/** Turn a failed response's body into a {@link RequestError}. Exported for tests. */
export function errorFrom(status: number, data: unknown): RequestError {
  if (isRecord(data) && isRecord(data.error)) {
    const error = data.error;
    const details = isRecord(error.details) ? error.details : {};

    return new RequestError(
      typeof error.message === 'string' ? error.message : `The request failed (${status}).`,
      status,
      typeof error.code === 'string' ? error.code : null,
      toFieldErrors(details.fields),
      details,
    );
  }

  if (isRecord(data)) {
    // Document intake answers a refused PDF with `errors` as a *list* of preflight findings,
    // not a field map; those are kept as `details.findings` so the page can show each one.
    const details: Record<string, unknown> = isRecord(data.details) ? { ...data.details } : {};
    if (Array.isArray(data.errors)) details.findings = data.errors;

    return new RequestError(
      typeof data.message === 'string' ? data.message : `The request failed (${status}).`,
      status,
      typeof data.code === 'string' ? data.code : null,
      toFieldErrors(data.errors),
      details,
    );
  }

  if (status === 419) {
    return new RequestError('Your session expired. Reload the page and try again.', status);
  }

  return new RequestError(`The request failed (${status}).`, status);
}

export async function requestJson<T>(url: string, method = 'GET', body?: unknown): Promise<T> {
  const isForm = body instanceof FormData;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'X-CSRF-TOKEN': csrfToken(),
    'X-Requested-With': 'XMLHttpRequest',
  };

  if (body !== undefined && !isForm) {
    headers['Content-Type'] = 'application/json';
  }

  const response = await fetch(url, {
    method,
    credentials: 'include',
    headers,
    ...(body === undefined ? {} : { body: isForm ? body : JSON.stringify(body) }),
  });

  const text = await response.text();
  let data: unknown = null;

  try {
    data = text === '' ? null : JSON.parse(text);
  } catch {
    data = null;
  }

  if (!response.ok) {
    throw errorFrom(response.status, data);
  }

  return data as T;
}

/** Read a server-written JSON attribute; a malformed value is null, never a thrown page. */
export function readJsonAttribute<T>(element: Element, attribute: string): T | null {
  const raw = element.getAttribute(attribute);

  if (!raw) {
    return null;
  }

  try {
    return JSON.parse(raw) as T;
  } catch {
    return null;
  }
}
