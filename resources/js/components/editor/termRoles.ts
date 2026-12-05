/**
 * Contract term roles on template fields (issue #230): which field's value becomes which contract
 * term when an agreement sent from the template is signed.
 *
 * The rules are `App\Domain\Preparation\Templates\TermRole`'s, stated again here so the editor
 * only ever offers a role a field can carry. The server is still the authority: it checks every
 * role on save and the editor shows what it says. Roles are not part of the field schema
 * document; the version stores them beside it, keyed by field id, and the editor saves them in
 * the same PATCH.
 */

import type { FieldSchemaDocument, FieldType } from "@/schema/fieldSchema";

export type TermRole =
  | "effective_date"
  | "term_end"
  | "auto_renew"
  | "renewal_term_months"
  | "notice_period_days"
  | "termination_effective_date";

/** Field id to role. */
export type TermRoles = Record<string, TermRole>;

export const TERM_ROLES: readonly TermRole[] = [
  "effective_date",
  "term_end",
  "auto_renew",
  "renewal_term_months",
  "notice_period_days",
  "termination_effective_date",
];

const LABELS: Record<TermRole, string> = {
  effective_date: "Effective date",
  term_end: "Term end",
  auto_renew: "Auto-renew",
  renewal_term_months: "Renewal term (months)",
  notice_period_days: "Notice period (days)",
  termination_effective_date: "Termination effective date",
};

/**
 * The field type each role needs: a date a party enters, a tick box, or free text read as a
 * whole number. `signing_date` is not a date field here: the service fills it in from its clock
 * and it is never stored as a value.
 */
const FIELD_TYPE: Record<TermRole, FieldType> = {
  effective_date: "agreement_date",
  term_end: "agreement_date",
  termination_effective_date: "agreement_date",
  auto_renew: "checkbox",
  renewal_term_months: "text",
  notice_period_days: "text",
};

export function termRoleLabel(role: TermRole): string {
  return LABELS[role];
}

export function isTermRole(value: unknown): value is TermRole {
  return typeof value === "string" && (TERM_ROLES as readonly string[]).includes(value);
}

/** The roles a field of this type can carry, in display order. Empty: no "Contract term" select. */
export function termRolesFor(type: FieldType): TermRole[] {
  return TERM_ROLES.filter((role) => FIELD_TYPE[role] === type);
}

/** What the server sent, keeping only entries that name a known role. */
export function parseTermRoles(value: unknown): TermRoles {
  const roles: TermRoles = {};

  if (typeof value !== "object" || value === null || Array.isArray(value)) {
    return roles;
  }

  for (const [fieldId, role] of Object.entries(value)) {
    if (isTermRole(role)) {
      roles[fieldId] = role;
    }
  }

  return roles;
}

/**
 * The roles to save: those whose field is still in the document and can still carry them.
 *
 * A role whose field was deleted or retyped is kept in the editor's own state, so undoing the
 * delete or the type change brings it back, but it is never sent: the field it describes is not
 * there to carry it.
 */
export function effectiveTermRoles(document: FieldSchemaDocument, roles: TermRoles): TermRoles {
  const effective: TermRoles = {};

  for (const field of document.fields) {
    const role = roles[field.id];

    if (role !== undefined && FIELD_TYPE[role] === field.type) {
      effective[field.id] = role;
    }
  }

  return effective;
}

/** Order-insensitive equality, for the unsaved-changes check. */
export function sameTermRoles(a: TermRoles, b: TermRoles): boolean {
  const keys = Object.keys(a);

  return keys.length === Object.keys(b).length && keys.every((key) => a[key] === b[key]);
}

/** Set or clear one field's role. A role moves: no other field keeps it. */
export function withTermRole(roles: TermRoles, fieldId: string, role: TermRole | null): TermRoles {
  const next: TermRoles = {};

  for (const [id, current] of Object.entries(roles)) {
    if (id !== fieldId && current !== role) {
      next[id] = current;
    }
  }

  if (role !== null) {
    next[fieldId] = role;
  }

  return next;
}
