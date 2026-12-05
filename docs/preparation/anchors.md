# Anchor placement

An anchor is a *request* carried in a field document: find this text, then put the field's
rectangle relative to it. This describes the resolver that answers one — what counts as an answer,
what it records, and what it refuses.

The document shape is [field-schema.md](field-schema.md); this is the semantics behind it.

> **Where resolution runs.** Publishing a template version resolves every anchor against the
> revision it snapshots ([templates.md](templates.md)), as an early warning while a sender can still
> fix it. Sending an envelope resolves again, authoritatively, because an envelope does not have to
> come from a template: the resolved rectangles, and any field an absent optional anchor omitted, are
> stored in the same statement as the transition to `sent`, and nothing re-resolves afterwards.

## What resolution is

`Text\AnchorResolver` matches an exact, case-sensitive string against decoded text runs — a real
content-stream parse, never a regular expression over compressed bytes — and returns where the text
was and where the field goes. `Anchoring\SchemaAnchorResolver` is the field-document half: it walks
a document, resolves every anchored field, and hands back a new document or refuses the old one.

Four rules, and none of them is a preference.

1. **An anchor is searched on the page its field declares.** A field states its page, the page is
   checked against the document, and an anchor that could move a field to another page would make
   that statement a suggestion. Scoping the search is also what lets "matched twice" mean something
   a sender can act on. The Firma-compatible facade lets an anchored field leave its page out at
   creation, as upstream's anchor tags do: it finds the one page in the document where the text
   occurs, exactly once, and stores the field on that page. The schema still states a page, so
   this rule holds from then on (docs/api/firma-compat-v1.md, "Anchors").
2. **`replace` writes the rectangle; `cross_check` checks it.** In `cross_check` the declared
   rectangle survives untouched and a disagreement beyond the tolerance is a refusal — never a
   silent move in either direction.
3. **A resolved rectangle must land on its page.** It is built from where the text turned out to be
   plus the caller's offset, so nothing before resolution knows whether it fits. A field a signer
   cannot reach is refused rather than stored. The *matched text's* own box is not checked that
   way and must not be: a heading's ascender routinely crosses the top of the CropBox.
4. **Absent is only acceptable when the document says so, and only for an optional field.** Then
   the field is omitted rather than placed at its placeholder. Ambiguity is never acceptable.

Every failure in a document is collected, not thrown at the first one, and each names the field,
the anchor text, and what was actually found.

## The geometry, exactly

The resolved rectangle is the corner of the matched text named by `origin`, displaced by `offset`,
at **the field's own width and height**. An anchor decides where a field goes and never how big it
is. That single sentence is the whole placement rule, and `Anchoring\ReceiptVerifier` is it written
as a check.

