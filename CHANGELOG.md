# Changelog

## 2.9.1

### Added
- **Every tool now declares MCP annotations** (`readOnlyHint`,
  `destructiveHint`, `idempotentHint`, `openWorldHint`) in `tools/list`.
  Clients use them to decide when to ask the user: Microsoft 365 Copilot asked
  for a confirmation on every call, reads included, because no tool said it
  was read-only. Nine tools are reads (`dolibarr_list`, `dolibarr_get`,
  `dolibarr_documents_list`, `dolibarr_documents_download`,
  `dolibarr_get_contacts`, `dolibarr_api_explorer`, `dolibarr_environment`,
  `dolibarr_sql_query`, `dolibarr_sql_schema`); the fifteen others are writes,
  and those that overwrite or remove existing data (`update`, `delete`,
  `action`, `link_contact`, `builddoc`, `upload`, extrafields, time spent
  update) are marked destructive. `openWorldHint` is false everywhere: only
  the user's own Dolibarr is reached.
  `dolibarr_documents_download` is a read on Dolibarr; its `save_to_path`
  writes a local file only on the stdio entry point (refused over HTTP since
  2.9.0).
- `ToolAnnotationsTest` fails when a tool has no annotations, or is not
  classified on purpose as a read or a write, both on the declared tools
  (gated ones included) and on a real `tools/list` answer.

## 2.9.0

### Security
- **`dolibarr_documents_download` no longer writes local files when the server
  is embedded in a web server.** `save_to_path` is refused unless the host
  turns local writes on; only the stdio entry point (`Bootstrap::run()`) does.
  `Bootstrap::createContainer()` gains a last parameter
  `bool $allowLocalWrites = false`.
- **The REST client only talks to the configured instance.** An endpoint must
  be a plain relative path (`thirdparties`, `invoices/12/lines`): absolute URLs,
  `..`, query strings, encoded or special characters are refused before any
  request. Redirects are followed only on the same host (Guzzle keeps custom
  headers such as `DOLAPIKEY` across redirects). Same redirect policy for the
  API explorer.
- **SQL tool:** the MySQL 8 `TABLE` and `VALUES` statements, `HANDLER` and
  `LATERAL` are refused (the parser does not model them, so the tables they
  read escaped the table and column policy). More denied tables (MCP and
  authentication logs, assistant conversations) and columns (`share`,
  `track_id`, `webservices_key`, names containing `pwd`, `mdp`, `hmac`,
  `accesskey`, `licensekey`).
- **Standalone HTTP entry point (`public/index.php`):** requires
  `MCP_HTTP_TOKEN` (Bearer); the Dolibarr URL is no longer taken from a request
  header; error details stay in the server log.
- A root `.htaccess` denies web access to the whole package (Apache).
- mcp/sdk 0.7.1 (CVE-2026-53965, client SSE transport, not used here).
- Test guarding against new local filesystem or network calls in `src/`.

## 2.8.2

- **`dolibarr_documents_builddoc` builds the PDF of an intervention.** The core
  API refuses (`ficheinter`: 403 "Generation not available for this
  modulepart"; `intervention`: crash page). When the free emapiext module is
  installed and its `documents/build` endpoint is exposed (checked once per
  request with `GET emapiext/status`), the tool calls
  `POST emapiext/documents/build`. Aliases: `intervention`, `interventions`,
  `fichinter`, `ficheinter`. Same route for the other types the core cannot
  build and emapiext can: `supplier_order`, `supplier_proposal`,
  `expensereport`, `project`, `ticket`. The object is found from the ref in
  `original_file` (exact match; refused when unknown or ambiguous) or from the
  new optional `id` parameter. Without emapiext the tool says how to get it,
  without calling the core route that crashes. Core types (invoice, order,
  proposal, contract, shipment) are unchanged.

## 2.8.1

- **`dolibarr_documents_upload` works for a thirdparty.** The tool listed
  `thirdparty` among its module names, but every call failed with
  "Modulepart thirdparty not implemented yet": the core upload endpoint has no
  thirdparty case when a ref is given (Dolibarr 18 to 22). The tool now sends
  the file to the thirdparty directory (`societe/<id>`, its "Attached files"
  tab) through the `subdir` form the core accepts. `ref` is the thirdparty id
  (preferred) or its exact name; an unknown or ambiguous name is refused with
  the ids to choose from, never guessed. Also for `societe` and `company`.
- **`dolibarr_action` validates interventions (and proposals, contracts)
  without data.** With no data the tool sent the JSON body `[]`; Restler binds
  it to the single optional parameter of `validate($id, $notrigger)` and
  refused the call with 400 "Invalid value specified for notrigger". The tool
  now sends no body when there is no data (`DolibarrClient::post()` accepts
  `null` for that). The "proposals require notrigger" pitfall is gone from the
  description.
- Descriptions: validating does not generate the PDF; `dolibarr_documents_builddoc`
  does not support interventions (the Dolibarr API refuses them).

## 2.8.0

- **Multicompany: the host can choose the Dolibarr entity of the REST calls.**
  `ConnectionConfig` gains an optional `entity` argument (`?int`, default
  `null`). When set, `DolibarrClient` and `ApiSchemaClient` send it as the
  native `DOLAPIENTITY` header, so every tool reads and writes in that entity
  with the user's rights there (a user shared between entities, Multicompany
  transverse mode, could only work in their main entity). `null` sends no
  header: strictly the behaviour of 2.7.0. Dolibarr does not check the user's
  access to that entity as such; it applies the user's rights there (none
  without a user group of the entity, transverse mode), so the host should
  check the access first to refuse clearly. First user: emMCP 1.11.0.
