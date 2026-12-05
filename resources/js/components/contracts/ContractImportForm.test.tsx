import {
    fireEvent,
    render,
    screen,
    waitFor,
    within,
} from "@testing-library/react";

import ContractImportForm, {
    type ContractImportPage,
    type ImportResult,
} from "./ContractImportForm";

function page(overrides: Partial<ContractImportPage> = {}): ContractImportPage {
    return {
        workspace: { publicId: "W", name: "Synthetic Workspace" },
        importUrl: "/w/contracts/import",
        listUrl: "/w/contracts",
        contracts: [
            {
                id: "C1",
                title: "Synthetic supply agreement",
                reference: "SYN-001",
            },
        ],
        preselectedContract: null,
        kinds: [
            { value: "original", label: "Original" },
            { value: "amendment", label: "Amendment" },
            { value: "renewal", label: "Renewal" },
        ],
        hashAlgorithms: ["sha256", "md5"],
        maxBytes: 52_428_800,
        label: "Imported — not executed here",
        ...overrides,
    };
}

function respondWith(status: number, data: unknown): jest.Mock {
    const fetchMock = jest.fn(async () => ({
        ok: status < 400,
        status,
        text: async () => JSON.stringify(data),
    }));
    globalThis.fetch = fetchMock as unknown as typeof globalThis.fetch;

    return fetchMock;
}

function sentBody(fetchMock: jest.Mock): FormData {
    const init = (fetchMock.mock.calls[0] as unknown[])[1] as {
        body: FormData;
    };

    return init.body;
}

function choosePdf(form: HTMLElement): File {
    const file = new File(["%PDF-1.7 synthetic"], "synthetic.pdf", {
        type: "application/pdf",
    });
    fireEvent.change(within(form).getByLabelText("Signed PDF"), {
        target: { files: [file] },
    });

    return file;
}

const RESULT: ImportResult = {
    outcome: "created",
    contractId: "C2",
    instrumentId: "I1",
    verification: "unverifiable",
    contractUrl: "/w/contracts/C2",
};