The verifier judges a receipt's width and height against the field **as submitted**, and the placed
field on its own: in `replace` mode the placed rectangle is copied from the receipt, so comparing
those two would compare the receipt with itself and accept any size (#120). The placed field must
then be exactly the receipt's rectangle in `replace` mode, and exactly the declared one in
`cross_check` mode.

## A receipt is a record, never a licence to skip

`anchor.resolved` records what resolution found: the digest of the bytes the text was located in,
the page, the occurrence taken, the measured text box, and the resulting placement.

It does not let resolution be skipped. A receipt binds a document, a page and an occurrence — but
not the anchor *text*, the origin corner, or the offset — so honouring one would let an edited
request keep the answer to the question it used to ask, and a required anchor whose text is no
longer in the document would place silently at the old coordinates instead of failing. Resolution
is a pure function of the request and the bytes: re-running it on an unchanged pair costs one parse
and returns the same rectangle.

The receipt is checked against the request that produced it, and the resolver checks **its own**
output before returning it. A failure there is this service contradicting itself: it raises
`AnchorResolutionDefect` (`anchor_resolution_defect`), a server failure, and nothing is stored. It
is deliberately not one of the refusals below, because no change to the document could fix it, and
reporting it as one would tell a sender to edit a document that is valid.

### Why the checks live here

They used to live in the field-schema validator, and they did not work there. A receipt is the
output of a computation, and *could the resolver have produced this?* has no referent in a
component that does not contain the resolver: five successive review rounds each found another
property of that output the validator did not know it should assert, because there was nothing to
check the assertions against.

Beside the resolver the question is answerable by asking. `ReceiptVerifierTest` runs the real
resolver over every combination of occurrence, origin, offset, placement and page geometry, and
requires each receipt to satisfy every rule *and* every single-value mutation of it to break one.
A verifier that accepted everything would pass the first half and fail the second.

One limit is worth stating rather than hiding: `anchor_rect` is a measurement, and only the corner
named by `origin` reaches the placement. So a receipt can misreport the *size* of the text it
matched whenever that size does not feed the chosen corner, and the request alone cannot tell —
checking it would need the document, which is the resolver's input and not the receipt's. The
mutation test encodes exactly which combinations can and cannot catch it.

## What is refused

| Code | Refused |
|---|---|
| `page_out_of_range` | the field names a page the document does not have, so its anchor could not be looked for at all |
| `anchor_not_found` | a required anchor's text is not on the field's page |
| `anchor_ambiguous` | `occurrence: "sole"` matched more than once |
| `anchor_occurrence_out_of_range` | `occurrence: n` with fewer than *n* matches |
| `anchor_resolved_off_page` | the offset put the rectangle off the page it was found on, or further from the origin than a receipt can record |
| `anchor_cross_check_failed` | a `cross_check` resolved further than its tolerance from the declared rectangle |
| `anchor_text_unreadable` | the bytes were read and could not be parsed, or reading them crossed a resource ceiling |

Each carries a JSON Pointer to the member the sender has to change. That is the anchor for all of
them but the first: a field on a page the document does not have has a correct anchor and an
incorrect `page`, so it points at `/fields/{n}/page`, which is where the field-schema validator's
own page-range error points too.

`anchor_resolved_off_page` covers two bounds, and the message says which. A rectangle that leaves
the page is refused because a signer cannot reach it. A rectangle further than 14400 pt from the
origin — PDF's largest page side — is refused for a different reason: `anchor.resolved.rect` is
bounded by the schema even though the field's own `rect` is not, so writing one would produce a
document this service could not read back on the next request. Both are reachable only through the
offset, since the measurement it is applied to is bounded already.

A document that could not be **read** is a different thing from one that could not be parsed:
storage failures raise `AnchorDocumentUnavailable`, which is a retryable server failure rather than
a validation error, and the disk name and object path go to the log rather than to a response.

## Reading one document is one budget

Preflight's ceilings describe the document — its size, its object count, its streams — and a file
can satisfy every one of them while holding millions of small text-showing operators in a single
allowed content stream. Resolution therefore carries its own budget, built from the same
`PreflightLimits` the upload was inspected under, and every phase of reading the document is charged
to that one budget, through the reporting described in [documents.md](documents.md):

| Phase | Charged as |
|---|---|
| Parsing the object graph | objects and decoded bytes, as they are read |
| Walking the content streams | bytes scanned, glyphs decoded, one step per operation |
| Page sizes, when the stored report has none | nothing more: the text and the pages come from one read, through `PdfTextLocator::read()` |
| Matching the anchors against the runs | every run considered, bytes searched, matches found — while it scans |

Three of those used to escape it:
1. **A separate preflight.** The page-size fallback was first a second preflight, which builds a
   budget of its own. It was charged to nobody, could spend a whole second window, and when its
   private ceiling tripped it returned a report with no pages, which surfaced as a storage outage.
2. **A second read on the same budget.** The fallback then became a second read through the
   locator. That decoded the document twice and charged every decoded byte twice, so a document
   inside `max_decompressed_bytes` could be refused on the duplicate decode.
3. **An unmetered filter.** Matching looked at the budget once per anchored field, *before* the
   scan, so one field over a very large run set was a single unmetered filter, sort and substring
   search.

The candidates are now gathered run by run under the budget. The sort is still one native call,
which nothing can charge while it runs. It is bounded by its input: at most the runs extraction
produced, each of which the same budget already paid for.

A ceiling crossed in any phase reaches the sender as `anchor_text_unreadable`, one problem per
anchored field, with the limit that stopped it in the log and never in the response. So does a
document whose pages cannot be read: that will not read on retry, so it is not reported as the
retryable `AnchorDocumentUnavailable`, which stays for storage failures and bytes that do not hash
to their row.

## The bytes are proved, not assumed

`Documents\RevisionBytes` reads a revision's object and re-hashes it against the row before anyone
measures anything in it. A write-time check cannot see an object replaced afterwards, and measuring
replacement bytes while stamping the recorded digest would invite signers against a document the
envelope is not bound to — with finalization noticing only after signing.

Proven bytes are remembered for the life of the request, which is what lets a caller resolve once
and a later step in the same request resolve again without a second read.