- `ApiSchemaClient` accepts an optional Guzzle handler, like `DolibarrClient`
  (tests).

## 2.7.0

- **`dolibarr_add_time_spent` no longer reports a success that did not
  happen.** The core endpoint `tasks/{id}/addtimespent` (checked on Dolibarr
  22.0.3) always stores the line with a start hour, reads the date as GMT and
  silently drops `product_id` and `progress`: a line meant for 00:00 showed at
  02:00 and its product stayed empty, while the tool said it had worked.
  - The date may now be `YYYY-MM-DD` (date-only line, as the Dolibarr timesheet
    stores it) or `YYYY-MM-DD HH:MM[:SS]`; a new `withHour` forces the mode.
  - When the host exposes a time spent endpoint (`EnvironmentInfo` new
    `endpoints` argument, key `timespent` — emMCP 1.8.0 does), the tool uses it
    and stores product, progress and date-only lines correctly.
  - Without it, the tool refuses a product, a progress or a date-only line with
    `UNSUPPORTED_BY_CORE_API` instead of dropping them.
- **New tool `dolibarr_update_time_spent`**: change the date (with or without
  hour), duration, note, product or user of an existing time spent line; only
  the fields passed change, and an invoiced line is refused. Partial updates
  need the host endpoint; with the core endpoint alone the full line is
  required (that endpoint replaces the note and always stores a start hour).
- `EnvironmentInfo` gains `endpoints` and `endpoint()`; `dolibarr_environment`
  lists them as `extra_endpoints`.
- **Extension point for tools of other modules.** A host can hand
  `Bootstrap::buildServer()` / `handleHttpRequest()` a list of
  `DolibarrMcp\Extension\ToolExtension`. Each provides plain objects whose
  public methods carry `#[McpTool]` / `#[Schema]`, exactly like the built-in tool
  classes; the input schema is generated the same way. Extension tools cannot
  use the `dolibarr_` prefix, so a built-in tool can never be shadowed; a tool
  with an invalid or duplicate name is skipped and logged, never fatal.

## 2.6.1

