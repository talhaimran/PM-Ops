# Step 11 Cleanup Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix every step 11 final-review and deferred item, the older open items and two step 10 items, before step 12.

**Architecture:** No new tables, columns, dependencies or spec edits. Every fix lands in the service that already owns the behaviour (CLAUDE.md writers). Three PRs: A (field fixes), B (speed and UI tidies), C (locks and older items).

**Tech Stack:** Laravel 12, Pest (MySQL `pm_monkey_test`), React/TS, `npm test`.

**Spec:** `docs/specs/pmops-spec.md` 7.6 (custom fields), 7.14 (webhooks), 10 rulings in `docs/superpowers/plans/2026-12-14-step-10-planning-reporting.md`, 11 rulings in `docs/superpowers/plans/2026-12-18-step-11-custom-fields.md`.

## Global Constraints

- Never commit to main. Branches `step-11-cleanup/{a-field-fixes,b-speed-ui,c-locks-older}`; stop at each PR until the owner says "merged".
- No migrations in this plan, so no dev DB backup needed. If one turns out to be needed: stop and ask.
- Every speed fix has a test that fails before it (query count or hydrated-row count, as `FieldValueQueryCountTest`).
- Every race fix has a two-process test in `tests/Integration` (copy `valueProcess` from `FieldValueConcurrencyTest`).
- Lock order stays: approval request, project rows (id order), workspace row, issue.
- Every reviewer writes attack tests; ponytail review per PR; per-slice checklist (suite, `npm test`, build, pint, security review, PROGRESS.md).
- `app-test` launch entry needs the owner's OK in PRs B and A (browser checks).

## Owner rulings already made (2026-12-21)

- Dashboard breakdown by field: single-select only (11-R15). Others refused with the valid fields listed.
- CLAUDE.md step 11 line: deleting an account removes that person's user-field values.
- Keep `CLAUDE-SECURITY-20261221-093925/`.

## Rulings this plan makes (say no to any)

