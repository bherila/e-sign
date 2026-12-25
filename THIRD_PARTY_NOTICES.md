# Third-party notices

The original application code in this repository is licensed under the MIT License
(see [LICENSE](LICENSE)). Dependencies retain their own licenses. "MIT application" does
not mean "every bundled dependency is MIT".

This file is generated from the production dependency inventory and must be regenerated
whenever `composer.lock` or `pnpm-lock.yaml` changes. The `licenses` job in
`.github/workflows/ci.yml` produces the same inventory on every run that touches a lock
file and fails the build on a license that is not allowed.

- **Generated from:** `composer licenses --format=json` after `composer install --no-dev`,
  and `pnpm licenses list --json --prod`.
- **Checked by:** `scripts/check-licenses.php` (allowlist + per-package exceptions).
- **Inventory date:** 2026-12-25.
- **Counts:** 137 Composer production packages, 66 pnpm production packages. The pnpm table
  below lists 68 rows because `react-is` and `reselect` are each installed at two versions; the
  count is of distinct packages, the table is of installed versions.

Development-only dependencies (test runners, linters, build tooling) are excluded: they are
not distributed in the Docker image or the cPanel bundle and carry no distribution
obligations. They are still subject to the repository's dependency policy.

## SBOM

The `licenses` CI job uploads a `license-inventory` artifact (30-day retention) containing
`composer-licenses.json`, `pnpm-licenses.json`, and `sbom.cdx.json` — a CycloneDX 1.6 JSON BOM
with one component per production package, each carrying a `purl` and its license.

The BOM is assembled by `scripts/check-licenses.php` from the two license inventories rather
than by the CycloneDX tooling. `cyclonedx/cyclonedx-php-composer` was evaluated and rejected:
it is a Composer *plugin*, so it needs an `allow-plugins` entry, it pulls six further packages
(`cyclonedx/cyclonedx-library`, `opis/json-schema`, `opis/uri`, `opis/string`,
`package-url/packageurl-php`, `composer/spdx-licenses`), and being a dev dependency it is
absent from the `--no-dev` install the job needs in order to see the production tree at all.
`@cyclonedx/cyclonedx-npm` would add an npm-side toolchain to a pnpm project.

The trade-off: the generated BOM lists components and licenses but has no `dependencies` graph,
so it answers "what is in the distribution and under what terms" and not "what depends on what".
That is the question the notices and the license gate exist to answer. If a dependency graph is
ever needed, revisit the plugin.

## License summary

| License | Composer | pnpm | Notes |
|---|---|---|---|
| MIT | 106 | 50 | |
| LGPL-3.0-or-later | 14 | 0 | The `tecnickcom/tc-lib-*` PDF engine family — see below. |
| ISC | 0 | 12 | |
| BSD-3-Clause | 7 | 1 | |
| Apache-2.0 | 8 | 2 | The three AWS packages, `phpoption/phpoption`, and the MCP SDK with its JSON Schema validator (`mcp/sdk`, `opis/json-schema`, `opis/string`, `opis/uri`), plus `pdfjs-dist` alongside `class-variance-authority` — see below. |
| BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only | 2 | 0 | `nette/schema`, `nette/utils`. Disjunctive: **we take BSD-3-Clause** and no GPL obligation attaches. |
| MIT AND ISC AND BSD-3-Clause | 0 | 1 | `victory-vendor`. All three permissive licenses apply. |

## No AGPL, and no GPL obligation

**Confirmed: no AGPL-licensed code is vendored, in either ecosystem, at any depth of the
production tree.** DocuSeal, Documenso, and OpenSign are AGPL-family products; none of them
is a dependency here, and none of their code is copied into this repository
(`docs/adr/0001-independent-mit-application.md`).

The only GPL identifiers anywhere in the production inventory are the alternatives offered by
`nette/schema` and `nette/utils`, which are triple-licensed `BSD-3-Clause OR GPL-2.0-only OR
GPL-3.0-only`. A disjunctive set is the recipient's choice; we choose BSD-3-Clause. No
copyleft obligation follows from those two packages.