- **Creating a supplier or customer without a code now asks Dolibarr to number
  it.** The user interface pre-fills these codes with `-1`, which makes
  Dolibarr generate one from the configured numbering module; the REST API does
  not. An agent creating a supplier with just a name got a supplier with no code
  on Dolibarr 21, and an HTTP 500 on Dolibarr 23 where the numbering module
  requires one (momodemo333/emmcp#2). `dolibarr_create` on `thirdparties` now
  sends `-1` for `code_fournisseur` / `code_client` when the party is a
  supplier / customer and no code was given; a code given by the caller is kept.

## 2.6.0

- **`dolibarr_list` filters are applied instead of being silently dropped.** A
  customer searching for a third party by e-mail was answered with a different
  company, and the tool reported success. The `filters` argument was documented
  to the model as "filter by field values", but its decoded keys were merged
  straight into the HTTP query string — and Dolibarr's router binds only the
  parameters an endpoint declares in its `index()` signature, discarding every
  other query parameter without a word. `GET /thirdparties?email=…` therefore
  ran as a plain unfiltered list. None of the endpoints that matter accept the
  names a model naturally reaches for: `thirdparties` has no `email` or `name`,
  `contacts` has no `email`, `invoices` has no `socid` and its `status` wants
  `draft`/`unpaid`/`paid`/`cancelled` rather than a number. The failure was
  invisible: an unfiltered list is indistinguishable from a match, so the model
  presented the first unrelated record as the answer.

  A new `ListFilterTranslator` resolves every key to exactly one of four
  outcomes, and never to silence:

  - **native parameter** — the endpoint declares it (`mode`, `category`,
    `thirdparty_ids`, `status`, …), passed through untouched so the core's own
    semantics and permission handling keep applying;
  - **known alias** — `socid`/`fk_soc`/`thirdparty_id` become whatever the
    endpoint really expects (`thirdparty_ids`, or `socid` on tickets, which is
    the one endpoint that genuinely declares it), and `name` becomes `nom` on
    thirdparties, `label` on products, `title` on projects, `subject` on
    tickets;
  - **column filter** — anything else becomes a `sqlfilters` equality on
    `t.<key>`, the one mechanism every list endpoint supports; a column that
    does not exist makes the query fail loudly instead of returning everything;
  - **refusal before the request** — ambiguous keys (`name` on contacts, where
    it could mean `lastname` or `firstname`), unknown status words, reserved
    argument names, and values carrying a parenthesis, which Dolibarr's filter
    syntax cannot represent. Each refusal names the supported alternative.

  Values are not concatenated into SQL: they travel inside the universal filter
  syntax, which the core escapes with `$db->escape()`. Apostrophes survive
  (`O'Brien` reaches SQL correctly); parentheses cannot and are refused rather
  than mangled.

  The per-resource contract is transcribed from the `index()` signatures of the
  core API classes. Those filtering parameters are identical from Dolibarr 16
  through 24-beta — only output and pagination parameters were added over the
  years — so the same table is correct across the whole supported range.

- **Tool schema and `LLM.md` corrected.** The description promised field-value
  filtering the tool did not perform, and the examples taught the wrong names:
  `{"client": 1}` (the parameter is `mode`), `{"status": "1"}` on invoices, and
  `{"mode": 2}` labelled "suppliers" when 2 is prospects and 4 is suppliers.
  The documentation now states that `filters` is exact-match, that `sqlfilters`
  is what does partial matching, and that a filter which cannot be applied is
  reported as an error — so an empty result means "no match", not "filter
  ignored". It also warns that thirdparties and contacts are separate
  resources: not finding an address among companies does not mean the person is
  absent.

## 2.2.0

- **Two new read-only SQL tools** (`dolibarr_sql_query`, `dolibarr_sql_schema`) for reporting the REST API cannot express: revenue per thirdparty, invoiced amounts per month, top products, activity per salesperson. `SELECT`, `WITH`/CTE, `JOIN`, subqueries, aggregates and `UNION` are supported. One statement per call; writes, DDL, locking reads (`FOR UPDATE`, `FOR SHARE`, `LOCK IN SHARE MODE`), credential columns, system/auth tables, blocking functions and server/user variables are refused; `SELECT *` and `alias.*` are refused on every table (`COUNT(*)` excepted), so the agent names the columns it needs; queries are confined to the current database; a row limit is always applied by the server (200 by default, hard-capped at 5000).
- **Fail-closed SQL lexer** (`SqlLexer`) runs before any parsing. It answers one question — is this a single statement whose text cannot make the parser and the MySQL server disagree? — and refuses trailing statements after `;` (silently merged into the parse tree by the parser), executable comments (`/*! … */` and MariaDB's `/*M! … */`, dropped by the parser but run by the server), optimizer hints (`/*+ … */`, likewise ignored by the parser while the server honours them — `MAX_EXECUTION_TIME(0)` and `SET_VAR(...)` can otherwise switch off the host's statement timeout), unterminated strings/identifiers/comments, non-UTF-8 input and over-long queries. It also exposes `maskLiteralsAndComments()`, which blanks literals, quoted identifiers and comments so text-level checks cannot be fooled by a string such as `WHERE nom = 'FOR UPDATE'`.
- **AST-based read-only validator** (`SqlReadOnlyValidator`) built on `greenlion/php-sql-parser` (BSD-3-Clause, added as a dependency). Top-level clauses are whitelisted rather than write keywords denylisted (`OPTIONS` deliberately excluded: the parser files `LOCK IN SHARE MODE` there, while `DISTINCT` does not need it), the whole tree is walked once to collect tables, columns, functions, CTE names and variables, and a parse failure is a refusal — never an acceptance. Database-qualified names are refused outright (`SQL_QUALIFIED_TABLE`, `SQL_QUALIFIED_COLUMN`) rather than reduced to their terminal segment, which would let `other_db.llx_societe` read another Dolibarr sharing the server; alias-qualified columns are still matched on their terminal name, which is stricter than resolving the alias. The final `LIMIT` is rebuilt rather than appended — appending put it behind a trailing line comment, and the clamp did not recognise `LIMIT n OFFSET m` — and it is never raised, so `LIMIT 0` stays 0. CTE names may not start with the table prefix, otherwise a CTE borrowing a real table name launders a denied table through the CTE exemption.
- **Audit hooks in the capability contract**: `auditRefusal()` and `auditSchemaAccess()` let the host record attempts that never reach the database — a refused query does not call `runSelect()`, so without them the trail would only show what succeeded. A refusal is best-effort (a logging failure must not replace the reason the caller needs), but a *successful* schema read that could not be recorded is withheld and answered with `SQL_AUDIT_FAILED`, matching the rule already applied to successful queries.
- **Account privileges are verified, not assumed** (`GrantInspector`): a dedicated account is not necessarily a restricted one, so `SHOW GRANTS` output is parsed and only `USAGE ON *.*` plus `SELECT` on the current database is accepted. Global `SELECT`, another database, `GRANT OPTION`, roles, `PROXY`, routine grants and anything unparsable are refused. Grant lines carry the account's password hash, so no message or log line ever quotes one.
- **Policy object** (`SqlPolicy`) holds the denylisted tables, credential columns, blocked functions and the row/byte/timeout/length limits, prefix-aware so an install not using `llx_` keeps the same protections. Credential columns are matched both by exact name and by fragment once separators are collapsed, so `smtp_password`, `apikey`, `access_token` and `webhook_secret` are caught alongside `api_key`; this is deliberately over-inclusive, and the tests assert that innocent names such as `token_count` are refused too so the trade-off stays visible. Free of parsing logic, so the rules can be reviewed and displayed in an admin UI without reading the validator.
- **Conditional discovery through a host capability**: the tools live under `src/Tools/Gated/`, a directory the bootstrap excludes from attribute discovery when no `SqlCapabilityInterface` is injected. Without a host that has decided the caller is allowed, the tools do not appear in `tools/list` at all instead of existing and refusing every call — deny-by-default is structural, not a runtime check that could be forgotten. The stdio and standalone HTTP entry points inject nothing. Execution, read-only transaction, statement timeout, response cap and audit trail are the host's responsibility.
- **Server version aligned with the package**: `setServerInfo()` reported `2.0.0` while the changelog was on 2.x/2.1.0; it now reports `2.2.0`.
- **Orphan LLM.md section reattached**: the `Resource Names` section (canonical plural list, auto-correction behavior, what to do on "HTML page" errors) was referenced by no guide in `GuideResources::GUIDES`, so it was served to no MCP client since it was written. It is now part of the `essentials` guide.

## 2.1.0 (unreleased)

- **`fields` filter no longer hides mistakes silently**: when none of the requested field names exist on the returned data, the tool now returns `{"warning": "unknown_fields", "requested_fields": [...], "available_fields": [...]}` instead of an empty `[[]]`. This was misleading agents into thinking a working endpoint (e.g. `/tasks/{id}/timespent`, whose keys are prefixed `timespent_line_*`) was broken. Covered by regression tests in `tests/Tools/CrudToolsTest.php`.
- **Documented required fields and field names that agents kept guessing wrong**: `dolibarr_create` now states that tasks need `ref` + `fk_project` and proposals need `socid` + `date` (a dateless proposal fails with a misleading "Error creating order" 500); LLM.md documents the real `/tasks/{id}/timespent` field names and a compact `fields` recipe for project task listings.
- **Migrated from `php-mcp/server` to the official MCP PHP SDK (`mcp/sdk`)** — ReactPHP is gone entirely.
- The Streamable HTTP transport is now **per-request** (PSR-7, PHP-FPM/Apache friendly): no daemon, no event loop, no port to manage. `Bootstrap::handleHttpRequest()` handles one HTTP request and returns a PSR-7 response; `Bootstrap::emit()` sends it to the SAPI output.
- HTTP sessions are persisted on disk between requests (`FileSessionStore`), so the `Mcp-Session-Id` handshake works under PHP-FPM.
- Tool exceptions now surface their message to the LLM as `isError` tool results (`LlmFriendlyReferenceHandler`) instead of an opaque "Error while executing tool" JSON-RPC error.
- Tool attributes now come from `Mcp\Capability\Attribute` (`McpTool`, `Schema`); signatures are unchanged.
- stdio entry point (`bin/server.php`) unchanged for MCP clients.
- **Request-scoped connection config** (`ConnectionConfig`): callers pass the Dolibarr URL + API key explicitly instead of mutating process-global environment variables (unsafe under PHP-FPM worker reuse). Env vars remain a CLI/stdio fallback.
- **Usage knowledge served as MCP resources**: LLM.md is sliced at read time into five guides (`dolibarr://guide/essentials`, `tools`, `domains`, `workflows`, `fields-and-quirks`) so every MCP client gets the same guidance Dalfred injects in its system prompt. LLM.md stays the single source of truth.
- **HTTP integration test suite** (`tests/Integration/`): full JSON-RPC flows (initialize/session persistence/tools/resources/error surfacing) exercised in PHPUnit with in-memory PSR-7 requests — no web server needed.
- **`id`/`rowid` list filters are normalized to `t.rowid` sqlfilters** in `dolibarr_list`: many Dolibarr list endpoints silently ignore raw `id` query params, so `{"id": 123}` used to return the full unfiltered list. The conversion merges with any user-supplied `sqlfilters`, is documented for agents in LLM.md, and is covered by regression tests in `tests/Tools/CrudToolsTest.php`.
- **Resource names are canonicalized on every tool** (`FieldMapper::normalizeResource()`): models routinely infer singular (`project`), capitalized (`Invoices`), underscore (`supplier_invoices`) or French (`facture`, `devis`, `tiers`) resource names from natural language, which used to reach non-existent endpoints and surface confusing HTML/CSRF errors (reported by a customer on "create a project"). The first path segment is now lowercased and, when the rewrite lands on a known core endpoint (Dolibarr 16-21 API modules list), pluralized/aliased; unknown names (custom-module endpoints) pass through untouched apart from lowercasing, so legitimately singular custom routes keep working. Applied uniformly in CrudTools (including `subresource`), LineTools, ActionTools and ContactTools — this also fixes `dolibarr_add_line` with a singular resource, which previously built a wrong `/line` endpoint AND silently skipped the supplier field remapping (`subprice` → `pu_ht`).
- **Endpoints can no longer escape `/api/index.php/`**: `DolibarrClient::request()` strips leading slashes before resolution. Per RFC 3986, a leading-slash relative URL replaces the whole base path, which sent the request to the Dolibarr web front controller and produced the HTML/CSRF page instead of a REST response — the root mechanism of the customer-reported error, now closed for every tool.
- **API errors are short and actionable**: non-JSON error bodies (HTML login/CSRF pages, including those served with HTTP 200) are detected and replaced by a message telling the model the endpoint probably does not exist and pointing to `dolibarr_api_explorer`; JSON errors are extracted properly (no more PHP `Array` interpolation) and every raw body is truncated instead of flooding the tool result with kilobytes of markup.
- **`ConnectionConfig` fails fast on empty URL or API key** instead of letting a blank `DOLAPIKEY` header produce opaque 401s downstream.
- LLM.md gained a "Resource Names" section (canonical plural list, auto-correction behavior, what to do on "HTML page" errors).

This public repository starts from the Dolibarr MCP Server 2.x codebase.

Earlier private development history is intentionally not imported because it contained internal development notes and environment-specific information that are not suitable for a public repository.

## 2.x

- Generic CRUD tools for Dolibarr REST resources.
- Dynamic API exploration from Dolibarr Swagger/OpenAPI metadata.
- Commercial workflow actions: validate, close, reopen, create from source documents.
- Document tools: list, upload, download, build PDF, delete.
- Contacts, extrafields, projects, and time-spent helpers.
- Stdio and HTTP entry points for MCP clients.
- Field-name guidance and structured error responses for LLM/tool usage.

Future public releases will use this changelog normally.
