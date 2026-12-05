import { fireEvent, render, screen } from "@testing-library/react";

import { type FieldSchemaDocument, parseFieldSchema } from "@/schema/fieldSchema";

import fixtureJson from "../../../../tests/Fixtures/schema/nda-two-signers.json";
import { FieldInspector } from "./FieldInspector";
import type { TermRole, TermRoles } from "./termRoles";

/**
 * The inspector's "Contract term" select (issue #230): shown only for a field type that can
 * carry a contract term, offering only the roles that type can carry.
 */

function fixture(): FieldSchemaDocument {
  return parseFieldSchema(JSON.parse(JSON.stringify(fixtureJson)) as unknown);
}

function renderInspector(
  fieldId: string,
  options: { roles?: TermRoles; readOnly?: boolean; onTermRoleChange?: (fieldId: string, role: TermRole | null) => void } = {},
) {
  const document = fixture();
  const field = document.fields.find((candidate) => candidate.id === fieldId) ?? null;
  const onTermRoleChange = options.onTermRoleChange ?? jest.fn();

  render(
    <FieldInspector
      document={document}
      field={field}
      pageCount={2}
      readOnly={options.readOnly ?? false}
      variables={[]}
      onPatch={jest.fn()}
      onDuplicate={jest.fn()}
      onDelete={jest.fn()}
      termRoles={options.roles ?? {}}
      onTermRoleChange={onTermRoleChange}
    />,
  );

  return { onTermRoleChange };
}

function optionLabels(select: HTMLElement): string[] {
  return Array.from(select.querySelectorAll("option")).map((option) => option.textContent ?? "");
}

describe("the Contract term select", () => {
  it("offers the date roles for a date a party enters", () => {
    renderInspector("agreement_effective_date");

    const select = screen.getByLabelText("Contract term");

    expect(select).toHaveValue("");
    expect(optionLabels(select)).toEqual(["None", "Effective date", "Term end", "Termination effective date"]);
  });

  it("offers auto-renew for a checkbox", () => {
    renderInspector("buyer_confidentiality_ack");
    expect(optionLabels(screen.getByLabelText("Contract term"))).toEqual(["None", "Auto-renew"]);
  });

  it("offers the whole-number roles for a text field", () => {
    renderInspector("counterparty_notes");
    expect(optionLabels(screen.getByLabelText("Contract term"))).toEqual([
      "None",
      "Renewal term (months)",
      "Notice period (days)",
    ]);
  });

  it.each(["buyer_signature", "buyer_printed_name", "counterparty_signed_at"])(
    "is not shown for a %s field, whose type carries no term",
    (fieldId) => {
      renderInspector(fieldId);

      expect(screen.queryByLabelText("Contract term")).toBeNull();
    },
  );

  it("is not shown when the editor gives it no roles to edit", () => {
    const document = fixture();

    render(
      <FieldInspector
        document={document}
        field={document.fields.find((field) => field.id === "agreement_effective_date") ?? null}
        pageCount={2}
        readOnly={false}
        variables={[]}
        onPatch={jest.fn()}
        onDuplicate={jest.fn()}
        onDelete={jest.fn()}
      />,
    );

    expect(screen.queryByLabelText("Contract term")).toBeNull();
  });

  it("shows the field's role and reports a change, or clearing it", () => {
    const { onTermRoleChange } = renderInspector("agreement_effective_date", {
      roles: { agreement_effective_date: "effective_date" },
    });

    const select = screen.getByLabelText("Contract term");
    expect(select).toHaveValue("effective_date");

    fireEvent.change(select, { target: { value: "term_end" } });
    expect(onTermRoleChange).toHaveBeenLastCalledWith("agreement_effective_date", "term_end");

    fireEvent.change(select, { target: { value: "" } });
    expect(onTermRoleChange).toHaveBeenLastCalledWith("agreement_effective_date", null);
  });

  it("names no holder for a role whose field is gone", () => {
    renderInspector("agreement_effective_date", { roles: { counterparty_notes: "notice_period_days", gone: "term_end" } });

    // The role of a field no longer in the document is not "held": nothing to move it from.
    expect(optionLabels(screen.getByLabelText("Contract term"))).toEqual([
      "None",
      "Effective date",
      "Term end",
      "Termination effective date",
    ]);
  });

  it("names the holder of a role this field could take", () => {
    const document = fixture();
    const second = { ...document.fields.find((field) => field.id === "agreement_effective_date")!, id: "renewal_date" };
    document.fields.push(second);

    render(
      <FieldInspector
        document={document}
        field={second}
        pageCount={2}
        readOnly={false}
        variables={[]}
        onPatch={jest.fn()}
        onDuplicate={jest.fn()}
        onDelete={jest.fn()}
        termRoles={{ agreement_effective_date: "effective_date" }}
        onTermRoleChange={jest.fn()}
      />,
    );

    expect(screen.getByRole("option", { name: "Effective date (moves from agreement_effective_date)" })).toBeInTheDocument();
  });

  it("cannot be changed in a read-only version", () => {
    renderInspector("agreement_effective_date", { roles: { agreement_effective_date: "effective_date" }, readOnly: true });

    expect(screen.getByLabelText("Contract term")).toBeDisabled();
  });
});
