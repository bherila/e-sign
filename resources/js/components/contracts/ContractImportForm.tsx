import { type FormEvent, useId, useState } from "react";

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { RequestError, requestJson } from "@/lib/requestJson";

export interface ContractImportPage {
    workspace: { publicId: string; name: string };
    /** Where the form POSTs, multipart. */
    importUrl: string;
    listUrl: string;
    /** The workspace's contracts a non-original can be filed under, newest first. */
    contracts: { id: string; title: string; reference: string | null }[];
    /** The contract the page was opened from, if any. */
    preselectedContract?: string | null;
    kinds: { value: string; label: string }[];
    hashAlgorithms: string[];
    maxBytes: number;
    /** "Imported — not executed here". */
    label: string;
}

export interface ImportResult {
    outcome: "created" | "attached" | "already_imported";
    contractId: string;
    instrumentId: string;
    verification: string;
    contractUrl: string;
}

interface ContractImportFormProps {
    page: ContractImportPage;
    /** Called once the server has the document; by default the page goes to the contract. */
    onImported?: (result: ImportResult) => void;
}

interface Party {
    name: string;
    email: string;
}

function FieldError({ message }: { message: string | undefined }) {
    return message ? (
        <p className="text-destructive text-sm">{message}</p>
    ) : null;
}

const selectClass =
    "border-input h-9 rounded-md border bg-transparent px-3 text-sm";

/**
 * Import one agreement that was executed somewhere else: the PDF, what kind of document it is,
 * which contract it belongs to, and its dates. The document is kept byte for byte and shown
 * everywhere as imported, never as signed here; nothing in it is validated.
 */
