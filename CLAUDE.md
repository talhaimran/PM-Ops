# CLAUDE.md

SPEC.md is the source of truth. PROGRESS.md logs slice progress and decisions made on ambiguous points. README.md covers setup and connecting MCP clients; AGENTS.md is the guide for agents using the app. Update AGENTS.md's tool table when tools change.

UI follows docs/design-system (start with README.md); spec 5.1 wins on conflicts.

## Working style (always on in this project)
- **superpowers**: check for a matching skill before acting. Use `superpowers:writing-plans` before each slice, `superpowers:test-driven-development` while building, `superpowers:systematic-debugging` on failures, and `superpowers:verification-before-completion` before every commit.
- **ponytail** (full): make the smallest complete change and add no unrequested abstractions or deps. Mark known limits as `shortcut: <limit>, <when to upgrade>`. Never cut validation, security, data-loss handling, or anything in SPEC.md.
- When they conflict, SPEC.md wins, then ponytail on code size, then superpowers on process.

## Stack
- Laravel 12+, PHP 8.4.1+, MySQL 8
- Inertia.js + React + TypeScript + Vite + Tailwind (Breeze, React/TS)
- Sanctum personal access tokens (abilities) for API and agent auth
- laravel/mcp: local stdio server (Artisan) + web HTTP server (Sanctum bearer)
- dedoc/scramble: OpenAPI at /docs/api and /docs/api.json
- dnd-kit (drag and drop), Pest (tests)
- No other heavy dependencies without asking the user
- Core is AGPL-3.0; never add code or dependencies with incompatible licences; ask first.

## Architecture rules
- Business logic only in `app/Services` / `app/Actions`. Inertia controllers, API controllers (`/api/v1`), and MCP tools are thin and call the same services. Never duplicate logic.
- Form Requests for validation, Policies for authorization, API Resources for JSON.
- PHP backed enums for priority and project role; issue types are rows (`IssueTypeService`).
- Agents and AI (step A): no outbound request to an AI endpoint except through an SSRF guard: resolve DNS, refuse private/loopback/link-local/reserved/CGNAT/multicast/metadata addresses (IPv4 and IPv6, incl. IPv4-mapped, and Azure's platform address 168.63.129.16; reuse `AiEndpoint`'s ranges), connect to the checked IP only (no re-resolve), and don't follow redirects (or re-check each hop). Save-time validation in `UpdateAiSettingsRequest` is not enough on its own. That guard is `AiRequestGuard`: every AI provider call is sent through `AiRequestGuard::http($endpoint)` (its `options()` give the same pin to another client). The AI key is read only through `AiSettingsService::key()`.
- DB transactions for multi-step writes; index foreign keys and filter columns.
- `Model::preventLazyLoading()` outside production; no N+1.
- Issues addressable by key (`WEB-12`) everywhere; accept names (assignee email, column name) where sensible; errors list valid options.
- Destructive API/MCP actions need `confirm: true`. Viewers and read-only tokens never write.
- Not-found lookups throw `ValidationException::withMessages([...])->status(404)` listing valid options, so API and MCP report the same message.
- MCP tools (`app/Mcp/Tools`, registered in `App\Mcp\Servers\PmServer`) use snake_case `#[Name]` and reuse Form Request `rules()`. Output goes through the `RespondsWithJson` trait (summary + JSON). Use `auth()->user()` rather than `$request->user()` in shared resources (MCP has no HTTP request user).
- Resources passed to Inertia must `->resolve()` nested collections; Inertia wraps nested resources in `{data: …}`.
- Issue input shape is the same for web, API and MCP: `status` column name, `assignee` email, `labels` names, `epic`/`parent` keys. `IssueService::resolveInput` maps them to ids.
- Activity `via` comes from `ActivityLogger`: the container binding `pm.via` (set by `PmServer::createContext`) means mcp, a PersonalAccessToken means api, otherwise web.
- Ordering uses `issues.rank` through `RankService::place()` (needs the project row locked in a transaction). Don't add other position columns.
- Never query `$user->projects()` for access: use `$user->accessibleProjects()` (applies the workspace and API token project scope).
- In tests, switching tokens needs `flushHeaders()` + `app('auth')->forgetGuards()`; headers and the Sanctum user persist within a test.
- MySQL JSON columns reorder keys; compare JSON arrays in tests with `toEqual`, not `toBe`.

