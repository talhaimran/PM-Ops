# Step 4: Search and filters. Implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. One pull request per task; each is merged before the next starts. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One filter model drives the filter bar (board, project list, search), full-text search, saved filters, bulk edit, CSV export, plain-English search and the REST/MCP `search_issues`.

**Architecture:** `FilterService` owns the filter model: `normalize()` turns any input (URL query, REST query, MCP `filter` object, saved filter JSON, AI reply) into one canonical array, and `apply()` turns that array into a query scoped by the viewer's visibility. `IssueService::filter()` delegates to it, so the board, backlog, list, search, REST and MCP all get the same fields. Saved filters store the canonical array. Bulk edit resolves a filter or a selection into keys plus versions (preview), then `BulkEditService` applies each issue in its own transaction through `IssueService`, collecting skips with reasons. Plain-English search sends only the text and field options through `AiClient` and runs the reply through `normalize()`.

**Tech Stack:** Laravel 13, PHP 8.3+, MySQL 8 (InnoDB FULLTEXT), Pest, Inertia + React 18 + TS, Headless UI. New dependency: none.

**Spec:** `docs/specs/pmops-spec.md` 7.12 (all of it), section 4 (`saved_filters_per_user`), 5 (conventions: `confirm`, warnings, soft delete, readable input), 5.1 (filter bar chips, bulk preview and batch Undo, empty states), A5 (AI provider, monthly cap). Design system: `docs/design-system/components/FilterBar/README.md`.

## Global Constraints