export default function ContractImportForm({
    page,
    onImported,
}: ContractImportFormProps) {
    const id = useId();
    const preselected = page.contracts.some(
        (contract) => contract.id === page.preselectedContract,
    )
        ? (page.preselectedContract ?? "")
        : "";

    const [file, setFile] = useState<File | null>(null);
    const [kind, setKind] = useState(
        preselected === "" ? "original" : "amendment",
    );
    const [restates, setRestates] = useState(false);
    const [executedDate, setExecutedDate] = useState("");
    const [effectiveDate, setEffectiveDate] = useState("");
    const [contractId, setContractId] = useState(preselected);
    const [title, setTitle] = useState("");
    const [reference, setReference] = useState("");
    const [parties, setParties] = useState<Party[]>([{ name: "", email: "" }]);
    const [sourceSystem, setSourceSystem] = useState("");
    const [sourceId, setSourceId] = useState("");
    const [sourceHash, setSourceHash] = useState("");
    const [sourceHashAlgorithm, setSourceHashAlgorithm] = useState("");
    const [note, setNote] = useState("");
    const [error, setError] = useState<RequestError | null>(null);
    const [saving, setSaving] = useState(false);

    const newContract = contractId === "";
    // A new contract started from anything but its original is found again by its reference,
    // and the server refuses one without it.
    const referenceRequired = newContract && kind !== "original";
    const fieldError = (field: string): string | undefined =>
        error?.forField(field);

    function updateParty(index: number, field: keyof Party, value: string) {
        setParties((current) =>
            current.map((party, at) =>
                at === index ? { ...party, [field]: value } : party,
            ),
        );
    }

    async function submit(event: FormEvent) {
        event.preventDefault();
        setError(null);

        if (!file) {
            setError(
                new RequestError(
                    "Choose the signed PDF to import.",
                    422,
                    "validation_failed",
                    { file: ["Choose the signed PDF to import."] },
                ),
            );

            return;
        }

        if (file.size > page.maxBytes) {
            setError(
                new RequestError(
                    "The PDF is over the 50 MB limit for an imported document.",
                    422,
                    "validation_failed",
                    {
                        file: [
                            "The PDF is over the 50 MB limit for an imported document.",
                        ],
                    },
                ),
            );

            return;
        }

        const body = new FormData();
        body.append("file", file);
        body.append("kind", kind);
        body.append("executed_date", executedDate);

        if (kind === "amendment" && restates) body.append("restates", "1");
        if (effectiveDate !== "") body.append("effective_date", effectiveDate);

        if (newContract) {
            if (title.trim() !== "") body.append("title", title.trim());
            if (reference.trim() !== "")
                body.append("contract_reference", reference.trim());

            parties
                .filter(
                    (party) =>
                        party.name.trim() !== "" || party.email.trim() !== "",
                )
                .forEach((party, index) => {
                    body.append(
                        `counterparties[${index}][name]`,
                        party.name.trim(),
                    );
                    body.append(
                        `counterparties[${index}][email]`,
                        party.email.trim(),
                    );
                });
        } else {
            body.append("contract_id", contractId);
        }

        if (sourceSystem.trim() !== "")
            body.append("source_system", sourceSystem.trim());
        if (sourceId.trim() !== "") body.append("source_id", sourceId.trim());
        if (sourceHash.trim() !== "")
            body.append("source_hash", sourceHash.trim());
        if (sourceHashAlgorithm !== "")
            body.append("source_hash_algorithm", sourceHashAlgorithm);
        if (note.trim() !== "") body.append("note", note.trim());

        setSaving(true);

        try {
            const result = await requestJson<ImportResult>(
                page.importUrl,
                "POST",
                body,
            );

            if (onImported) {
                onImported(result);
            } else {
                window.location.assign(result.contractUrl);
            }
        } catch (failure) {
            setError(
                failure instanceof RequestError
                    ? failure
                    : new RequestError(
                          "The document could not be imported.",
                          0,
                      ),
            );
        } finally {
            setSaving(false);
        }
    }

    return (
        <form
            aria-label="Import a signed document"
            className="grid gap-6"
            onSubmit={(event) => void submit(event)}
        >
            <div className="grid gap-2">
                <p className="text-sm">
                    <a
                        href={page.listUrl}
                        className="underline underline-offset-4"
                    >
                        Contracts
                    </a>
                </p>
                <h1 className="text-2xl font-semibold tracking-tight">
                    Import a signed document
                </h1>
                <p className="text-muted-foreground text-sm">
                    For an agreement executed somewhere else. The PDF is kept
                    exactly as uploaded and labelled “{page.label}” wherever it
                    appears. Signatures inside it are not checked.
                </p>
            </div>

            <div className="grid gap-1">
                <label htmlFor={`${id}-file`} className="text-sm font-medium">
                    Signed PDF
                </label>
                <Input
                    id={`${id}-file`}
                    type="file"
                    accept="application/pdf,.pdf"
                    aria-invalid={
                        (fieldError("file") ?? fieldError("document"))
                            ? true
                            : undefined
                    }
                    onChange={(event) =>
                        setFile(event.target.files?.[0] ?? null)
                    }
                />
                <FieldError
                    message={fieldError("file") ?? fieldError("document")}
                />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-1">
                    <label
                        htmlFor={`${id}-kind`}
                        className="text-sm font-medium"
                    >
                        What it is
                    </label>
                    <select
                        id={`${id}-kind`}
                        value={kind}
                        className={selectClass}
                        onChange={(event) => setKind(event.target.value)}
                    >
                        {page.kinds.map((choice) => (
                            <option key={choice.value} value={choice.value}>
                                {choice.label}
                            </option>
                        ))}
                    </select>
                    {kind === "amendment" ? (
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={restates}
                                onChange={(event) =>
                                    setRestates(event.target.checked)
                                }
                            />
                            Restates all earlier terms
                        </label>
                    ) : null}
                    <FieldError
                        message={fieldError("kind") ?? fieldError("restates")}
                    />
                </div>

                <div className="grid gap-1">
                    <label
                        htmlFor={`${id}-contract`}
                        className="text-sm font-medium"
                    >
                        Contract
                    </label>
                    <select
                        id={`${id}-contract`}
                        value={contractId}
                        className={selectClass}
                        aria-invalid={
                            fieldError("contract_id") ? true : undefined
                        }
                        onChange={(event) => setContractId(event.target.value)}
                    >
                        <option value="">A new contract</option>
                        {page.contracts.map((contract) => (
                            <option key={contract.id} value={contract.id}>
                                {contract.title}
                                {contract.reference
                                    ? ` (${contract.reference})`
                                    : ""}
                            </option>
                        ))}
                    </select>
                    {newContract && kind !== "original" ? (
                        <p className="text-muted-foreground text-sm">
                            Without its original, the new contract is flagged
                            “Original not on file” until the original is
                            imported. Give it a reference, so the original and
                            later documents can be filed with it.
                        </p>
                    ) : null}
                    <FieldError message={fieldError("contract_id")} />
                </div>

                <div className="grid gap-1">
                    <label
                        htmlFor={`${id}-executed`}
                        className="text-sm font-medium"
                    >
                        Executed on
                    </label>
                    <Input
                        id={`${id}-executed`}
                        type="date"
                        required
                        value={executedDate}
                        aria-invalid={
                            fieldError("executed_date") ? true : undefined
                        }
                        onChange={(event) =>
                            setExecutedDate(event.target.value)
                        }
                    />
                    <FieldError message={fieldError("executed_date")} />
                </div>

                <div className="grid gap-1">
                    <label
                        htmlFor={`${id}-effective`}
                        className="text-sm font-medium"
                    >
                        Effective on (optional)
                    </label>
                    <Input
                        id={`${id}-effective`}
                        type="date"
                        value={effectiveDate}
                        aria-invalid={
                            fieldError("effective_date") ? true : undefined
                        }
                        onChange={(event) =>
                            setEffectiveDate(event.target.value)
                        }
                    />
                    <FieldError message={fieldError("effective_date")} />
                </div>
            </div>

            {newContract ? (
                <fieldset className="grid gap-4 rounded-lg border p-4">
                    <legend className="px-1 text-sm font-medium">
                        The new contract
                    </legend>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-1">
                            <label
                                htmlFor={`${id}-title`}
                                className="text-sm font-medium"
                            >
                                Title
                            </label>
                            <Input
                                id={`${id}-title`}
                                value={title}
                                maxLength={255}
                                aria-invalid={
                                    fieldError("title") ? true : undefined
                                }
                                onChange={(event) =>
                                    setTitle(event.target.value)
                                }
                            />
                            <FieldError message={fieldError("title")} />
                        </div>
                        <div className="grid gap-1">
                            <label
                                htmlFor={`${id}-reference`}
                                className="text-sm font-medium"
                            >
                                {referenceRequired
                                    ? "Reference"
                                    : "Reference (optional)"}
                            </label>
                            <Input
                                id={`${id}-reference`}
                                required={referenceRequired}
                                value={reference}
                                maxLength={191}
                                aria-invalid={
                                    fieldError("contract_reference")
                                        ? true
                                        : undefined
                                }
                                onChange={(event) =>
                                    setReference(event.target.value)
                                }
                            />
                            <FieldError
                                message={fieldError("contract_reference")}
                            />
                        </div>
                    </div>

                    <div className="grid gap-2">
                        <p className="text-sm font-medium">Counterparties</p>
                        {parties.map((party, index) => (
                            <div
                                key={index}
                                className="grid gap-2 sm:grid-cols-2"
                            >
                                <Input
                                    aria-label={`Counterparty ${index + 1} name`}
                                    placeholder="Name"
                                    value={party.name}
                                    onChange={(event) =>
                                        updateParty(
                                            index,
                                            "name",
                                            event.target.value,
                                        )
                                    }
                                />
                                <Input
                                    aria-label={`Counterparty ${index + 1} email`}
                                    type="email"
                                    placeholder="Email"
                                    value={party.email}
                                    onChange={(event) =>
                                        updateParty(
                                            index,
                                            "email",
                                            event.target.value,
                                        )
                                    }
                                />
                                <FieldError
                                    message={fieldError(
                                        `counterparties.${index}`,
                                    )}
                                />
                            </div>
                        ))}
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    setParties((current) => [
                                        ...current,
                                        { name: "", email: "" },
                                    ])
                                }
                            >
                                Add a counterparty
                            </Button>
                        </div>
                    </div>
                </fieldset>
            ) : null}

            <details className="rounded-lg border p-4">
                <summary className="cursor-pointer text-sm font-medium">
                    Where it came from (optional)
                </summary>
                <div className="mt-4 grid gap-4 sm:grid-cols-2">
                    <p className="text-muted-foreground text-sm sm:col-span-2">
                        Left empty, the source is recorded as an upload here and
                        the document is identified by its own SHA-256, so
                        uploading the same file again does not import it twice.
                    </p>
                    <div className="grid gap-1">
                        <label
                            htmlFor={`${id}-source-system`}
                            className="text-sm font-medium"
                        >
                            Source system
                        </label>
                        <Input
                            id={`${id}-source-system`}
                            value={sourceSystem}
                            maxLength={100}
                            onChange={(event) =>
                                setSourceSystem(event.target.value)
                            }
                        />
                        <FieldError message={fieldError("source_system")} />
                    </div>
                    <div className="grid gap-1">
                        <label
                            htmlFor={`${id}-source-id`}
                            className="text-sm font-medium"
                        >
                            Id in that system
                        </label>
                        <Input
                            id={`${id}-source-id`}
                            value={sourceId}
                            maxLength={191}
                            onChange={(event) =>
                                setSourceId(event.target.value)
                            }
                        />
                        <FieldError message={fieldError("source_id")} />
                    </div>
                    <div className="grid gap-1">
                        <label
                            htmlFor={`${id}-source-hash`}
                            className="text-sm font-medium"
                        >
                            Digest it gave
                        </label>
                        <Input
                            id={`${id}-source-hash`}
                            value={sourceHash}
                            maxLength={128}
                            onChange={(event) =>
                                setSourceHash(event.target.value)
                            }
                        />
                        <FieldError message={fieldError("source_hash")} />
                    </div>
                    <div className="grid gap-1">
                        <label
                            htmlFor={`${id}-source-hash-algorithm`}
                            className="text-sm font-medium"
                        >
                            Digest algorithm
                        </label>
                        <select
                            id={`${id}-source-hash-algorithm`}
                            value={sourceHashAlgorithm}
                            className={selectClass}
                            onChange={(event) =>
                                setSourceHashAlgorithm(event.target.value)
                            }
                        >
                            <option value="">None</option>
                            {page.hashAlgorithms.map((algorithm) => (
                                <option key={algorithm} value={algorithm}>
                                    {algorithm}
                                </option>
                            ))}
                        </select>
                        <FieldError
                            message={fieldError("source_hash_algorithm")}
                        />
                    </div>
                </div>
            </details>

            <div className="grid gap-1">
                <label htmlFor={`${id}-note`} className="text-sm font-medium">
                    Note (optional)
                </label>
                <Textarea
                    id={`${id}-note`}
                    value={note}
                    maxLength={1000}
                    placeholder="For example: one scan holding the original and both amendments"
                    onChange={(event) => setNote(event.target.value)}
                />
                <FieldError message={fieldError("note")} />
            </div>

            {error ? (
                <Alert variant="destructive">
                    <AlertTitle>The document was not imported</AlertTitle>
                    <AlertDescription>{error.message}</AlertDescription>
                </Alert>
            ) : null}

            <div className="flex gap-2">
                <Button type="submit" disabled={saving}>
                    {saving ? "Importing…" : "Import"}
                </Button>
                <Button asChild variant="outline">
                    <a href={page.listUrl}>Cancel</a>
                </Button>
            </div>
        </form>
    );
}