## Workspaces (step 0)
Spec section 5 lists the conventions for all new code; these are how step 0 built them.
- Web routes live under `/{workspace}` (the `workspace` middleware, `ResolveWorkspace`, then `require-2fa`); `URL::defaults` fills `{workspace}`, so `route('projects.index')` needs no argument; tests use `w('/projects/WEB')` for paths. API and `/mcp` take the workspace from the token (`ResolveTokenWorkspace`). Only auth, profile, invitations and the workspace list sit outside the prefix.
- Read the current workspace from `CurrentWorkspace` only. New top-level tables get `workspace_id`; project children reach it through the project.
- `$user->accessibleProjects()` also applies the workspace: Owners and Admins see every project read-only (`viewAllProjects`) and need to join to write (`ProjectPolicy`).
- Workspace roles: `WorkspacePolicy` abilities. Role changes and removals go through `WorkspaceMemberService`, which locks the workspace row so the last Owner can't be lost.
- Plan limits: `Entitlements::ensure($workspace, Entitlement::X, $adding)` before anything that adds to a counted thing; it throws `PlanLimitReached` (API `plan_limit` 403, web dialog). People are counted by `WorkspaceUsage`, pending invitations included. Gate Cloud Free by entitlements, never by edition.
- Admin and security events go to `AuditLogger` (append-only `audit_logs`, workspace audit log); issue changes go to `ActivityLogger`. Neither stores secrets, tokens or codes.
- Asking a signed-in person for their password: `new App\Rules\CurrentPassword` (one limit per person across every form), never Laravel's `current_password`.
- A web route that creates access outliving the session (a token, a person, a role, a webhook, an AI endpoint) gets the `confirm-access` middleware (`ConfirmAccess`) and its name in `ConfirmAccessTest`'s `CONFIRM_ROUTES`; other sensitive writes go in `NO_CONFIRM_ROUTES` with the reason. Taking access away doesn't ask. Decisions, limits and how to change it: `docs/superpowers/plans/2026-12-23-confirm-access.md`.
- Test helpers in `tests/Pest.php`: `makeWorkspace`, `useWorkspace`, `asWorkspaceMember`, `joinWorkspace`, `makeProject`, `apiAs`, `w()`, `otp()`, `enableTwoFactor()`. Every new route, endpoint or MCP tool gets a case in `tests/Feature/Security/WorkspaceIsolationTest.php`.

## Agents (step A)
- `User::agent()` returns the agent behind the current token (Sanctum or OAuth); `User::canDelete()` is true for people and for agents at the Delete level. A-D1: the Sanctum token stays on the owner and carries `agent_id`; OAuth tokens and auth codes carry `agent_id` too.
- `AgentService::ensureUsable` is the per-call check (status, expiry, workspace switch, owner membership) for REST, HTTP MCP, stdio and OAuth. A new entry point must call it.
- Done is one rule: `ApprovalService::needsApproval` (an agent moving into a Done-category status). Every agent move path calls it and opens a request via `requestDone`; don't compare column positions elsewhere.
- Deletes go through `ProjectPolicy::remove` / `removeColumn` and `canDelete()`. Project settings, columns, members and invitations are people-only for agents (A-D2).
- `AiSettingsService::key()` is the only reader of the AI key; `AiEndpoint` holds the endpoint rules and ranges. `PM_AI_*` env is used only when complete (`envWarning()` says why not).
- MCP OAuth: `config/mcp.php` allowlists redirects (`PM_MCP_REDIRECT_DOMAINS` / `_SCHEMES`); consent applies the workspace's rules. Keep the allowlist narrow. `PM_MCP_ALLOWED_ORIGINS` (exact, empty by default, no `*`) adds to the origins `/mcp` accepts.
- Demo seed: the "Demo token" agent and one pending approval (WEB-5 to Done) are made through the services, so keep it that way.

## Agent runs (step B)
- `AgentRunService::start` / `startMany` is the only entry (people in the web UI, never tokens); it queues `RunAgent` with the time limit fixed then. `AiClient` is the only caller of providers, always through `AiRequestGuard`; `RunTools` are propose-only behind a fixed allowlist.
- B-R1: `ActivityLogger::forRun` binds the run, so its agent acts with `via=agent_run` and sees only what the agent may (`accessibleProjects()` also drops projects with Mode C off). `forRunApply` records a panel apply (agent and run, `via=web`).
- `ChangeSetService` is the only applier and discarder of `agent_run_changes`; `editable()` (issue visible plus `update`) is the rule, direct apply uses the role's switch (`agent_role_apply` for built-ins, `agent_roles.apply_mode`). Done still goes through `ApprovalService::needsApproval`.
- B-D6: only the starter sees a run's content; Owners and Admins see usage only. Issue data reaches the model only inside `<untrusted_issue_data>` (`RunPrompt`).
- Demo seed: the finished Triage run is made through the services with a scripted `AiClient` and a provider row that exists only while it runs.