- CLAUDE.md is in force on every line: logic in `app/Services`, thin web/REST/MCP, Form Requests (MCP reuses their `rules()`), Policies, Resources, Pest on MySQL, the per-PR checklist, a `WorkspaceIsolationTest` case for every new route, endpoint and MCP tool, `AGENTS.md` tool table updated when tools change.
- Ponytail (full): smallest complete change, reuse services and components, `shortcut: <limit>, <when to upgrade>` for known limits. Never cut validation, security, data-loss handling or anything in the spec.
- Nobody edits the spec. Internal identifiers keep their names.
- Every query goes through `$user->accessibleProjects()` / `Issue::visibleTo`; deleted issues never appear; hidden issues are never counted, listed or hinted (in results, counts, previews, skips, CSV or AI options).
- Saved filters: private by default or shared with one project; Cloud Free **2 saved filters per user** via `Entitlements::ensure`.
- CSV export: current results and visible columns, permission-checked, **capped at 10,000 rows**, every plan.
- Plain-English search: web UI only, hidden without an AI provider, sends **only the text plus field names and options, never issue content**, always through `AiClient` → `AiRequestGuard`; the key only through `AiSettingsService::key()`.
- Bulk edit (web): preview first ("Change priority on 34 issues"), one Undo for the batch, rules and conflicts per issue, skipped issues listed with reasons, one batched notification per issue.
- Big actions in REST/MCP need `confirm: true` (none are added in this step; bulk edit stays web-only, the existing REST/MCP bulk update is unchanged).
- UI: design system tokens only, `motion.ts` timings, `lucide-react`, `Modal`/`WarningConfirm`, `EmptyState` ("No issues match these filters." with "Clear filters"), light, dark and 375px.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`; PR bodies end with `🤖 Generated with [Claude Code](https://claude.com/claude-code)`.

## Decisions for the owner

| # | Topic | Recommendation |
|---|---|---|
| 4-D1 | What counts toward Cloud Free's 2 saved filters. Section 4 says "2 saved filters per user"; the `Entitlement` description written in step 0 says "Private saved filters per person". | **Approved 2026-11-29.** **Count every filter a person owns, private and shared.** Otherwise a Free user makes unlimited filters by sharing them. Fix the description string to "Saved filters per person". |
| 4-D2 | Most issues in one bulk edit ("select all N matching") | **Approved 2026-11-29.** **500.** Each issue is its own transaction, so it's about request time and the Undo payload, not locks. Over 500 the bar says "Bulk edit works on up to 500 issues. Narrow the filters." |
| 4-D3 | Counting plain-English search tokens toward the monthly cap (A5, and B-R9's shortcut said "add search in step 4") | **Approved 2026-11-29.** **New table `ai_requests`** (`workspace_id`, `user_id` nullOnDelete, `kind` `search`, `tokens_in`, `tokens_out`, `created_at`, index `(workspace_id, created_at)`); `usage()` sums runs + this. A search is refused when the cap is reached. Alternative: don't count search (cheaper, but the cap leaks). |
| 4-D4 | Which people options reach the AI provider ("field names and options") | **Approved 2026-11-29.** **Display names only, never emails**, of people in the viewer's accessible projects (at most 200), plus `me` and `unassigned`. The server maps names back to emails; an unknown or ambiguous name is dropped and listed. |

## Rulings (manager, within the spec; change any you disagree with)

| # | Ruling |
|---|---|
| 4-R1 | **Filter shape** — a flat object, one key per field; several values in a key are OR, separate keys are AND (design system FilterBar). List fields take a string or a list of ≤ 20 strings; date fields take `{from?, to?}` with `YYYY-MM-DD` or a relative token (`today`, `-7d`, `+3d`, `-2w`); `estimate` takes `{min?, max?}`; booleans take true/false/1/0. No nesting, no OR across fields — the query language is later (spec 10) — cost if wrong: the model grows a `groups` key later, stored filters stay valid. |
| 4-R2 | **Fields built now** (the ones whose data exists): `project`, `type`, `status` (library name), `category`, `resolution`, `priority`, `label`, `assignee` / `reporter` / `watcher` / `mentioned` (email, `me`; assignee also `unassigned`), `created`, `updated`, `resolved`, `due`, `start`, `overdue`, `sprint` (`current` = `active`, `open`, `backlog`, or a name), `parent`, `epic` (keys), `estimate`, `blocked`, `blocked_by`, `predecessors_open`, `linked_to`, `q` (text), `changed_by_agent`, `via`, `by_agent`. `group` (step 5), versions (8), PR/branch (7), attachments (6), custom fields (11) join in their steps — spec: "Fields from later steps join as they're built" — cost if wrong: none. |
| 4-R3 | **Backwards compatible** — today's params keep working: `q`, single-string `assignee`/`label`/etc., `watching=true` (= `watcher: [me]`), `sprint=active`. Agents and saved URLs don't break — cost if wrong: none. |
| 4-R4 | **Unknown names** (a label, status, sprint or email that doesn't exist) match nothing, as today; enum values still 422 listing valid options. A saved filter whose label was renamed shows that chip marked "Not found" — cost if wrong: an error instead of an empty result. |
| 4-R5 | **"today" is UTC** (as `DashboardService`'s overdue rule). `overdue` = open and `due_date < today`. `shortcut: UTC days, switch to the viewer's timezone when users get one` — cost if wrong: off by a day near midnight. |
| 4-R6 | **Full-text** — FULLTEXT indexes on `issues(title, description)` and `comments(body)`. `q` matches: the issue key (as today), OR `title LIKE %q%` (as today), OR `MATCH(title, description)`, OR a non-deleted comment `MATCH(body)`, in BOOLEAN MODE with each word of 3+ chars as `+word*` and every boolean operator character (`+-<>()~*"@`) stripped first. With `q` and no explicit sort, results order by relevance (issue score + best comment score), then `-key`. Keeping the LIKE means short words and stopwords still match titles and existing tests stay valid — cost if wrong: one OR clause. |
| 4-R7 | **Full-text tests** go in `tests/Integration` (DatabaseTruncation): InnoDB doesn't index rows until commit, so `MATCH` can't see rows inside RefreshDatabase's transaction — cost if wrong: tests that pass without testing anything. |
| 4-R8 | **Indexes** — `activities (via, issue_id)` and `activities (agent_id, issue_id)` for the agent/via filters; `issues.resolved_at`, `issues.due_date`, `issues.updated_at` indexed if not already. |
| 4-R9 | **MCP `search_issues`** gains a `filter` object (the model, described in the schema); the flat params stay (4-R3) and `filter` wins on a clash. The response adds `filter`: the normalized filter used. REST `GET /issues` and `GET /projects/{key}/issues` take the same keys as query params and return `meta.filter`. |
| 4-R10 | **One filter bar everywhere** — a new `FilterBar` (design system chips, Headless UI multi-select Listbox, date range popover) replaces `IssueFilters` on the board, the project list and Search. Filters live in the URL as nested query params (`?assignee[]=me&created[from]=-7d`). The results count is announced politely. |
| 4-R11 | **Saved filter sharing** — sharing picks one project; a shared filter always runs with `project: [that key]` added. Members and Admins of that project can share; everyone who has the project in `accessibleProjects()` sees it; the owner and that project's Admins edit or delete it. A filter always runs under the runner's own visibility. If the owner leaves the project the shared filter stays; its Admins manage it. |
| 4-R12 | **Stars** — `saved_filter_stars (user_id, saved_filter_id)` unique; starred filters (≤ 20) are a shared Inertia prop and appear in the sidebar. Losing sight of a shared filter hides its star. |
| 4-R13 | **Board quick filters** = the FilterBar's "Saved filters" menu on the board (own private + this project's shared). Regression suites, dashboard widgets and webhook filters reuse saved filters in steps 13, 10 and 7. |
| 4-R14 | **Agents and saved filters** — read-only: `list_saved_filters` / `run_saved_filter` (MCP) and `GET /saved-filters`, `GET /saved-filters/{id}/issues` (REST) show the owner's private filters plus shared ones in the agent's projects. Creating and editing is web-only (people). |
| 4-R15 | **Bulk edit fields** — assignee, status, priority, labels (add and/or remove, never replace), sprint, estimate, delete. Versions and custom fields join in steps 8 and 11. Entry points: Search and the project list (the step B row selection, now without the "provider + Mode C" condition, which stays for "Ask agent" only). |
| 4-R16 | **Bulk flow** — `preview` resolves the selection or "all N matching" (current filter) into visible keys + versions, refuses over 4-D2's cap, and lists up front what will be skipped (can't edit, status or sprint not in that issue's project) and what warns (2-D4 blocked / predecessor). `apply` sends those keys and versions back (it never re-runs the filter, so new matches aren't touched); warned items need the `WarningConfirm`. Each issue is updated in its own transaction through `IssueService::update` with its version: stale → skipped "WEB-3 changed since you selected it". Result: applied count, skipped list with reasons. |
| 4-R17 | **Batch Undo** — the result flashes one `undo` holding each applied issue's `UndoService::forUpdate` data and version token (deletes: the keys to restore). Undo runs the same `BulkEditService` in reverse; an issue changed since is skipped and the toast names it. |
| 4-R18 | **Notifications and broadcasts** — each issue gets one `IssueService::update` call (all fields at once), so one activity row and one batched notification per recipient per issue (existing batching). Broadcasts are deduplicated per project for the request. |
| 4-R19 | **CSV** — `GET /{workspace}/issues/export.csv` with the current filter and sort (Search or the project list), columns = the list's columns (key, title, type, status, priority, assignee, points, due, created, updated), streamed in chunks, first 10,000 rows; the response header `X-Truncated` and the page note "Exported the first 10,000 of N. Narrow the filters to export the rest." Cells starting with `= + - @` (or tab/CR) get a leading `'`. Web only; no audit row (spec lists none). |
| 4-R20 | **Plain-English endpoint** — `POST /{workspace}/search/ai` `{text}` (≤ 300 chars), `throttle:10,1` per user, people only, needs a provider (Mode C doesn't apply: it governs runs). One `AiClient::chat` call, 20 s timeout, with one tool `set_filter` whose schema is the filter model; a JSON text reply is accepted too. The reply goes through `FilterService::normalize`; whatever fails is dropped and returned as `dropped: [{field, value, reason}]`. The chips appear as a proposal ("Built from your words. Check the filters, then apply."); results change only on "Apply". Tokens go in `ai_requests` (4-D3); refused at the cap with the B-D10 text. |
| 4-R21 | **Options sent to the provider** — types, priorities, categories, resolutions, workspace status names, label names and open sprint names and project keys from the viewer's accessible projects (each list ≤ 200), people per 4-D4, relative date tokens and today's date. Nothing from issues, comments or descriptions. |

## Review Focus

1. **Bulk edit across mixed issues**: of 6 selected, one was edited after the preview, one is in a project without the target status, one the person can only view, one is blocked (warned) → the confirm names the warned one, 3 apply, 3 are listed with reasons; Undo then skips one edited meanwhile and names it. Test in Task 4.
2. **Search text full of operators or stopwords** (`"+-login* (crash)"`, `@~<>`, `to do`, `a`) → no SQL error; matches titles by LIKE. Test in Task 1.
3. **Bad URL filters** (`?created[from]=banana`, `?assignee[]=` × 50, `?estimate[min]=x`) → 422 with a message naming the field and the accepted forms; the page shows the error, never a 500. Test in Task 1.
4. **CSV formula injection**: a title `=HYPERLINK("http://x","y")` or `@SUM(1)` exports as `'=HYPERLINK…`. Test in Task 2.
5. **AI reply that doesn't fit**: unknown field, a status that doesn't exist, a 1 MB reply, not JSON, a provider 500 → dropped items listed or "Couldn't build a filter from that. Try different words.", never a 500; the request body holds no issue title, description or comment. Test in Task 5.

---

### Task 1 (PR 1, `step-4/1-filter-model`, Opus/high + reviewer): filter model, full-text, `search_issues`

**Files:**
- Create: `app/Services/FilterService.php`, migration `add_search_indexes` (FULLTEXT `issues(title, description)`, `comments(body)`, 4-R8 indexes), `tests/Feature/Search/FilterModelTest.php`, `tests/Integration/FullTextSearchTest.php`
- Modify: `app/Services/IssueService.php::filter` (delegates; `list()` orders by relevance per 4-R6), `app/Http/Requests/Board/BoardFilterRequest.php` + `Lists/IssueListRequest.php` (rules for the model, messages naming accepted forms), `app/Mcp/Tools/SearchIssues.php` (`filter` param, `filter` in output), `app/Http/Controllers/Api/V1/IssueListController.php` (`meta.filter`), `AGENTS.md` (search_issues row and filter section)

**Interfaces:**
- Produces: `FilterService::normalize(array $input, User $viewer): array` (canonical shape; throws `ValidationException` for enum/format errors; unknown names kept, 4-R4); `FilterService::apply(Builder $query, array $filter, User $viewer): Builder`; `FilterService::FIELDS` (list of field names, used by the UI options and the AI tool schema); `FilterService::schema(): array` (JSON Schema of the model, used by MCP and Task 5).

- [ ] **Step 1: Failing tests** (`FilterModelTest`): one case per field in 4-R2 on a small fixture (e.g. `assignee: ['me', 'unassigned']` returns both groups; `created: {from: '-7d'}`; `overdue: true` excludes done and undated; `sprint: 'open'`; `predecessors_open`; `linked_to: 'WEB-4'` either direction; `changed_by_agent`, `via: ['mcp']`, `by_agent`); AND across chips and OR within; 4-R3 legacy params give the same results as their new form; hidden issues never match through `blocked_by`/`linked_to`/`parent`; deleted issues never appear; Review Focus 3 messages; MCP `search_issues` with `filter` returns `filter` normalized and the flat params still work; REST `meta.filter`.
- [ ] **Step 2:** `FullTextSearchTest` (Integration): a word only in the description, only in a comment (and not in a deleted comment), a prefix (`logi` → login), relevance order (title+comment hit before description-only), Review Focus 2.
- [ ] **Step 3: Run** both → FAIL. **Step 4: Implement.** Back up the dev DB (`mysqldump`) before migrating it.
- [ ] **Step 5: Run** the files, then the full suite → PASS. ponytail-review; ask the owner for the security scan; commit, PR.

### Task 2 (PR 2, `step-4/2-filter-bar`, Sonnet): filter bar and CSV export

**Files:**
- Create: `resources/js/Components/FilterBar.tsx`, `app/Http/Controllers/Web/IssueExportController.php`, `tests/Feature/Search/ExportTest.php`, `tests/Feature/Search/FilterBarPropsTest.php`
- Modify: board, project list and Search pages and their controllers (props: `filter` normalized, `options` with every chip's values from `FilterService::FIELDS`); delete `resources/js/Components/IssueFilters.tsx` once unused (owner OK needed — ask before deleting); `routes/web.php`; `WorkspaceIsolationTest.php`

**Interfaces:**
- Consumes: Task 1 `normalize`, `FIELDS`, the list rules.
- Produces: `<FilterBar filter options onChange onClear savedFilters? onSave? />` (Task 3 fills the saved-filter parts; Task 5 adds the AI box).

- [ ] **Step 1: Failing tests:** pages receive `filter` normalized and options limited to visible projects; export returns the visible columns for the current filter and sort, never hidden or deleted issues, cuts at 10,000 with `X-Truncated` (use a lowered config cap in the test), Review Focus 4; isolation: export from another workspace → 404.
- [ ] **Step 2–4:** FAIL → build FilterBar per the design system page (chips, "3 assignees", labelled remove buttons, Add filter, Clear, URL state, polite count) and the export → PASS.
- [ ] **Step 5:** Browser check on board, project list and Search (light, dark, 375px). Commit, PR.

### Task 3 (PR 3, `step-4/3-saved-filters`, Sonnet): saved filters, stars, agents' read tools

**Files:**
- Create: migration `create_saved_filters` (`saved_filters`: `workspace_id`, `user_id`, `project_id` nullable, `name` ≤ 60, `filter` JSON, `visibility` private|project, timestamps, indexes `(workspace_id, user_id)`, `(project_id)`; `saved_filter_stars`), `app/Models/SavedFilter.php`, `app/Services/SavedFilterService.php`, `app/Policies/SavedFilterPolicy.php`, `app/Http/Requests/SavedFilters/SaveFilterRequest.php`, `app/Http/Resources/SavedFilterResource.php`, web controller, `app/Http/Controllers/Api/V1/SavedFilterController.php`, `app/Mcp/Tools/ListSavedFilters.php`, `app/Mcp/Tools/RunSavedFilter.php`, `tests/Feature/Search/SavedFiltersTest.php`
- Modify: `App\Enums\Entitlement` description (4-D1), `PmServer::$tools`, `routes/web.php`, `routes/api.php`, sidebar layout + `HandleInertiaRequests` (starred), FilterBar (Save view, Saved filters menu), `AGENTS.md`, `WorkspaceIsolationTest.php`

**Interfaces:**
- Produces: `SavedFilterService::create(User, array): SavedFilter`, `update(SavedFilter, User, array)`, `delete(SavedFilter, User)`, `star|unstar(SavedFilter, User)`, `visibleTo(User)` scope, `run(SavedFilter, User, array $params): LengthAwarePaginator` (adds the shared project, 4-R11, then `IssueService::list`).

- [ ] **Step 1: Failing tests:** private filters only for their owner; sharing needs Member/Admin of that project (Viewer 403); visibility and edit rights per 4-R11; the third filter on a Free workspace → `plan_limit` (4-D1 counts shared too); run applies the shared project and the runner's visibility; stars hide when the filter becomes invisible; agents list/run only what 4-R14 allows and can't create; read-only token can list and run; isolation for every new route and both tools.
- [ ] **Step 2–4:** FAIL → implement → PASS. Browser check (save, share, star, sidebar, board quick filter). Commit, PR.

### Task 4 (PR 4, `step-4/4-bulk-edit`, Opus/high + Opus reviewer): bulk edit with batch Undo

**Files:**
- Create: `app/Services/BulkEditService.php`, `app/Http/Controllers/Web/BulkEditController.php` (`preview`, `apply`, `undo`), `app/Http/Requests/Bulk/BulkEditRequest.php`, `resources/js/Components/BulkEditBar.tsx`, `tests/Feature/Search/BulkEditTest.php`
- Modify: `IssueTable` selection (select all on page, "Select all N matching"), Search and project list pages, `Toaster` (batch undo), `routes/web.php`, `WorkspaceIsolationTest.php`

**Interfaces:**
- Consumes: `FilterService`, `IssueService::update|delete|restore`, `UndoService::forUpdate|token`.
- Produces: `BulkEditService::preview(User, array $keysOrFilter, array $changes): array{items: list<array{key:string, version:int}>, skipped: list<array{key:string, reason:string}>, warned: list<array{key:string, message:string}>}`; `apply(User, list<array{key, version}>, array $changes, bool $confirm): array{applied: list<string>, skipped: list<array{key, reason}>, undo: array}`; `undo(User, array $undo): array{applied, skipped}`.

- [ ] **Step 1: Failing tests:** Review Focus 1 in full; preview over 500 refused with the 4-D2 text; "all N matching" never includes hidden or deleted issues and the count matches; labels add/remove keep other labels; delete is soft, Undo restores; one activity row and one inbox row per recipient per issue for a multi-field change; broadcasts once per project; a Viewer-only selection previews as all skipped and applies nothing; isolation for the three routes.
- [ ] **Step 2–4:** FAIL → implement (4-R15 to 4-R18) → PASS. Browser check (preview, warned confirm, skipped list, Undo toast). ponytail-review; ask the owner for the security scan; commit, PR.

### Task 5 (PR 5, `step-4/5-plain-english`, Opus/high + reviewer): plain-English search

**Files:**
- Create: migration `create_ai_requests` (4-D3), `app/Models/AiRequest.php`, `app/Services/Ai/FilterPrompt.php`, `app/Services/PlainSearchService.php`, `app/Http/Controllers/Web/PlainSearchController.php`, `app/Http/Requests/Search/PlainSearchRequest.php`, `tests/Feature/Search/PlainSearchTest.php`
- Modify: `AiSettingsService::usage|usageDetail` (sum runs + `ai_requests`; remove the B-R9 shortcut comment), FilterBar (AI box, proposal chips, Apply), Search props (`ai: bool`), `routes/web.php`, `WorkspaceIsolationTest.php`

**Interfaces:**
- Consumes: `AiClient::chat`, `FilterService::normalize|schema|FIELDS`.
- Produces: `PlainSearchService::build(User, Workspace, string $text): array{filter: array, dropped: list<array{field, value, reason}>}`.

- [ ] **Step 1: Failing tests** (fake `AiClient`, `Http::fake` for the payload check): a `set_filter` reply becomes a normalized filter; Review Focus 5; payload holds the text and options only (assert no seeded issue title/description/comment and no email appears); people options are names (4-D4) mapped back; at the cap → refused, nothing sent; tokens recorded and counted in `usage()`; 11th call in a minute → 429; no provider → 404 and `ai: false`; agent tokens can't reach the route; isolation.
- [ ] **Step 2–4:** FAIL → implement (4-R20, 4-R21) → PASS. Browser check with the throwaway fake provider on `http://localhost:8765` (scratchpad `php -S`, set through tinker on the test DB, removed after). ponytail-review; ask the owner for the security scan; commit, PR.

### Task 6 (PR 6, `step-4/6-docs-and-review`): docs, seed, final review

**Files:** `README.md` (search, saved filters, export, plain-English and what it sends), `CLAUDE.md` "Search and filters (step 4)" section (`FilterService` is the only filter; `BulkEditService` the only bulk path; full-text tests in Integration), `AGENTS.md` (filter model, three tools), `PROGRESS.md`, `DemoSeeder` (one private and one shared saved filter, starred, through the service).

- [ ] **Step 1:** docs and seed; `DB_DATABASE=pm_monkey_test php artisan migrate:fresh --seed` succeeds, then `migrate:fresh` on the test DB.
- [ ] **Step 2:** Final review workflow (owner's opt-in; show agent count and token estimate first): 3 parallel reviewers over the whole step diff (correctness + concurrency, tests, UI + docs), then one adversarial checker per Important/Critical finding. Then one Sonnet fix wave and one Sonnet scoped re-review; check each fix for what it narrows or widens.
- [ ] **Step 3:** Full checklist, commit, PR.
