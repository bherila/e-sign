import { type FieldSchemaDocument, parseFieldSchema } from "@/schema/fieldSchema";

import fixtureJson from "../../../../tests/Fixtures/schema/nda-two-signers.json";
import { effectiveTermRoles, parseTermRoles, sameTermRoles, termRolesFor, withTermRole } from "./termRoles";

function fixture(): FieldSchemaDocument {
  return parseFieldSchema(JSON.parse(JSON.stringify(fixtureJson)) as unknown);
}

describe("term roles", () => {
  it("offers each role only to the field type that can carry it", () => {
    expect(termRolesFor("agreement_date")).toEqual(["effective_date", "term_end", "termination_effective_date"]);
    expect(termRolesFor("checkbox")).toEqual(["auto_renew"]);
    expect(termRolesFor("text")).toEqual(["renewal_term_months", "notice_period_days"]);
    expect(termRolesFor("signing_date")).toEqual([]);
    expect(termRolesFor("signature")).toEqual([]);
  });

  it("reads only known roles from what the server sent", () => {
    expect(parseTermRoles({ a: "effective_date", b: "signing_date", c: 3 })).toEqual({ a: "effective_date" });
    expect(parseTermRoles(null)).toEqual({});
    expect(parseTermRoles([])).toEqual({});
  });

  it("saves only the roles whose field is still there and can still carry them", () => {
    expect(
      effectiveTermRoles(fixture(), {
        agreement_effective_date: "effective_date",
        counterparty_notes: "auto_renew",
        deleted_field: "term_end",
      }),
    ).toEqual({ agreement_effective_date: "effective_date" });
  });

  it("moves a role rather than letting two fields hold it", () => {
    const roles = withTermRole({ a: "effective_date", b: "term_end" }, "c", "effective_date");

    expect(roles).toEqual({ b: "term_end", c: "effective_date" });
    expect(withTermRole(roles, "b", null)).toEqual({ c: "effective_date" });
  });

  it("compares roles without regard to order", () => {
    expect(sameTermRoles({ a: "term_end", b: "auto_renew" }, { b: "auto_renew", a: "term_end" })).toBe(true);
    expect(sameTermRoles({ a: "term_end" }, { a: "effective_date" })).toBe(false);
    expect(sameTermRoles({ a: "term_end" }, {})).toBe(false);
  });
});