## Statuses (step 1)
- Statuses are a workspace library (`StatusService`); columns map to them (`column_statuses`) and issues hold `status_id`. Done means the status category: `Issue::scopeOpen`, `scopeCompleted` (resolution Done) and `Status::isDone`; never a column position.
- Written in one place: status, resolution and `resolved_at` in `IssueService::create/update` (`resolution()`); `issues.version` / `comments.version` bumped there and in `CommentService`; history rows (`issue_status_history`, `sprint_scope_events`, `estimate_history`) only through `HistoryRecorder`, who/agent/via from `ActivityLogger::attribution()`.
- API/MCP issue and comment edits require `version` (stale = `EditConflict`, 409); moves don't. `overwrite` and Undo's version check are web-only.
- Lock order: approval request, then project rows (id order), then the workspace row, then issue. A row with a project FK (`project_user`, `group_project`, an invitation) share-locks its project, so writes that also hold the workspace row lock their projects first through `Entitlements::lockedAfter` (it also keeps the `plan_limit.reached` row): group changes (group row, then its projects), `MembershipService` role changes and removals, workspace member removal (all their projects) and invitation send/accept. Status library work (merge, column status changes) takes its projects before the workspace row: an insert with a `workspace_id` FK (an agent's Done request) share-locks the workspace row while holding its project. Editing, rotating and deleting a webhook lock the workspace row before the webhook row. `DevLinkService` locks rows in issue-id order in `write`, `upsert` and `recordCheck` (an existing row `FOR UPDATE` before `insertOrIgnore`), and retries a deadlocked delivery (5 tries). Writes that lock several issues take them in id order: `IssueService::lockRows` (delete, bulk delete, restore, `issues:purge`), link add/remove, retype and re-parent, `updateMany`, date shifts, version release. Not in id order: `RankService::renumber` (rank order) and the copied sub-tasks' `clones` links, both under their project row FOR UPDATE, and project deletion.
- Suspension recheck (3-R16): a write takes the workspace row shared through `EnsureWorkspaceWritable::lockShared` (refusal: `WorkspaceNotWritable`, the middleware's `{error, message}` 403) after its project rows and before its own. `EnsureWorkspaceWritable::lockProject($id)` share-locks the project row, then the workspace: comment add/edit/delete/restore (project id read before the transaction), reactions, manual watch/unwatch (autoWatch runs in its caller's locks), bulk delete (before the issue row). `ProjectPolicy::lockWritable($id, forUpdate)` adds the archive check on the locked row: issue delete/restore (shared); board move, backlog rank and attachment delete/restore (FOR UPDATE). Link add and remove share-lock both project rows in id order, then the workspace row (`lockShared`), then the issue rows in id order (an add that replaces a duplicate's original locks that issue too). Under the locks an add refuses when either project is archived; a remove asks `IssuePolicy::unlink` again, so it goes through while either project allows it. A clone with links locks the linked projects with its own, the workspace row and the linked issues up front, so `link()` inside it never waits for a project or workspace row. Attachment upload already holds the workspace row FOR UPDATE (`lockedAfter`).
- Inertia dialogs that must show a refusal need `preserveState: true` on the visit, else the page remounts and the dialog closes.

## Links (step 2)
- `LinkService` is the only writer of `issue_links` (stored once, forward). `withLinkLock($issue, fn)` is the per-workspace named lock (`pm:links:{workspace_id}`, `pm.link_lock_timeout`): take it before any transaction or row lock; it's re-entrant per session. `link()`, `unlink()`, shifting updates and `clone(links: true)` use it; anything new that adds blocks/precedes links must too.
- 2-D4 gate: entering an In Progress-category status while blocked or before a predecessor resolves needs `confirm: true` on REST/MCP (web: `WarningConfirm`); bulk names every warned item and saves nothing; Undo, overwrite and approvals don't ask.
- Visibility: everything that shows a link filters through `accessibleProjects()` / `Issue::visibleTo` (and `Activity::visibleTo`); hidden issues are never counted, listed or hinted in warnings.
- Date shifts write through `IssueService::update` (version, activity, `shifted_by`); bulk only proposes; Undo and approvals never shift; `pm.shift_limit` counts movers.
- Clone caps (`pm.clone_limit`) are checked before any lock and again inside the transaction.
- Focus is `DashboardService::withFocus` (My issues rows only; REST `/me/issues` and MCP `my_issues`).

## Collaboration and events (step 3)
- Watchers: `WatcherService` is the only writer of `issue_watchers`; naming another person is authorized (`IssuePolicy::watchOthers` / `unwatchOthers`) before the email is looked up. An agent's watch is its owner's.
- Notifications are written only by `NotificationService::notify` (model `InboxItem`; never `$user->notifications()`), called from `NotifyOnActivity` (listens to `ActivityRecorded`) and `MentionService`. Never notify the actor; read everything through `InboxItem::visibleTo`. Batching and the daily agent summary live in `NotificationService`.
- Mentions: `MentionService::sync` is the only writer of `mentions`; parse and render through `RenderedText`. Non-member and over-limit mentions are `warnings`, never errors. Reactions go through `ReactionService` (no activity row, no version bump).
- Broadcasts carry ids, keys and kind only (`ProjectChanged`, `NotificationsChanged`, empty `broadcastWith()`); dispatch after commit via `BroadcastChanges` or the service. Channels (`routes/channels.php`): people only, member of that workspace, then `accessibleProjects()`; `user.{u}` only for u. Pages use `useLiveReload` (30 s poll without Reverb).
- Writable check: `Workspace::isWritable()` is the one rule (suspended or archived); `EnsureWorkspaceWritable` covers web/REST writes and `PmServer` MCP tools without `readOnlyHint`. Scheduled jobs still run.
- Support sessions: `SupportSessionService` issues and ends them; `EndSupportSession` confines the request to the session's workspace pages and the `support_session` request attribute marks it. They never write and skip 2FA.
- Internal admin API (`/internal/v1`, `routes/internal.php`): 404 when `PM_INTERNAL_API_TOKEN` is empty, `Idempotency-Key` on writes, logic in `AdminApiService`.
- System events: audit rows (`AuditRecorded`) become `system_events` through `RecordSystemEvents`; `SystemEventService::record` writes the outbox row and `dispatchPending` re-queues stalled ones. Never send from the request; `DeliverSystemEvent` carries only the id.
- Billing link: `BillingLink` builds the signed 5-minute token; Owners only, hidden when unset or in a support session.
- Contract: JSON Schemas in `docs/contract/` (admin-api, events, billing-token) are validated by `ContractTest`; change a payload and its schema together.

## Admin extras (step 5)
- `GroupService` is the only writer of the group tables. An effective project role (`project_user.role`) is the highest of `direct_role` and the person's groups' roles, and `GroupService::syncRoles` recomputes it. Every writer ends with `syncRoles`; the only places that write `role` themselves are a new member's first row, where `role` = `direct_role` (`MembershipService::add`, which then syncs, and `InvitationService::accept`, which has no groups to add). `MembershipService` writes `direct_role` then syncs; last-Admin checks go through `GroupService::keepingAdmins`. Group changes (and anything else that touches both project rows and the workspace row) run in `Entitlements::lockedAfter`: group row, its projects in id order, then the workspace row; they refuse with `plan_limit`. `AgentService` create/update and `SavedFilterService::create` take their projects the same way.
- `Project::isWritable()` is the archived rule; `ProjectPolicy::ensureWritable` refuses with "WEB is archived. Restore it to make changes." Lists and pickers leave archived projects out unless a filter or `archived: true` names one. `ProjectService::archive` / `restore`; categories only through `ProjectCategoryService`.
- `Workspace::members()` hides deactivated people (so sessions, tokens, channels, mentions and `WorkspaceUsage` skip them); `allMembers()` is for the Members page, the audit log's people filter, deactivate/reactivate and removal only. `Project::activeMembers()` is for assignee pickers and "only Admin" counts. `WorkspaceMemberService::deactivate` / `reactivate` / `reassign` are the only paths.
- `IssueService::resolveTeamId` resolves the `group` input (handle or name) and requires a `group_project` row; `RenderedText::groupMentions()` and `MentionService::sync` handle `@handle`.
- `UndoService::signature` signs a web Undo of an issue edit (`undo_sig`); without it the Undo is refused.
- `CsvImportService` is the only importer (row numbers are the spreadsheet's: header = row 1, blank lines count, a multi-line cell is one row): the pending upload lives in the cache (`pm:import:{workspace}:{user}:{project}`, 30 min), `preview()` and `import()` run the same checks, import is all-or-nothing in one transaction. Limits `pm.import_kb`, `pm.import_rows`, `pm.import_new_labels`. Web and people only.
- `ProjectExportService::zip()` (wrapping `stream()`) is the only exporter (`ProjectPolicy::export`, works in every workspace and project state, streams in `pm.export_chunk` chunks). It's not a snapshot (`exported_at`).
- Project templates: `App\Support\ProjectTemplates` and `ProjectService::create(template | copy_from)`; web form only. Every action here writes an `AuditLogger` event and nothing in step 5 adds a REST or MCP tool.

## Attachments (step 6)
- `AttachmentService` is the only writer of `attachments` and the only thing that builds a file response (`response()`); web, REST and MCP call it. Never a public disk, `Storage::url()`, `temporaryUrl()` or presigned link: downloads are signed web links re-checked against the viewer, or token routes.
- Type comes from the bytes (`finfo`), never the client's MIME or extension; only `Attachment::INLINE` types go out inline, the rest are downloads, always with `nosniff`. The stored path is `{workspace}/{project}/{uuid}`; the name is cleaned (`cleanName`) and only used in `Content-Disposition`. Images go through `ImageCleaner` (GD; drops metadata, refuses what it can't clean).
- `attachment:ID` in Markdown is resolved by `RenderedText` for the issue's own non-deleted attachments only; anything else is "Attachment unavailable", and other images render as links.
- Files are deleted only after commit (`forget`, `forgetFolder`), so a rollback never loses one; a failed insert deletes what it stored. Limits are checked inside the project and workspace locks (`Entitlements::lockedAfter`, `ensureRoom`).
- Tests fake the attachments disk (`tests/Pest.php`, Feature suite): deletes remove folders by workspace and project id, which a dev install shares.
- Storage is `WorkspaceUsage::storageBytes` (every row until purged); `storage:report` sends `storage.changed` from it. Demo seed: the WEB-1 PNG is made with GD and stored through the service.

## Search and filters (step 4)
- `FilterService` is the only filter: `rules()`/`schema()` for input, `normalize()` then `apply()` on a query, `options()` for the choices a viewer may see (at most `OPTION_LIMIT` per field). Board, lists, Search, export, REST, MCP, saved filters, bulk "all matching" and plain-English search all go through it; don't add another filter path.
- Saved filters: `SavedFilterService` is the only writer (web only); `SavedFilter::visibleTo` is the one read rule. A shared filter runs inside its project with the runner's visibility.
- `BulkEditService` (`preview`, `apply`, `undo`) is the only bulk path on the web; each issue goes through `IssueService` with its version. The Undo token is encrypted and bound to the person and workspace.
- Plain-English search: `PlainSearchService` + `FilterPrompt`, session only. Only filter options (never emails or issue text) go to the model, inside `RunPrompt::untrusted`; the reply is fitted back to `options()`. Tokens go to `ai_requests` and count in `AiSettingsService::usage()` / `capReached()`, failed calls by `AiProviderError`'s estimate.
- Full-text search depends on InnoDB FULLTEXT indexes, so its tests live in `tests/Integration/FullTextSearchTest.php` (committed rows).

## Webhooks and GitHub (step 7)
- `WebhookService` is the only writer of `webhooks` / `webhook_deliveries` and the only emitter. Rows are written inside the change's own transaction (a savepoint, via `ActivityLogger::log` → `WebhookService::fromActivity`); only `DeliverWebhook::dispatch` waits for commit, and `dispatchPending` re-queues stalled rows. A deadlock in that part is rethrown; other errors are reported and swallowed.
- `DeliverWebhook` carries only the delivery id; `deliver` re-reads the webhook (active, plan, URL, secret) every attempt. The body is the stored JSON, signed `X-Pm-Signature: sha256=HMAC({timestamp}.{body})` with `X-Pm-Timestamp`, `X-Pm-Event`, `X-Pm-Delivery`.
- Every outbound call goes through `AiRequestGuard::http($url, 'webhook' | 'github')`; `GithubClient` is the only GitHub API caller and only verifies the repo. Never quote a request, response or token in an error or log.
- Payloads come only from `WebhookPayload`: people by name, never email (7-D1), and only the webhook's own project's keys (7-D2).
- `DevLinkService` is the only writer of `dev_links`: this project's live issues, service-built URLs, type-checked payload fields. Check status is from `check_run` / `status` events, not API calls.
- `POST /github/webhook/{hook_id}` sits outside the web group (no session, CSRF or workspace middleware) and checks hook id, size, HMAC, then plan, then delivery id (5-minute processing lease, "done" for a day after a final answer), only then the JSON. Verify before parsing.
- Secrets (webhook secret, GitHub token and webhook secret) are `encrypted` and hidden, shown once through `SecretOnce`; their pages call `Inertia::encryptHistory()` and closing the dialog clears the flash from history. `api_key` and `token` are in `dontFlash`. Neither goes in an audit row or a later prop.
- Webhook and GitHub settings are web only and people only (`ProjectPolicy::manage`); a webhook or connection is found in the route's project only (404 otherwise).

## Versions (step 8)
- `VersionService` is the only writer of `versions` and of the release move. Every version write (create, update, release, publish notes) locks the project row first, then re-reads the version row; an issue save carrying `fix_versions` / `affects_versions` locks the project row before the issue row. `release` locks the project, the version, the workspace row (shared), then the open issues in id order (`Issue::whereKey(..)->orderBy('id')->lockForUpdate()`), so a concurrent delete waits or is skipped.
- A `Version` is a release; `issues.version` / `comments.version` are edit counters (step 1). Don't mix the names: the REST/MCP issue field is `version` (counter), versions are `fix_versions` / `affects_versions` (names).
- Version filters (`fix_version`, `affects_version`) live only in `FilterService`; `options()['versions']` lists non-archived names, `archived_versions` feeds bulk Remove only.
- Three count paths must agree: `VersionService::summary` (viewer-scoped; categories, open, resolved, points, warnings) feeds the release page and preview; `withCounts` feeds `VersionResource` and the Versions page; `WebhookPayload::version` feeds the webhook. Change `open`/`resolved`/`done` in all three together. `issues.done` (resolution Done, `Issue::scopeCompleted`) drives progress bars; `resolved` is any resolution. Counts and summaries cover the version's own project and what the viewer can see.
- Release notes only through `ReleaseNotesService`: `sources` (at most 200 resolution Done issues, `truncated` says when it cut), `draft` (web, people only, Mode C, never stored) and `publish` (people only, audited as `version.release_notes_published`, text not logged). Agents get sources only (`draft_release_notes`, `read_version`), never AI text. Rendered through `RenderedText` with no attachments.
- Audit labels for every `version.*` action are in `AuditLog.tsx`'s `sentences`; add one when a new action is written.

## Issue hierarchy and types (step 9)
- `IssueTypeService` is the only writer and resolver of `issue_types` (name or built-in key, case-insensitive, per workspace). Every locking read of the table goes through `IssueTypeService::inLockOrder` (forced `(workspace_id, key)` index), so all type locks are taken in one order.
- `IssueService::validateParent` is the one level rule (a parent is exactly one level up, Sub-task needs one, same project unless level 2). Hierarchy is `parent_id` only; `issues.epic_id` and `issues.type` are gone.
- Tree reads (breadcrumb, children, rollups, tree, parent-options) only through `IssueTreeService` with the viewer; a hidden parent or child is never shown, counted or hinted.
- Re-parent lock order: project row, then the issue and its new parent in id order (a retype adds its current parent and children).
- Delete, restore and purge cascade to level −1 children only; `parent_id`'s FK is `nullOnDelete`, so other children keep living with no parent.
- Old names `epic`, `subtasks`, `epic_issues` are aliases (9-D2); output `type` is the type's name.
- Custom field lock order (step 11): settings writes take the workspace row (`Entitlements::locked`), then type rows FOR UPDATE (`IssueTypeService::setFields` only), then field rows FOR UPDATE (`CustomFieldService::inLockOrder`, or the one field by id); they never lock project or issue rows. Issue creates, saves and bulk saves take the project row(s), then the workspace row (shared, rechecking `isWritable()`), then the issue row, type rows (shared), then field rows (shared); approvals take the workspace row before the issue row too. `IssueTypeService::addPreset` runs whole under `Entitlements::locked` (workspace row before the type insert, whose FK share-locks it), so two presets can't deadlock.

## Custom fields (step 11)
- Three writers: `CustomFieldService` (`custom_fields`, the library), `IssueTypeService::setFields` (`issue_type_fields`), `FieldValueService` (`issue_field_values`, only from `IssueService::create/save`; clone goes through `create`). Field lookup is one rule: `CustomFieldService::resolve` / `resolveMany` (exact key, then name, then key in any case).
- Input and output are `custom_fields: {key|name: value}` (never `fields`, which is the sparse-field parameter); output keys by field key, people as email/`{name, email}`, options by name. Activity change key is `field:{key}`; a run's field change targets `field:{key}` too. Required-on-create and defaults live in `FieldValueService::resolve` (create only); a retype drops values only after `confirm`.
- Limits (11-R6): own fields need `custom_fields_mode` full and a slot under min(`pm.custom_fields_cap`, `custom_fields_own_max`), the cap applying in every edition; catalog fields count against `custom_fields_enabled_max` when first enabled on a type. Checked inside `Entitlements::locked`; value writes, import and clone never create or enable a field. Nothing is switched off on a downgrade.
- Reads in bulk: `FieldValueService::loadFor` for lists, boards and export (a fixed number of queries); `FieldValueService::batch` (via `IssueService::batch`) reads definitions once for a CSV import. A number is printed from the stored decimal (`FieldValueService::number`), never a PHP float. An option can't be named exactly lowercase `none` (the Empty filter keyword).
- Lock order is under Issue hierarchy and types above. Import never creates fields; `CsvImportService` maps `field:{key}` mapping entries, resolved once per import.
- Deleting an account removes that person's user-field values (`value_user_id` cascades; an exception to the data-safety rule, owner ruling).
- Also limited: own fields count archived ones against `pm.custom_fields_total_cap` (100) on create only (CR2); `resolveMany` refuses more than 50 refs; a number default is stored as its normal string.

## Planning and reporting (step 10)
- `ReportService` is the only report reader (reports, report CSV, report widgets, version burnup, `get_report` all call it; the sprint progress, breakdown and created vs resolved widgets read current issue columns) and `HistoryWindow::start($workspace)` the one `history_days` rule (reports, widgets, CSV, activity lists clip to it and say `history_limited`). Reports read the history tables (`issue_status_history`, `sprint_scope_events`, `estimate_history`, `issue_scope_events`), never `activities.changes`, and start from `Issue::visibleTo($viewer)`.
- `issue_scope_events` is written only by `HistoryRecorder::scopeChanged` (fix versions and parent changes, from `IssueService`, inside the change's transaction). No backfill: burnup scope before the first event is the approximate baseline (10-D2, 10-R19).
- Estimates: `estimate` writes the project's unit; both values are kept (`story_points`, `estimate_hours`); history rows carry the unit. Planning settings (`estimate_unit`, `sprints_enabled`, `done_clear_days`) go through `ProjectService::updatePlanning` (project row lock, audited), web and people only.
- WIP check: `IssueService::update` next to the 2-D4 gate, read under the project row lock. Web asks (`wip_limit` 422, `confirm`), REST/MCP/agents save with a warning, Undo and approvals neither ask nor warn. `BoardService::setWipLimit` is the only writer of `column_wip_limits`. Lock order (10-R18): `updatePlanning` and WIP-limit writes take the project row, then the `column_wip_limits` row; dashboard create/copy go through `Entitlements::lockedAfter` (shared project row, then the workspace row).
- Done clearing is a read filter, never a write: the board's `cleared` is the FilterService boolean applied by `BoardService::filterCleared`. The cutoff rule is in both PHP (the board) and SQL (the filter): change one, change both. Search, lists, reports, timeline and exports never apply it.
- `TimelineService::timeline` feeds the page, REST and `get_timeline`; hidden issues are never rows, arrows or counts.
- Dashboards: `DashboardService` is the only writer and `Dashboard::visibleTo` the one read rule. `addWidget` locks the dashboard row as a leaf lock, after any project or workspace row (adds to 10-R18). `ensureDefault` takes the workspace row lock and only when the person has no dashboard yet: callers do an unlocked `own()` read first; never call it inside a transaction that has already read, nor on a partial reload (`tests/Integration/DefaultDashboardConcurrencyTest.php`). The pending approvals widget returns `{requests, more}`, at most 10, from `ApprovalService::decidable()`.
- `resources/js/useLiveReload.ts`: a hidden tab pauses polling; events within 500 ms make one reload; a polling page reloads once when its tab is shown again; `alwaysPoll` is for data no channel announces.
- `resources/js/Pages/Dashboard.tsx` is no longer routed (the owner decides when to delete it).
- Demo seed: history (a completed sprint, the active sprint's moves, OPS) is made through the services with `Carbon::setTestNow`, always reset in `finally`; never insert history rows directly.

## UI rules (step U)
- Tokens: `tailwind.config.js` reads `docs/design-system/tokens.json`; use the token classes (`bg-card`, `text-muted`, `tint-amber`, `rounded-ctl`, `h-control-h`…). No hex colours, no default Tailwind colours, no `/40`-style opacity on token colours (they are CSS variables). `tests/Feature/Ui/DesignTokensTest.php` enforces this.
- Motion: timings only from `resources/js/motion.ts` (`transition('drawerIn')`), never number literals in components. Reduced motion is handled there and in `app.css`.
- Icons: `lucide-react` only. Dialogs: `Modal` / `WarningConfirm` (Headless UI). Empty lists: `EmptyState`.
- Undo: a reversible web change flashes `undo` (`UndoService`), the `Toaster` sends it back with `undo_of`. Web-only; API/MCP input shapes don't carry it.
- Deletes are soft (`deleted_at` on issues and comments). `IssueService::delete($issue, $actor)` / `restore()`; project deletion is the only hard delete besides `issues:purge`.
- Issue URLs come from `resources/js/issueUrl.ts`; a page that can peek passes `'peek' => $this->peek($request)` (`PresentsIssue`) and renders `<IssueDrawer />`.
- Frontend unit tests: `npm test` (Node's built-in runner, `resources/js/**/*.test.ts`).

## Commands
- Dev servers: `composer run dev` (runs `php artisan dev`: server + queue + vite). Browser preview: `.claude/launch.json` entries `dev` (vite :5173) and `app` (artisan serve :8000).
- Demo data: `php artisan migrate:fresh --seed` (DemoSeeder) creates workspace Demo (`/demo`) with demo@example.com / password as Owner, project WEB (completed and active sprints with history, two starred saved filters), Kanban project OPS (hours, WIP limit) and two dashboards and prints a demo API token. Re-running without fresh skips.
- Tests: `php artisan test` (Pest), one file: `php artisan test tests/Feature/XTest.php`. Tests run on MySQL db `pm_monkey_test` (phpunit.xml), not SQLite, because row locks matter.
- Lint: `vendor/bin/pint` (PHP); `npm run build` runs `tsc` as the TS check
- Build frontend: `npm run build`
- Migrate/seed: `php artisan migrate`, `php artisan migrate:fresh --seed`
- MCP: HTTP `POST /mcp` (Sanctum bearer, `throttle:api`), stdio `PM_MCP_TOKEN=… php artisan mcp:start pm` (routes/ai.php). New tools must be added to `PmServer::$tools`.
- Real-process tests live in `tests/Integration` (DatabaseTruncation, not RefreshDatabase, so spawned processes see committed rows).

## Per-slice checklist
migrate → Pest suite green → `npm run build` → "Before every PR" list → security review of the diff → update PROGRESS.md → git commit.

## Before every PR: past review findings
The causes behind the findings in PRs 28-118. Go through them on the diff, write in the PR what was checked, and give this list to anyone who builds or reviews. `ReviewLessonsTest` and `ConfirmAccessTest` catch the usual forms of 1, 4 (file writes), 5 and 6 by reading the source and routes, not every form; the rest needs a person. A new finding: fix its siblings too, then sharpen a line here, and prefer a test to a reminder.
1. **Siblings:** a rule or fix in one place is needed in every other route, entry point (web, REST, MCP, job), state (archived, deleted, deactivated, suspended) and role with the same need. Judge an exclusion as an attacker would.
2. **Check, then act:** anything decided before a lock (parent alive, project id, writable, cap) is read again under it, in the documented lock order; cover it with a two-process test.
3. **Undo and replay:** a token names one unique event and is signed; never a timestamp or a flag the client sends.
4. **Failure between steps:** outbox row in the same transaction, dedupe markers that recover, job locks longer than the retry window, file and storage writes checked (a disk may return false instead of throwing), cleanup (after commit, or in a `catch`) that never throws or hides the first error.
5. **Permission before lookup:** a Form Request that looks something up authorizes in `authorize()`. Links, inbox items and pages check today's access.
6. **Secrets:** a new secret input goes in `dontFlash`, never in logs, audit rows or later props.
7. **Limits:** refuse before doing the work, stop a batch at the first refusal, say when a list was cut.
8. **Empty isn't missing:** null, `"0"`, false, `none`, a deleted default, an unsaved row's id.
9. **Lossy conversion:** no floats for stored decimals; separators inside names and files.
10. **Tests that prove something:** fails without the fix, does the real action, has no branch that always passes, uses the hard timing (same second).
11. **Promises:** test each guarantee in the PR, plan or UI against its worst case, data and sessions from before the deploy included, or narrow the words. Read the changelog of an upgraded package.
12. **Settings, forms, migrations:** a readable audit row for every settings change, `aria-describedby` on form errors, `down()` removes only what `up()` made.

## Security review (every slice/step)
Run the claude-security plugin's "scan changes" on the diff. If it's unavailable, review the diff yourself for: authz/Policy gaps, API token scope and read-only bypasses, cross-project data leaks, mass assignment, XSS (rendered Markdown, dangerouslySetInnerHTML, user-supplied names/labels/comments), CSRF, injection, and secrets in code or logs. Prove each real finding with a failing test first, fix it, keep the test in tests/Feature/Security/, and log it in PROGRESS.md. Never commit with an open high or critical finding.
