# Drafting: Markdown and LaTeX to PDF

A **draft** is a document written as Markdown or LaTeX, with `{{ variable }}` placeholders. Drafting renders it to a PDF with the placeholders filled in. That PDF then goes through the same intake as an uploaded one (`DocumentIntake`), so it gets the same preflight, storage and review revision as any other document before anyone is asked to sign it.

This page covers:

- what renders and how variables are substituted;
- what the sandbox confines;
- saved drafts, and how a draft becomes a document someone signs.

The code is in `app/Domain/Preparation/Drafting`.

## In the app

On **New agreement**, when drafting is switched on and an engine is installed, there is a third way to start, after "Start from a template" and "Or upload a PDF to send once": **"Or write it in Markdown or LaTeX"**. Only the formats this deployment renders are offered. The flow:

1. **Start from** a saved draft, or a new one. A draft can be saved to the workspace ("Save as a draft", then "Save changes"), so the same text can be reused.
2. **Write the source.** Every `{{ name }}` in it becomes an input under **Variables**.
3. **Preview PDF** renders it with the values given and shows the result, with a link to download it. Nothing is kept. The pages are drawn with the application's own PDF.js, as in the field editor. The browser's PDF viewer cannot be used: the CSP's `object-src 'none'` turns it off.
4. **Render and place fields** renders it into a document through the same intake as an upload. Then the flow is exactly the upload's: a one-off template, the field editor, and back to enter who the parties are.

If a saved draft has not been changed, it is rendered by its id, so the document's audit trail names it. If it was edited and not saved, it is rendered from the text on screen, and the audit trail names no draft.

## Routes

Each route is under `/workspaces/{workspace}`, in `routes/drafting.php`. Every route resolves the workspace inside the caller's memberships, so another workspace's draft is a 404.

| Route | Permission | What it does |
| --- | --- | --- |
| `GET /drafts` | `view` | Saved drafts, and `formats`: those this deployment renders |
| `POST /drafts`, `PATCH /drafts/{draft}`, `DELETE /drafts/{draft}` | `createTemplates` | Save, change and delete a draft (`name`, `format`, `source`). Deleting is soft, and a document made from the draft is untouched. |
| `GET /drafts/{draft}` | `view` | One draft, with `variables` |
| `POST /drafts/preview` | `createEnvelopes` | The rendered PDF, inline. Nothing is stored. |
| `POST /drafts/render` | `createEnvelopes` | Renders and takes the PDF in as a document. Answers like an upload: `201` with the document, or `422` with the preflight's refusing findings as `errors`. |