`scripts/check-licenses.php` fails the build on AGPL, on GPL (non-Lesser), on a missing or
unknown license, and on anything not explicitly allowed. LGPL is accepted for
`tecnickcom/*` and nowhere else, so a future LGPL dependency in any other package is a
build failure until someone makes the licensing decision deliberately.

## LGPL handling for the PDF engine

`tecnickcom/tc-lib-pdf` and its 13 `tc-lib-*` companions are LGPL-3.0-or-later and are the
Stage 0 PDF engine candidate (`docs/adr/0004-pdf-engine-candidate.md`); the sealing half of
that evaluation has since passed, see [`docs/stage0/sealing.md`](docs/stage0/sealing.md). The position and the
obligations are stated in full in
[`docs/adr/0005-lgpl-dependency-handling.md`](docs/adr/0005-lgpl-dependency-handling.md).
In summary:

- **Unmodified Composer dependency.** The library is installed by Composer from Packagist at
  the version pinned in `composer.lock`. No `tc-lib-*` source is copied into this repository,
  patched, forked, or vendored. Any change we ever need goes upstream or into a separately
  licensed fork — never into `vendor/` and never into `app/`.
- **Source availability.** Upstream source: <https://github.com/tecnickcom/tc-lib-pdf> (and
  the sibling `tc-lib-*` repositories under the same organisation). The exact versions we
  distribute are recorded in `composer.lock`, which is committed, so any recipient can obtain
  byte-identical source for the version they received.
- **Replaceability.** The engine sits behind our own domain interfaces, and it is a plain
  Composer requirement. A recipient can replace it with a modified version by editing
  `composer.json`/`composer.lock` and re-running `composer install`, without rebuilding
  anything of ours. The Docker image and the cPanel bundle both keep `vendor/` as an ordinary
  directory tree — no bytecode bundling, no phar packing, no stripping — so relinking is a
  file replacement.
- **Notices ship with the artifacts.** The production Docker image copies the repository root
  into the image (`.docker/Dockerfile`, `production` stage), so this file and `LICENSE` are
  present at `/var/www/html`. The cPanel bundle names them explicitly in the rsync payload
  (`.github/workflows/deploy.yml`). Both artifacts also carry `vendor/tecnickcom/*` with the
  upstream `LICENSE` file in each package directory.
- **Honest labelling.** The library is LGPL. Do not describe it, or the application as a
  whole, as MIT-licensed.

## Serving PDF.js locally

`pdfjs-dist` (Apache-2.0) renders the document in the visual field editor and, later, on the
signing pages. AGENTS.md forbids a third-party CDN on either surface, and PDF.js falls back to
its published CDN for several resources unless it is told otherwise, so "served locally" is a
set of explicit settings rather than a default:

| Part | How it reaches the browser from this origin |
|---|---|
| The library | A normal ES module import, bundled by Vite into the editor's lazy chunk. |
| The worker | `import workerUrl from 'pdfjs-dist/build/pdf.worker.min.mjs?url'`, emitted into `public/build` as an asset and assigned to `GlobalWorkerOptions.workerSrc`. |
| `cmaps/`, `standard_fonts/`, `wasm/`, `iccs/` | Fetched by path at runtime, one file at a time, so no import exists for a bundler to follow. The plugin in `vite.config.ts` copies them to `public/vendor/pdfjs/` on every dev start and every build, and `pdfjs.ts` points `cMapUrl`, `standardFontDataUrl`, `wasmUrl` and `iccUrl` at that path. |
| The text layer's stylesheet | Not imported: the `.textLayer` rules the signing review needs are adapted from `pdfjs-dist/web/pdf_viewer.css` into `resources/css/app.css`, with a comment naming the source, and ship in the application's own stylesheet. |

The copies are generated, not committed (`/public/vendor` is in `.gitignore`), and
`node_modules/pdfjs-dist/LICENSE` is copied alongside them so the licence travels with the
distributed files. `wasm/` and `iccs/` carry their own upstream `LICENSE_*` files for JBIG2,
OpenJPEG and QCMS, and `standard_fonts/` carries `LICENSE_FOXIT` and `LICENSE_LIBERATION` for
the substituted fonts; all are copied verbatim.