describe("ContractImportForm", () => {
    it("imports an original as a new contract with its title, counterparties and dates", async () => {
        const fetchMock = respondWith(201, RESULT);
        const onImported = jest.fn();

        render(<ContractImportForm page={page()} onImported={onImported} />);

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        expect(
            within(form).getByText(/labelled “Imported — not executed here”/),
        ).toBeInTheDocument();

        const file = choosePdf(form);
        fireEvent.change(within(form).getByLabelText("Executed on"), {
            target: { value: "2025-01-10" },
        });
        fireEvent.change(
            within(form).getByLabelText("Effective on (optional)"),
            { target: { value: "2025-02-01" } },
        );
        fireEvent.change(within(form).getByLabelText("Title"), {
            target: { value: "Synthetic imported agreement" },
        });
        fireEvent.change(within(form).getByLabelText("Reference (optional)"), {
            target: { value: "SYN-9" },
        });
        fireEvent.change(within(form).getByLabelText("Counterparty 1 name"), {
            target: { value: "Avery Example" },
        });
        fireEvent.change(within(form).getByLabelText("Counterparty 1 email"), {
            target: { value: "avery@example.test" },
        });
        fireEvent.click(within(form).getByRole("button", { name: "Import" }));

        await waitFor(() => expect(onImported).toHaveBeenCalledWith(RESULT));

        expect(String((fetchMock.mock.calls[0] as unknown[])[0])).toBe(
            "/w/contracts/import",
        );
        const body = sentBody(fetchMock);
        expect(body.get("file")).toBe(file);
        expect(body.get("kind")).toBe("original");
        expect(body.get("executed_date")).toBe("2025-01-10");
        expect(body.get("effective_date")).toBe("2025-02-01");
        expect(body.get("title")).toBe("Synthetic imported agreement");
        expect(body.get("contract_reference")).toBe("SYN-9");
        expect(body.get("counterparties[0][name]")).toBe("Avery Example");
        expect(body.get("counterparties[0][email]")).toBe("avery@example.test");
        expect(body.has("contract_id")).toBe(false);
        expect(body.has("source_system")).toBe(false);
    });

    it("files a non-original under the contract the page was opened from", async () => {
        const fetchMock = respondWith(201, {
            ...RESULT,
            outcome: "attached",
            contractId: "C1",
        });
        const onImported = jest.fn();

        render(
            <ContractImportForm
                page={page({ preselectedContract: "C1" })}
                onImported={onImported}
            />,
        );

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        expect(within(form).getByLabelText("What it is")).toHaveValue(
            "amendment",
        );
        expect(within(form).getByLabelText("Contract")).toHaveValue("C1");
        expect(within(form).queryByLabelText("Title")).not.toBeInTheDocument();

        choosePdf(form);
        fireEvent.click(
            within(form).getByLabelText("Restates all earlier terms"),
        );
        fireEvent.change(within(form).getByLabelText("Executed on"), {
            target: { value: "2025-06-01" },
        });
        fireEvent.change(within(form).getByLabelText("Digest it gave"), {
            target: { value: "ab".repeat(32) },
        });
        fireEvent.change(within(form).getByLabelText("Digest algorithm"), {
            target: { value: "sha256" },
        });
        fireEvent.click(within(form).getByRole("button", { name: "Import" }));

        await waitFor(() => expect(onImported).toHaveBeenCalled());

        const body = sentBody(fetchMock);
        expect(body.get("kind")).toBe("amendment");
        expect(body.get("restates")).toBe("1");
        expect(body.get("contract_id")).toBe("C1");
        expect(body.get("source_hash")).toBe("ab".repeat(32));
        expect(body.get("source_hash_algorithm")).toBe("sha256");
        expect(body.has("title")).toBe(false);
    });

    it("warns that a new contract without its original is flagged", () => {
        render(<ContractImportForm page={page()} />);

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        expect(
            within(form).queryByText(/Original not on file/),
        ).not.toBeInTheDocument();

        fireEvent.change(within(form).getByLabelText("What it is"), {
            target: { value: "renewal" },
        });

        expect(
            within(form).getByText(/flagged “Original not on file”/),
        ).toBeInTheDocument();
    });

    it("requires a reference when a new contract starts from anything but its original", () => {
        render(<ContractImportForm page={page()} />);

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        expect(
            within(form).getByLabelText("Reference (optional)"),
        ).not.toBeRequired();

        fireEvent.change(within(form).getByLabelText("What it is"), {
            target: { value: "amendment" },
        });

        expect(within(form).getByLabelText("Reference")).toBeRequired();
        expect(
            within(form).getByText(/Give it a reference/),
        ).toBeInTheDocument();
    });

    it("asks for a file before sending anything", () => {
        const fetchMock = respondWith(201, RESULT);

        render(<ContractImportForm page={page()} />);

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        fireEvent.change(within(form).getByLabelText("Executed on"), {
            target: { value: "2025-01-10" },
        });
        fireEvent.click(within(form).getByRole("button", { name: "Import" }));

        expect(
            within(form).getAllByText("Choose the signed PDF to import.")
                .length,
        ).toBeGreaterThan(0);
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it("shows the server's refusal beside the field and as a whole", async () => {
        respondWith(409, {
            error: {
                code: "import_conflict",
                message:
                    "legacy-dms DOC-1 was already imported with different details: executed_date.",
                details: { differences: ["executed_date"] },
            },
        });

        render(<ContractImportForm page={page()} onImported={jest.fn()} />);

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        choosePdf(form);
        fireEvent.change(within(form).getByLabelText("Executed on"), {
            target: { value: "2025-01-10" },
        });
        fireEvent.change(within(form).getByLabelText("Title"), {
            target: { value: "Synthetic" },
        });
        fireEvent.click(within(form).getByRole("button", { name: "Import" }));

        expect(
            await within(form).findByText("The document was not imported"),
        ).toBeInTheDocument();
        expect(
            within(form).getByText(/already imported with different details/),
        ).toBeInTheDocument();
    });

    it("puts a validation message beside its field", async () => {
        respondWith(422, {
            error: {
                code: "validation_failed",
                message: "The import is not valid.",
                details: {
                    fields: {
                        title: [
                            "An original starts a contract: give it a title.",
                        ],
                    },
                },
            },
        });

        render(<ContractImportForm page={page()} onImported={jest.fn()} />);

        const form = screen.getByRole("form", {
            name: "Import a signed document",
        });
        choosePdf(form);
        fireEvent.change(within(form).getByLabelText("Executed on"), {
            target: { value: "2025-01-10" },
        });
        fireEvent.click(within(form).getByRole("button", { name: "Import" }));

        expect(
            await within(form).findByText(
                "An original starts a contract: give it a title.",
            ),
        ).toBeInTheDocument();
    });
});