- **Inputs to preview and render.** Either `draft_id` (a saved draft, as stored) or `format` and `source`, never both, plus `values` (an object of strings) and, for render, `title`.
- **A refusal** is `{message, code, details}`, where `code` is one of the reasons under [Errors](#errors).
  - `engine_unavailable` is `503`, because it is the deployment's doing.
  - Every other reason is `422`.
- **Throttling.** Both routes run an engine inside the request, so they share the upload throttle.
- **Whitespace is kept.** The global `TrimStrings` middleware skips the drafting routes. Four leading spaces open a Markdown code block, and a value's own leading spaces and line breaks are kept on purpose. A draft's name and a document's title are trimmed by the routes themselves.

**Audit.** These events are recorded:

- `preparation.draft_created`, `preparation.draft_updated` and `preparation.draft_deleted`.
- `preparation.document_drafted`, beside intake's own `preparation.document_uploaded`. It names the draft (if any), the format, the engine, the variable names and the SHA-256 of the rendered PDF. Values are not recorded: they are printed in the document, and the document is what gets signed and sealed.
- The person who rendered the document is its uploader.

## Switching it on

Drafting is off by default (`ESIGN_DRAFTING_ENABLED=false`). Rendering runs a TeX engine over text a workspace member wrote, so a deployment opts in deliberately:

1. Install the engines. On Debian or Ubuntu: `apt install pandoc texlive-latex-recommended texlive-latex-extra`. `util-linux` 2.40 or later provides `setpriv` (required: see the sandbox below) and `prlimit`; Debian 13 and the production image have it, Ubuntu 24.04 does not. The kernel needs Landlock (Linux 5.13 or later, with `landlock` in its LSM list), which most distribution kernels enable.
2. Set `ESIGN_DRAFTING_ENABLED=true`, and point the `ESIGN_DRAFTING_*` binary settings at absolute paths if they are not in `/usr/bin`.
3. Run `php artisan esign:drafting:engines`. It shows each engine's version, which formats render here, whether the kernel applies the confinement, and whether file sizes are capped. It renders nothing.

What renders is only what is installed. If a format's engine is missing, that format is refused with `engine_unavailable`, naming the engine. It is never rendered by something else. Packages work the same way: a LaTeX draft can `\usepackage` anything in the installed TeX trees, and a package that is not installed is a render error naming it.

## Formats and engines

| Format | Engine | Command |
| --- | --- | --- |
| Markdown | Pandoc to LaTeX, then pdfTeX as below | `pandoc --sandbox --from=markdown-raw_tex-raw_html-raw_attribute --to=latex --standalone` |
| LaTeX | pdfTeX (`pdflatex`) | `pdflatex -no-shell-escape -interaction=nonstopmode -halt-on-error -file-line-error`, run twice (`ESIGN_DRAFTING_LATEX_PASSES`) so references and page totals resolve |

In Markdown, raw TeX, raw HTML and `{=latex}` blocks are switched off. A Markdown draft is text and Pandoc's own markup, and nothing in it reaches pdfTeX as LaTeX. A Markdown draft needs LaTeX only through Pandoc's own template; anyone who wants LaTeX writes a LaTeX draft.

Pandoc writes LaTeX, never the PDF itself. When Pandoc produces a PDF, it fetches every image a Markdown source names before pdfTeX runs, and `--sandbox` does not cover that step. Those images can be a URL, or any file the application can read. Written as LaTeX, an image is an `\includegraphics` that pdfTeX opens under the paranoid file rules below. A URL or a path outside the render directory is then a render error, and nothing is fetched or read.

Images are therefore not supported in either format. The render directory holds only the source, so there is nothing for an image to point at.

Left out on purpose:

- **LuaLaTeX.** Lua's `io` and `os` libraries open files without going through kpathsea, so the paranoid file settings below do not confine them.
- **XeLaTeX and Tectonic.** These are not verified. Both open fonts and images through more than kpathsea. An engine is added only once its confinement has been tested the way pdfTeX's is in `DraftRenderingTest`.

## Variables

A placeholder is `{{ name }}`. The spaces are optional. `name` is a lowercase letter followed by up to 63 lowercase letters, digits or underscores, the same vocabulary as a field's `prefill.variable`.

- **Fail closed, both ways.**
  - A placeholder with no value is `variables_missing`.
  - A value with no placeholder is `variables_unknown`; it is most likely a typo.
  - Both checks run before anything is rendered, so a mistake is an error, never a blank or a stray `{{ name }}` in a document someone signs.
- **One pass.** A value containing `{{ other }}` is text, not another placeholder.
- **Values are text, never markup.** Each format escapes every character that means something to it:
  - In LaTeX, the ten specials become `\&`, `\textbackslash{}` and so on, plus `<`, `>` and `|`, which the default font encoding would print as something else.
  - In Markdown, every ASCII punctuation character is backslash-escaped, and leading spaces become non-breaking spaces so a value cannot open a code block.
  - A line break in a value stays a line break: `\newline{}` in LaTeX, a hard break in Markdown.
- **Limits.**
  - A value must not be blank. Leaving a value blank is exactly the mistake substitution exists to catch.
  - A value is at most `ESIGN_DRAFTING_MAX_VALUE_BYTES` (4 KiB).
  - A value must be valid UTF-8 with no control characters other than line breaks and tabs.
  - A draft is at most `ESIGN_DRAFTING_MAX_SOURCE_BYTES` (256 KiB).
  - With every value filled in and escaped, it is at most `ESIGN_DRAFTING_MAX_EXPANDED_BYTES` (1 MiB). This is checked before the filled-in text is built. Without it, a short draft repeating one placeholder with a long value could grow to gigabytes in the application's own process.

Placeholders are matched anywhere in the source, including LaTeX's own braces. `{{x}}` with a bare name inside is a placeholder; anything else between double braces is left alone. If LaTeX really needs `{{name}}`, write `{ {name} }`.

Some parts of a source are not ordinary text. There a value's escaping would be printed as written, or would mean something else. A placeholder in one of them is refused with `placeholder_unsupported`, and `details.context` says which part:

- **`yaml_metadata`:** a Markdown YAML metadata block (the `---` lines at the top). YAML is a different language from Markdown:
  - `Acme: Inc.` is still a mapping in a plain YAML scalar;
  - `\,` is an invalid escape inside double quotes.

  Put the variable in the body instead, for example as a `#` heading.
- **`markdown_code`:** Markdown code, meaning a backtick span, a ```` ``` ```` or `~~~` fence, or a block indented four spaces. Code prints every character as written, so `acme_01` would show as `acme\_01`.
- **`latex_verbatim`:** in LaTeX, these print their text as written:
  - `\verb` and `\lstinline`;
  - the `verbatim`, `Verbatim`, `BVerbatim`, `LVerbatim`, `lstlisting` and `minted` environments;
  - `\url`, `\path`, `\nolinkurl`, and the address of `\href` (its label is ordinary text).

  Use `\texttt{{{ name }}}` for a value that should look like code.

No single escaping is right everywhere, so the variable has to move. Detection follows how Pandoc and LaTeX read a source closely enough for ordinary drafts. In the rare case it misses one, the preview shows a stray backslash; it never reads a value as markup.

## The sandbox

Each render runs in `DraftSandbox`:

- **A fresh directory** under `ESIGN_DRAFTING_WORK_PATH` (default `storage/app/drafting`). It holds only the source, and it is the engine's working directory, `HOME` and `TMPDIR`. It is removed afterwards, whatever happened.
- **Kernel file confinement.** Each engine runs under Landlock rules applied by `setpriv`. It can read and execute its own install (the engine's directory, and for a self-contained install such as TeX Live's `<root>/bin/<platform>/pdftex` the whole `<root>`). It can read and run the system's programs and read its shared libraries and data (`/usr/bin`, `/usr/lib`, `/usr/lib64`, `/usr/share`, `/etc/ld.so.cache`, and a distribution TeX's `/etc/texmf` and `/var/lib/texmf`): kpathsea runs `mktexpk`, a shell script, to generate a bitmap font that a document needs and the install lacks, and whatever it runs inherits the same rules. It can write `/dev/null`, and read and write the render directory, and nothing else: not the application, its `.env` or config cache, `/etc`, or `/usr/local`. This is what refuses `\input{/etc/passwd}`, `\openin`, `\includegraphics` of an outside file and `..` paths. TeX itself no longer refuses them: TeX Live 2026 made kpathsea's `openin_any` a no-op. Where `setpriv` is missing, or the kernel cannot apply the rules, every render is refused with `engine_unavailable`, and the formats are not offered. Nothing renders unconfined.
- **An empty environment** (`env -i`). No database password, mail key or app key is passed on. The variables that are set:
  - `PATH`.
  - `openout_any=p`. kpathsea's paranoid mode keeps what pdfTeX writes inside the directory. It does not confine reads (see above).
  - `shell_escape=f`, with `-no-shell-escape` as well, so `\write18` runs nothing.
  - `TEXMFVAR`, `TEXMFCONFIG` and `TEXMFOUTPUT`, inside the directory.
- **A wall-clock deadline** (`ESIGN_DRAFTING_TIMEOUT_SECONDS`, 30 by default), after which the engine is killed (`timed_out`). This is what stops `\def\x{\x}\x`.
- **A file-size ceiling.** `prlimit --fsize` (`ESIGN_DRAFTING_MAX_FILE_BYTES`, 100 MiB) caps any file the engine writes. Without it, a loop writing pages could fill the disk before the deadline. If `ESIGN_DRAFTING_PRLIMIT` is empty, only the deadline bounds this, and the engines command says so.
- **Output checks.** The PDF is read only if it starts with `%PDF-` and is within `ESIGN_DRAFTING_MAX_OUTPUT_BYTES` (20 MiB); otherwise the result is `output_invalid`. It then goes through document intake and its preflight like any upload.
- **Errors without paths.** A failed render reports the engine's first errors (`draft.tex:3: Undefined control sequence.`), with the render directory's path removed.

What the sandbox does not do:

- It is not a container. The engine runs as the application's user, and can see what Landlock leaves readable: its own install and the system's shared libraries and data. Landlock does not confine reads of `/proc` entries the process already holds, or network sockets.
- It is not a network boundary. Neither engine fetches anything as configured (Pandoc's `--sandbox` forbids it), but a deployment that wants a hard guarantee runs the application without outbound network access or puts the engines in a container of their own.
- Memory is TeX's own fixed pools, and Pandoc's runtime. There is no separate cap.

`tests/Feature/Preparation/Drafting/DraftRenderingTest.php` runs the real engines against these properties and is skipped where they are not installed. CI runs it in a Debian 13 container with skips counted as failures (the `drafting-engines` job), so a change to the sandbox or the engines is tested against real pdfTeX and Pandoc. A deployment that switches drafting on can run it to see its own installation confine them. Each property was checked by switching it off and watching the test fail.

## Errors

`DraftRenderFailed::$reason` is one of:

| Reason | Meaning | `details` |
| --- | --- | --- |
| `variables_missing` | A placeholder has no value | `variables` |
| `variables_unknown` | A value has no placeholder | `variables` |
| `value_invalid` | A value is too long, not UTF-8, or holds a control character | `variable` |
| `placeholder_unsupported` | A placeholder is in YAML metadata, Markdown code or LaTeX verbatim | `variables`, `context` |
| `source_too_large` | The draft is over the limit, or would be once filled in | |
| `engine_unavailable` | Drafting is off, or the format's engine is not installed | `engine` |
| `render_failed` | The engine reported an error in the source | `errors` |
| `timed_out` | The engine ran past the deadline | |
| `output_invalid` | No PDF, not a PDF, or over the size limit | |