`pdfjs-dist` declares one optional dependency, `@napi-rs/canvas`, which lets PDF.js rasterise a
page in Node. It is excluded by the `@napi-rs/canvas:optional` override in `pnpm-workspace.yaml` and is
therefore **not** installed or distributed: rendering happens in the browser, the production
runtime is PHP-only, and the image ships `public/build` rather than `node_modules`. Installing
it would add a platform-specific native binary, and its per-architecture siblings to the lock
file, for a code path nothing here reaches.

## Other notable terms

| Package | License | Notes |
|---|---|---|
| `bherila/auth-laravel` | MIT | Shared BWH authentication package (`docs/HANDOFF.md` §2). |
| `laravel/framework` and the Laravel ecosystem | MIT | |
| `aws/aws-sdk-php`, `aws/aws-crt-php` | Apache-2.0 | S3-compatible blob storage client. Apache-2.0 requires the NOTICE file to travel with the distribution; it ships inside `vendor/aws/`. |
| `aws/aws-php-sns-message-validator` | Apache-2.0 | SNS message signature verification for the SES mail-feedback endpoint (issue #35). Three files, no transitive dependency of its own beyond `ext-openssl` and `psr/http-message`, both already present. AWS publishes the canonical string-to-sign per SNS message type; `AGENTS.md` forbids re-deriving that locally when a maintained library exists. Same NOTICE obligation, satisfied the same way. |
| `mcp/sdk`, `opis/json-schema`, `opis/string`, `opis/uri` | Apache-2.0 | The Model Context Protocol SDK for the MCP endpoint (issue #240, [docs/api/mcp-v1.md](docs/api/mcp-v1.md)) and the JSON Schema validator it checks tool input and output with. Same NOTICE obligation as the AWS packages, satisfied the same way: each package's license files ship inside `vendor/`. |
| `bherila/mcp-laravel-bridge` | MIT | Shared BWH package that adapts the MCP SDK to Laravel: the operation registry, schemas from the OpenAPI document, the HTTP edge, and the in-process transport. |
| `nette/schema`, `nette/utils` | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only | We take BSD-3-Clause. |
| `victory-vendor` | MIT AND ISC AND BSD-3-Clause | Transitive dependency of `recharts`. |
| `pdfjs-dist` | Apache-2.0 | The PDF renderer for the preparation and signing pages (issue #22). Served entirely from this origin — see [Serving PDF.js locally](#serving-pdfjs-locally). Apache-2.0 requires its `LICENSE` and any `NOTICE` to travel with the distribution; they ship inside the copied `public/vendor/pdfjs/` directories and in `node_modules/pdfjs-dist/LICENSE` in the source distribution. |

Fonts used in signature rendering are not yet chosen. When they are, each font's license and
attribution must be added to this file before the font is committed or bundled; a font does
not inherit the application license.

Fonts, logos, templates, sample agreements, and documentation reproduced from third parties do
not inherit the application license. Public fixtures use synthetic agreements and synthetic
identities only.

The pinned Firma OpenAPI document is deliberately **not** vendored, because no redistribution
license is published for it. See `tests/Fixtures/firma/SCHEMA.md`.

## CI-only tooling — not distributed

**Nothing in this section ships.** The `licenses` CI job and everything above cover the
Composer and pnpm trees, which are what the Docker image and the cPanel bundle contain. The
independent validators are a third category: they run only in CI, against synthetic artifacts,
and they are excluded from both distributions — `tools/` by `.dockerignore`, and by the
explicit file list in `scripts/build-release.sh`, which copies named directories rather than
the whole tree. The repository's runtime is PHP only (`AGENTS.md`); no Java or Python reaches
production.

They are recorded here anyway, because "the licence checker does not see it" is not the same
as "its licence does not matter", and a reader auditing this repository should not have to
reconstruct the list from a `pom.xml`.

### European Commission DSS — `pades-profile` job, `scripts/validate-pades-profile.sh`

Pinned in `tools/dss/pom.xml`. Used unmodified, as a separate CI-only process that reads PDFs
and writes reports; nothing is linked into the application and no DSS source is copied into
this repository.

| Component | Version | License |
|---|---|---|
| `eu.europa.ec.joinup.sd-dss:dss-pades-pdfbox`, `dss-pades`, `dss-cades`, `dss-cms`, `dss-cms-object`, `dss-document`, `dss-validation`, `dss-spi`, `dss-model`, `dss-enumerations`, `dss-alert`, `dss-utils`, `dss-utils-apache-commons`, `dss-crl-parser`, `dss-crl-parser-x509crl`, `dss-policy-jaxb`, `dss-i18n`, `dss-xml-common`, `dss-jaxb-common`, `dss-jaxb-parsers`, `dss-diagnostic-jaxb`, `dss-simple-report-jaxb`, `dss-simple-certificate-report-jaxb`, `dss-detailed-report-jaxb`, `specs-validation-report`, `specs-xades`, `specs-xmldsig`, `specs-trusted-list-v211` | 6.5 | LGPL-2.1-or-later |
| `org.apache.pdfbox:pdfbox`, `pdfbox-io`, `fontbox` | 3.0.8 | Apache-2.0 |
| `org.bouncycastle:bcpkix-jdk18on`, `bcprov-jdk18on`, `bcutil-jdk18on` | 1.85 | Bouncy Castle Licence (MIT-style) |
| `org.apache.commons:commons-lang3` | 3.20.0 | Apache-2.0 |
| `org.apache.commons:commons-collections4` | 4.6.0 | Apache-2.0 |
| `commons-codec:commons-codec` | 1.18.0 | Apache-2.0 |
| `commons-io:commons-io` | 2.22.0 | Apache-2.0 |
| `commons-logging:commons-logging` | 1.4.0 | Apache-2.0 |
| `jakarta.xml.bind:jakarta.xml.bind-api` | 3.0.1 | EDL 1.0 (BSD-3-Clause) |
| `com.sun.activation:jakarta.activation` | 2.0.1 | EDL 1.0 (BSD-3-Clause) |
| `com.sun.istack:istack-commons-runtime` | 4.0.1 | EDL 1.0 (BSD-3-Clause) |
| `org.glassfish.jaxb:jaxb-runtime`, `jaxb-core`, `txw2` | 3.0.2 | EDL 1.0 (BSD-3-Clause) |
| `org.slf4j:slf4j-api` | 2.0.18 | MIT |
| `org.slf4j:slf4j-simple` | 2.0.17 | MIT |

47 artifacts in total, resolved transitively from the five direct dependencies plus the SLF4J
binding named in `tools/dss/pom.xml`. Regenerate the list with:

```bash
cd tools/dss && mvn org.codehaus.mojo:license-maven-plugin:2.6.0:add-third-party
```

**On the LGPL.** DSS is LGPL-2.1-or-later, the same family as the `tecnickcom/tc-lib-*` PDF
engine handled under [LGPL handling for the PDF engine](#lgpl-handling-for-the-pdf-engine) —
but the obligations there are about *distribution*, and this code is not distributed. It is
fetched from Maven Central by a CI job, run, and discarded with the runner. No LGPL notice
obligation attaches to the Docker image or the release bundle on its account.

`tools/dss/validation-policy.xml` is a different matter: it **is** committed to this
repository. It is DSS's own default validation policy (`policy/constraint.xml`, from
`dss-policy-jaxb-6.5.jar`) copied with two marked edits, so it is a modified copy of an
LGPL-2.1 work. The file's header states its provenance, names both edits, and gives the exact
command to diff it against the original, which is what the licence asks of a modified copy.

### pyHanko — `validation` job, `scripts/validate-seal.sh`

| Component | Version | License |
|---|---|---|
| `pyHanko` | 0.37.0 | MIT |
| `pyhanko-cli` | 0.5.0 | MIT |

Installed into a throwaway virtualenv by the job and never committed. Its transitive tree
(`asn1crypto`, `cryptography`, `pyhanko-certvalidator`, and the rest) is resolved at install
time and is not pinned here; nothing from it is distributed either.

## Composer production dependencies (137)

| Package | Version | License |
|---|---|---|
| `aws/aws-crt-php` | 1.2.7 | Apache-2.0 |
| `aws/aws-php-sns-message-validator` | 1.10.3 | Apache-2.0 |
| `aws/aws-sdk-php` | 3.415.6 | Apache-2.0 |
| `bherila/auth-laravel` | 0.35.2 | MIT |
| `bherila/mcp-laravel-bridge` | 0.8.0 | MIT |
| `brick/math` | 1.0.0 | MIT |
| `carbonphp/carbon-doctrine-types` | 3.2.1 | MIT |
| `defuse/php-encryption` | 2.4.0 | MIT |
| `dflydev/dot-access-data` | 3.0.3 | MIT |
| `doctrine/deprecations` | 1.2.0 | MIT |
| `doctrine/inflector` | 2.1.1 | MIT |
| `doctrine/lexer` | 3.0.3 | MIT |
| `dragonmantank/cron-expression` | 3.6.1 | MIT |
| `egulias/email-validator` | 4.0.5 | MIT |
| `firebase/php-jwt` | 7.3.1 | BSD-3-Clause |
| `fruitcake/php-cors` | 1.4.0 | MIT |
| `graham-campbell/result-type` | 1.2.0 | MIT |
| `guzzlehttp/guzzle` | 8.8.1 | MIT |
| `guzzlehttp/promises` | 3.2.1 | MIT |
| `guzzlehttp/psr7` | 3.8.0 | MIT |
| `guzzlehttp/uri-template` | 2.0.1 | MIT |
| `laravel/framework` | 13.49.0 | MIT |
| `laravel/passport` | 13.14.0 | MIT |
| `laravel/prompts` | 0.3.29 | MIT |
| `laravel/serializable-closure` | 2.2.0 | MIT |
| `laravel/tinker` | 3.2.0 | MIT |
| `lcobucci/jwt` | 5.7.0 | BSD-3-Clause |
| `league/commonmark` | 2.11.5 | BSD-3-Clause |
| `league/config` | 1.2.0 | BSD-3-Clause |
| `league/event` | 3.0.3 | MIT |
| `league/flysystem` | 3.36.0 | MIT |
| `league/flysystem-aws-s3-v3` | 3.35.3 | MIT |
| `league/flysystem-local` | 3.35.3 | MIT |
| `league/mime-type-detection` | 1.17.0 | MIT |
| `league/oauth2-server` | 9.5.0 | MIT |
| `league/uri` | 7.10.1 | MIT |
| `league/uri-interfaces` | 7.10.1 | MIT |
| `mcp/sdk` | 0.10.0 | Apache-2.0 |
| `monolog/monolog` | 3.14.0 | MIT |
| `mtdowling/jmespath.php` | 2.11.0 | MIT |
| `nesbot/carbon` | 3.16.1 | MIT |
| `nette/schema` | 1.4.0 | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only |
| `nette/utils` | 4.1.6 | BSD-3-Clause OR GPL-2.0-only OR GPL-3.0-only |
| `nikic/php-parser` | 5.10.0 | BSD-3-Clause |
| `nunomaduro/termwind` | 2.4.1 | MIT |
| `opis/json-schema` | 2.6.3 | Apache-2.0 |
| `opis/string` | 2.2.0 | Apache-2.0 |
| `opis/uri` | 1.2.0 | Apache-2.0 |
| `paragonie/constant_time_encoding` | 3.1.5 | MIT |
| `paragonie/random_compat` | 9.99.100 | MIT |
| `php-http/discovery` | 1.22.0 | MIT |
| `phpdocumentor/reflection-common` | 2.2.1 | MIT |
| `phpdocumentor/reflection-docblock` | 6.0.3 | MIT |
| `phpdocumentor/type-resolver` | 2.1.0 | MIT |
| `phpoption/phpoption` | 1.10.0 | Apache-2.0 |
| `phpseclib/phpseclib` | 4.0.5 | MIT |
| `phpstan/phpdoc-parser` | 2.6.1 | MIT |
| `psr/clock` | 1.0.0 | MIT |
| `psr/container` | 2.0.2 | MIT |
| `psr/event-dispatcher` | 1.0.0 | MIT |
| `psr/http-client` | 1.0.3 | MIT |
| `psr/http-factory` | 1.1.0 | MIT |
| `psr/http-message` | 2.0 | MIT |
| `psr/http-server-handler` | 1.0.2 | MIT |
| `psr/http-server-middleware` | 1.0.2 | MIT |
| `psr/log` | 3.0.2 | MIT |
| `psr/simple-cache` | 3.0.0 | MIT |
| `psy/psysh` | 0.12.24 | MIT |
| `ramsey/collection` | 2.1.1 | MIT |
| `ramsey/uuid` | 4.10.0 | MIT |
| `spatie/laravel-csp` | 3.33.0 | MIT |
| `spatie/laravel-package-tools` | 1.93.3 | MIT |
| `spomky-labs/aes-key-wrap` | 7.0.2 | MIT |
| `spomky-labs/cbor-php` | 3.5.1 | MIT |
| `spomky-labs/pki-framework` | 1.7.0 | MIT |
| `symfony/brevo-mailer` | 8.2.0 | MIT |
| `symfony/clock` | 8.2.0 | MIT |
| `symfony/console` | 8.2.2 | MIT |
| `symfony/css-selector` | 8.2.1 | MIT |
| `symfony/deprecation-contracts` | 3.8.1 | MIT |
| `symfony/error-handler` | 8.2.2 | MIT |
| `symfony/event-dispatcher` | 8.2.1 | MIT |
| `symfony/event-dispatcher-contracts` | 3.8.1 | MIT |
| `symfony/filesystem` | 8.2.2 | MIT |
| `symfony/finder` | 8.2.2 | MIT |
| `symfony/http-client` | 8.2.2 | MIT |
| `symfony/http-client-contracts` | 3.8.1 | MIT |
| `symfony/http-foundation` | 8.2.2 | MIT |
| `symfony/http-kernel` | 8.2.2 | MIT |
| `symfony/mailer` | 8.2.2 | MIT |
| `symfony/mime` | 8.2.2 | MIT |
| `symfony/polyfill-ctype` | 1.37.0 | MIT |
| `symfony/polyfill-deepclone` | 1.44.1 | MIT |
| `symfony/polyfill-intl-grapheme` | 1.44.1 | MIT |
| `symfony/polyfill-intl-idn` | 1.43.0 | MIT |
| `symfony/polyfill-intl-normalizer` | 1.43.0 | MIT |
| `symfony/polyfill-mbstring` | 1.44.1 | MIT |
| `symfony/polyfill-php80` | 1.43.0 | MIT |
| `symfony/polyfill-php81` | 1.38.1 | MIT |
| `symfony/polyfill-php82` | 1.43.0 | MIT |
| `symfony/polyfill-php84` | 1.43.0 | MIT |
| `symfony/polyfill-php85` | 1.44.0 | MIT |
| `symfony/polyfill-php86` | 1.44.1 | MIT |
| `symfony/polyfill-time` | 1.42.0 | MIT |
| `symfony/process` | 8.2.2 | MIT |
| `symfony/property-access` | 8.2.2 | MIT |
| `symfony/property-info` | 8.2.2 | MIT |
| `symfony/psr-http-message-bridge` | 8.2.2 | MIT |
| `symfony/routing` | 8.2.2 | MIT |
| `symfony/serializer` | 8.2.2 | MIT |
| `symfony/service-contracts` | 3.8.1 | MIT |
| `symfony/string` | 8.2.2 | MIT |
| `symfony/translation` | 8.2.2 | MIT |
| `symfony/translation-contracts` | 3.8.1 | MIT |
| `symfony/type-info` | 8.2.1 | MIT |
| `symfony/uid` | 8.2.1 | MIT |
| `symfony/var-dumper` | 8.2.1 | MIT |
| `tecnickcom/tc-lib-barcode` | 2.18.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-color` | 3.3.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-file` | 3.10.2 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf` | 8.95.3 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-encrypt` | 2.13.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-filter` | 2.12.2 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-font` | 4.15.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-graph` | 2.21.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-image` | 3.17.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-page` | 4.21.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-parser` | 3.18.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-pdf-sign` | 2.1.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-unicode` | 3.5.1 | LGPL-3.0-or-later |
| `tecnickcom/tc-lib-unicode-data` | 3.2.1 | LGPL-3.0-or-later |
| `tijsverkoyen/css-to-inline-styles` | 2.4.0 | BSD-3-Clause |
| `vlucas/phpdotenv` | 5.8.1 | BSD-3-Clause |
| `voku/portable-ascii` | 2.1.1 | MIT |
| `web-auth/cose-lib` | 4.9.1 | MIT |
| `web-auth/webauthn-lib` | 5.4.1 | MIT |
| `webmozart/assert` | 2.6.0 | MIT |

## pnpm production dependencies (66 packages, 68 installed versions)

| Package | Version | License |
|---|---|---|
| `@babel/runtime` | 8.1.8 | MIT |
| `@base-ui/react` | 1.10.0 | MIT |
| `@base-ui/utils` | 0.6.0 | MIT |
| `@date-fns/tz` | 1.5.0 | MIT |
| `@floating-ui/core` | 1.8.1 | MIT |
| `@floating-ui/dom` | 1.8.1 | MIT |
| `@floating-ui/react-dom` | 2.1.10 | MIT |
| `@floating-ui/utils` | 0.2.13 | MIT |
| `@hookform/resolvers` | 7.0.27 | MIT |
| `@reduxjs/toolkit` | 2.17.0 | MIT |
| `@standard-schema/spec` | 1.1.0 | MIT |
| `@standard-schema/utils` | 0.3.0 | MIT |
| `@types/d3-array` | 3.2.2 | MIT |
| `@types/d3-color` | 3.1.3 | MIT |
| `@types/d3-ease` | 3.0.2 | MIT |
| `@types/d3-interpolate` | 3.0.4 | MIT |
| `@types/d3-path` | 3.1.1 | MIT |
| `@types/d3-scale` | 4.0.9 | MIT |
| `@types/d3-shape` | 3.2.0 | MIT |
| `@types/d3-time` | 3.0.4 | MIT |
| `@types/d3-timer` | 3.0.2 | MIT |
| `class-variance-authority` | 0.7.1 | Apache-2.0 |
| `classnames` | 2.5.1 | MIT |
| `clsx` | 2.1.1 | MIT |
| `currency.js` | 2.0.4 | MIT |
| `d3-array` | 3.2.5 | ISC |
| `d3-color` | 3.1.1 | ISC |
| `d3-ease` | 3.0.2 | BSD-3-Clause |
| `d3-format` | 3.1.3 | ISC |
| `d3-interpolate` | 3.0.2 | ISC |
| `d3-path` | 3.1.1 | ISC |
| `d3-scale` | 4.0.3 | ISC |
| `d3-shape` | 3.2.1 | ISC |
| `d3-time` | 3.1.1 | ISC |
| `d3-time-format` | 4.1.1 | ISC |
| `d3-timer` | 3.0.2 | ISC |
| `date-fns` | 4.4.0 | MIT |
| `decimal.js-light` | 2.5.1 | MIT |
| `es-toolkit` | 1.54.0 | MIT |
| `eventemitter3` | 5.0.4 | MIT |
| `immer` | 11.2.26 | MIT |
| `internmap` | 2.0.3 | ISC |
| `js-tokens` | 4.0.0 | MIT |
| `lodash` | 4.18.1 | MIT |
| `loose-envify` | 1.4.0 | MIT |
| `lucide-react` | 1.96.0 | ISC |
| `object-assign` | 4.1.1 | MIT |
| `pdfjs-dist` | 6.5.438 | Apache-2.0 |
| `prop-types` | 15.8.1 | MIT |
| `react` | 19.3.1 | MIT |
| `react-day-picker` | 10.0.3 | MIT |
| `react-dom` | 19.3.1 | MIT |
| `react-hook-form` | 7.94.0 | MIT |
| `react-is` | 16.13.1 | MIT |
| `react-is` | 19.3.1 | MIT |
| `react-redux` | 9.3.2 | MIT |
| `recharts` | 3.11.3 | MIT |
| `redux` | 5.0.1 | MIT |
| `redux-thunk` | 3.1.0 | MIT |
| `reselect` | 5.2.0 | MIT |
| `reselect` | 5.4.0 | MIT |
| `scheduler` | 0.28.0 | MIT |
| `sonner` | 2.0.8 | MIT |
| `tailwind-merge` | 3.7.3 | MIT |
| `tiny-invariant` | 1.3.3 | MIT |
| `use-sync-external-store` | 1.7.0 | MIT |
| `victory-vendor` | 38.2.1 | MIT AND ISC AND BSD-3-Clause |
| `zod` | 4.6.7 | MIT |