- **CR1** Checkbox `false` follows the same rule as `none`: only issues whose type has the field (today both also count issues whose type can't have it).
- **CR2** Archived own fields: create refuses when own fields **including archived** reach `pm.custom_fields_total_cap` (new config key, default 100); the message names the archived fields to delete. Live cap (25) unchanged.
- **CR3** Export of people who left: matches assignees, which print `{name, email}` for anyone. No change; a test pins it and README says it.
- **CR4** Sprint when sprints are off: refused on **every** channel (the web only hides the field today, it doesn't refuse). Setting `sprint: null` and re-sending the current sprint unchanged are allowed. Message: "WEB has sprints turned off. Turn them on in project settings, or leave sprint out."
- **CR5** Re-categorising a status doesn't exist (merge requires the same category), so the step 10 report test covers merged and deleted statuses only.
- **CR6** Found already fixed, no work: rename runs the near-duplicate warning; the "Add a field" picker is grouped (only its group order is fixed, B6); no later migration repeats the per-workspace insert loop, so the run migration stays as is; the IDN polyfill (`symfony/polyfill-intl-idn`) is already installed.
- **CR7** MCP: `describe_issue_type` already refuses extra keys (`additionalProperties: false`); the 15-digit rule moves from `$comment` into `description`. The tool input `custom_fields` stays an open object (keys vary by type; documented in AGENTS.md).

## Questions for the owner

1. **Comment-edited webhook old text.** Step 7 ruling 7-R4 left it out on purpose: text an edit removed (a pasted secret) shouldn't be sent on. Spec 7.14 says "changes (old → new)". (a) add `changes.body {from, to}` per the spec (recommended: the spec wins); (b) keep 7-R4 and note it in PROGRESS.md.
2. **Linux large-photo test.** Docker is installed but its daemon isn't running. (a) you start Docker Desktop and I run it once in `php:8.3-cli` with the default 128M limit (recommended); (b) skip it and leave it open.

## Review Focus

1. A filter `{severity: ["none"]}` on a project with Bugs (have Severity) and Tasks (don't): only empty Bugs match, same count as the breakdown's None.
2. A dashboard saved earlier with a multi-select/user/checkbox breakdown: the widget shows the refusal message, the dashboard still loads.
3. A workspace suspended while a comment, link, reorder or delete is in flight: written before the suspension commits or refused after, never written after.
4. Cloning an issue whose required user field names someone who left: the message names the person, says they left, and says what to change.
5. `columns=a,a,a,...` (9 copies of one key) on a list: accepted as one column, not "more than 8".

---

### Task A (PR A, `step-11-cleanup/a-field-fixes`, Sonnet; Opus implements A1; Opus reviewer)

**Files:** `IssueTypeService::addPreset`, `FilterService::applyFields`, `DashboardService::{breakdownField,fieldBreakdown}` + `Components/Dashboard/Breakdown.tsx`, `FieldValueService::{userId,resolve,url,schema}`, `CustomFieldService::{resolveMany,limits,ensureRoomForOwn,defaultValue}`, `FilterService::customFields`, `CsvImportService::{mappedFields, mapping check}`, `Requests/Fields/{PresetRequest,SaveFieldRequest,TypeFieldsRequest}`, `RunTools::{proposeChildIssue,proposeFields}`, `config/pm.php`, CLAUDE.md, AGENTS.md, README, PROGRESS.md.
Tests: `tests/Integration/PresetConcurrencyTest.php` (new), `tests/Feature/Fields/{FieldFilterTest,FieldLibraryTest,FieldImportTest,FieldRunToolsTest,FieldValuesTest,FieldExportTest,FieldPagesTest}.php`, `tests/Feature/Dashboards/*Breakdown*`, `tests/Feature/Security/FieldCleanupAttackTest.php`.

- [ ] **A1 (M1) preset deadlock.** Two-process test: two `addPreset(incident)` (different names via a renamed existing Incident) at once both finish or one gets the name error, no deadlock (fails today). Fix: run all of `addPreset` (counts, `create`, `setFields`) inside `$this->entitlements->locked($workspace, …)` so the workspace row is taken before the type insert; the left-off counts then read under the lock too.
- [ ] **A2 (M2 + CR1)** Tests: `none` and checkbox `false` match only issues whose type has the field; breakdown None = filter `none` count. Fix: `$empty = fn ($w) => $w->whereIn('issues.issue_type_id', $onType)->whereNotIn('issues.id', $rows())`; breakdown `$none` counts `whereIn('issues.issue_type_id', $onType)` minus `$with`.
- [ ] **A3 breakdown single-select + label.** Tests: saving `by: field:<multi>` is refused with "Breakdowns take single-select fields: Severity, Customer tier." (live single-selects listed, "none yet" when empty); an existing widget with such a field renders that message; the response carries `label` (field name) and the summary reads "Issues by Severity". Fix: `breakdownField` allows `FieldType::Select` only; `fieldBreakdown` calls the same check and drops its user/checkbox branches; `Breakdown.tsx` uses `label`.
- [ ] **A4 (M5) clone message.** Test: clone WEB-12 whose required Reviewer is `ann@…` who left → `custom_fields.reviewer`: "Ann (ann@…) on WEB-12 is no longer a member of WEB, so Reviewer can't be copied. Change Reviewer on WEB-12 to a current member, then clone it." Fix: `userId` records the skipped person when restoring for a clone; the required check uses it.
- [ ] **A5 small field fixes, one test each:**
  - CSV import: two mapping entries resolving to one field, or one CSV column mapped to two targets, refused under `mapping.{entry}` ("Severity is mapped twice"). (`mappedFields` with `$seen`, and duplicate values in the mapping.)
  - 403 before 422: Viewer posting an invalid body to preset, field save, type fields gets 403. (`authorize()` as `GroupRequest` does.)
  - Number default `123456789012345` stored as the exact string, read back the same (`defaultValue` keeps `$s`).
  - CR2 total cap: 100 own fields incl. archived refuses create, message lists archived ones (shortcut: lists at most 10).
  - `resolveMany` with 51 refs refused: "At most 50 fields per request."
  - Filter on a removed field with an empty value (`[""]`, `{min: ""}`) is dropped, no chip.
  - URL `https://bücher.example/x` accepted and stored as typed (host checked through `idn_to_ascii`).
  - Runs: `propose_child_issue` with a field not on the child's type, and `propose_fields` with `type` + a field of the new type, are checked at proposal time (`fieldValues->resolve` against the resolved type, no write).
  - CR3: export test pins `{name, email}` for a user-field value and assignee who left.
  - CR7: `schema()` puts the number rule in `description`.
- [ ] **A6 docs:** CLAUDE.md step 11 line (account delete removes user-field values; preset runs under `Entitlements::locked`), AGENTS.md (breakdown kinds, 50-field cap, open `custom_fields` input), README (CR2, CR3), PROGRESS.md. Browser check: breakdown widget summary and refusal (light, dark, 375px).

### Task B (PR B, `step-11-cleanup/b-speed-ui`, Sonnet; Sonnet reviewer)

**Files:** `FieldValueService::{definitions,loadFor,cardFields,input}`, `BoardService`, `IssueListController`, `IssueExportController`, `IssueService::{copy,clone,save,resolveInput}`, `FilterService::sortField`, `IssueTypeService::setFields`, `BulkEditService`, `IssueTypeController` (library order), `FilterBar.tsx`, `agentRun.ts`, `fieldColumns.ts`, `ColumnPicker.tsx`, `Import.tsx`, `BulkEditBar.tsx`, `CustomFieldInput.tsx`, `IssueListRequest`.
Tests: `tests/Feature/Fields/FieldSpeedTest.php` (new), `resources/js/{filters,agentRun,fieldColumns}.test.ts`.

Each speed item: write the count test, see it fail, fix, see it pass.
- [ ] **B1 field defs:** `definitions()` is one query (join `issue_type_fields` → `custom_fields`, live, ordered). Test: 1 query, same output as today.
- [ ] **B2 list values:** web lists and CSV export load only the `columns=` fields' values (`loadFor($issues, ?array $fieldIds)`, `null` = all, REST unchanged). Test: hydrated `IssueFieldValue` count with 1 column of 5 filled fields = issues × 1.
- [ ] **B3 board pills:** board loads only on-card field values. Test: hydrated count = on-card values only.
- [ ] **B4 clone children:** `loadFor($children)` once, `issueType.fields.field` eager, statuses read once. Test: same query count cloning with 2 and 5 children.
- [ ] **B5 retype and sort:** `resolveInput` returns the resolved type and `save` reuses it (test: one `issue_types` select by id per retype); `sortField` memoized per key with `once()` (test: one `custom_fields` lookup per `sort=field.x` list request); drop `->sortBy('id')` after `inLockOrder` in `setFields` only if the lock order test still passes, else keep and note why.
- [ ] **B6 UI tidies:** number chips accept `/^-?\d+(\.\d+)?$/` only (`0x1A`, `1e3`, `Infinity` refused; `npm test`); run diff shows Yes/No for booleans; `parseSaved` dedupes, `ColumnPicker` uses `URLSearchParams.has('columns')` and shows `errors.columns`, server counts unique keys; import mapping page marks a column picked twice; Bulk bar uses `fieldChoices()`; braces around the `default:` case; "Add a field" groups follow catalog group order, own fields last; Move-row focus already fixed (M4).
- [ ] **B7 BulkEditService:** per-call properties become locals/parameters; existing bulk tests stay green. (No service lookups by name were found: nothing to do.)
- [ ] **B8** Browser check (filter chips, Columns menu, import mapping, run diff, bulk bar) light, dark, 375px.

### Task C (PR C, `step-11-cleanup/c-locks-older`, Opus implements C1–C2; Opus reviewer)

**Files:** new `app/Exceptions/WorkspaceNotWritable.php`, `IssueService::lockWritableWorkspace` (moved), `CommentService`, `LinkService::{insert,unlink}`, `AttachmentService::{store,lifecycle}`, `BoardService::move`, `BacklogService::rank`, `IssueService::{delete,restore}`, `ReactionService`, `WatcherService`, `AuditLog.tsx`, `CommentService::update` + `WebhookPayload` (if Q1 = a), `IssueService::resolveInput` (sprint), `tests/Feature/Reports/StatusMergeReportTest.php`.
Tests: `tests/Integration/SuspensionRaceTest.php` (new), `tests/Feature/Projects/ArchiveRecheckTest.php`, `tests/Feature/Webhooks/EmitTest.php`, `tests/Feature/Sprints/SprintsOffInputTest.php`.

- [ ] **C1 error code (item 14).** `WorkspaceNotWritable extends AuthorizationException` renders `EnsureWorkspaceWritable::refusal()`'s `{error, message}` 403 for JSON (as `PlanLimitReached` does). Public `EnsureWorkspaceWritable::lockShared(int $workspaceId): void` replaces `IssueService::lockWritableWorkspace`. Test: REST save racing a suspension returns `error: workspace_suspended`.
- [ ] **C2 suspension race.** Each path takes its project row(s) (shared, id order), then `lockShared`, then its issue/comment rows: comment add/edit/delete/restore, link add/remove, attachment store (shared lock replaces `$workspace->refresh()`) and delete/restore, rank-only board move and backlog reorder, issue delete/restore, reactions, watchers. Two-process tests, one per family (comments, links, attachments, reorders, delete/restore, reactions+watchers): written before the suspension commits or refused after.
- [ ] **C3 archive recheck (item 29).** `BoardService::move`, `BacklogService::rank`, `IssueService::delete/restore` call `ProjectPolicy::ensureWritable` on the locked project row. Test: archiving between the request check and the lock refuses (simulate by archiving after the policy check via a model event in the test).
- [ ] **C4 audit labels.** Sentences for `webhook.created/updated/deleted/secret_rotated/disabled`, `github.connected/token_updated/disconnected`, and the missing `status.*` actions. Test: an `AuditLog.tsx`-reading test, or a PHP test listing every action string written in `app/` and checking each key appears in `sentences` (prevents the next gap).
- [ ] **C5 comment-edited webhook (only if Q1 = a).** `changes.body {from, to}`; `EmitTest` asserts it. No `docs/contract` schema covers webhooks, so none changes.
- [ ] **C6 sprints off (CR4).** Tests on REST, MCP, web and bulk: a sprint refused with the message, `null` and unchanged current sprint allowed.
- [ ] **C7 report test.** Statuses merged (and one deleted) after history was recorded: burndown, CFD, cycle time and velocity give the same numbers as before the merge.
- [ ] **C8 Linux photo test (only if Q2 = a).** `docker run --rm -v "$PWD":/app -w /app php:8.3-cli php -d memory_limit=128M vendor/bin/pest tests/Feature/Attachments/ImageCleanerTest.php` needs MySQL and GD; if the image lacks GD, run only the cleaner on a 4000×3000 JPEG with a one-off script in the scratchpad. Report the result in PROGRESS.md; nothing committed for it.
- [ ] **C9** Docs (CLAUDE.md lock-order line for the new paths, AGENTS.md sprint refusal, PROGRESS.md) and the final list of anything not done.

Not in this plan: the GitHub live test (owner's).
