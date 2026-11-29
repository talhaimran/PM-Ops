# Step B rulings (made by the engineering manager during execution)

All 52, in the order they were made. Format: what — why — cost if wrong.

1. list-view runs add row checkboxes to IssueTable on the Search page only — no selection exists yet; step 4 bulk edit reuses it — cost if wrong: a small UI rework in step 4.
1. browser check uses a throwaway local openai_compatible fake, no app code — localhost endpoints are allowed self-hosted — cost if wrong: none to the product.
1. a typed instruction without a role runs with all five run tools, propose-only (B-R17) — spec says "pick a role or type an instruction" but names no tools — cost if wrong: one config line.
1. agent_runs.issue_id nullOnDelete + issue_key copied (B-R18) — project hard delete must not erase token usage — cost if wrong: one FK option.
1. T1 migration adds `agent_runs.issue_key`, `issue_id` nullOnDelete, `role_id` nullOnDelete, `agent_run_changes.run_id` cascadeOnDelete — B-R16/B-R18 require runs to outlive issues and roles — cost if wrong: one migration edit before merge.
1. T2's direct-apply attribution test moves to T3 (ChangeSetService lands there); T2 instead asserts attribution() inside forRun gives via=agent_run, agent_id, agent_run_id — the applier doesn't exist in T2 — cost if wrong: none, the case is still tested in T3.
1. agent_runs.user_id becomes nullable nullOnDelete (fix round) — same reason as B-R18: deleting an account must not erase month usage — cost if wrong: one FK option in an unmerged migration.
1. a stored endpoint overrides the default base URL for every provider (keep) — step A's Settings → AI already offers "Endpoint (optional)" for all providers (gateways, Azure-style proxies), and every endpoint still passes AiRequestGuard — cost if wrong: one line.
1. Google token usage outside streaming is unverified; parked — the OpenAI adapter reads `usage` and a missing `usage` counts 0; add a `shortcut:` noting budgets/cap undercount if a provider omits usage; verify with a live key when one exists — cost if wrong: Google runs undercount tokens.
1. Anthropic 4096 max_tokens per call (shortcut-marked) accepted — replies are short PM text — cost if wrong: truncated long drafts.
1. Minor 2 (DatabaseTruncation empties seeded agent_roles) deferred to the first integration test that needs roles — no integration test uses them in T1 — cost if wrong: a re-seed line later.
1. Minor 6 (UTC month window) accepted with its comment — app timezone is UTC — cost if wrong: usage off by hours at month edges.
1. unknown usage (missing, partial, null, negative, non-numeric) is estimated at ceil(bytes/3) per side, AiReply.usageEstimated flags it; the call is not failed — fail-closed would break compatible gateways that omit usage, while a high estimate keeps the budget and cap safe — cost if wrong: estimates overcount, so runs stop early on such gateways.
1. no provider tokenizer — needs a dependency or an extra guarded call per step, and the three named providers report usage; only odd gateways hit the estimate — budgets drift on those gateways only.
1. T2 builds proposals only; direct apply and its attribution test go to T3 with ChangeSetService — the applier lands there — cost if wrong: none, still tested in T3.
1. start() called through a token throws AuthorizationException (403) — routes arrive in T3 — cost if wrong: one check.
1. project agent instructions stay in the system prompt, labelled as Admin-written — spec 8 lists them with role instructions as run guidance, they are people-only settings (A-D2) so no agent or issue text can write them — cost if wrong: one line moves them into the user message.
1. propose_fields uses `title` (not "summary") — matches the issue input shape Task 3 applies — cost if wrong: a rename.
1. start refuses a project Viewer and a non-writable workspace — every run ends in a proposal the starter applies, and a Viewer can apply none of it; viewers and suspended workspaces never write — cost if wrong: Viewers lose read-only summaries; one check.
1. audit/inbox rows written while bound carry agent_run_id — intended by B-R1 attribution — cost if wrong: none.
1. an Owner/Admin who hasn't joined the issue's project can't start a run — same as the existing write rule (Owners/Admins see all projects read-only, join to write) — cost if wrong: one policy call.
1. a reply that crosses the run budget is not acted on (no tool calls, no comment); run fails with the budget message — B-R15 says stop at the budget; acting on a reply past it is the overshoot the review flags — cost if wrong: one wasted final reply per over-budget run.
1. no provider-side output cap change; the post-reply check is the guarantee — OpenAI-compatible endpoints disagree on max_tokens vs max_completion_tokens — cost if wrong: one reply's output can run past the budget before it is discarded.
1. crash logs keep run id, class and file:line only — a throwable's message can carry provider bodies or issue data — cost if wrong: harder debugging of a crash.
1. reserve role name "Instruction" in Task 5 (custom roles don't exist yet) — no schema marker needed — cost if wrong: one Form Request rule plus a test in PR 5.
1. direct apply in the job via ChangeSetService::apply under forRun, only role apply mode "apply" + role set + agent Write level — B-R7/B-R17 — cost if wrong: one condition.
1. panel apply as the starter, via web, with agent_id + agent_run_id (forApproval pattern) — B-R7 — cost if wrong: attribution fields on activity rows.
1. change row lockForUpdate; only proposed (or conflict for discard) can be acted on — prevents double apply — cost if wrong: none.
1. panel apply allowed after Mode C turned off — no provider call, the starter's own edit — cost if wrong: one check.
1. no Undo for apply/discard in T3 — several changes at once — cost if wrong: an Undo flash later.
1. field conflicts per field (conflict only if changesSince lists that field; else apply on the fresh version) — literal B-R8 would conflict every multi-field proposal with itself, contradicting Review Focus 3 — cost if wrong: an unrelated edit no longer blocks a field.
1. no AgentRunPolicy; visibleTo (404) + IssuePolicy::update — one rule already used by cancel — cost if wrong: a thin policy class later.
1. applyOne/discardOne folded into apply/discard with optional {change} — cost if wrong: none.
1. direct apply in AgentRunService::applyDirectly (job stays thin) — logic in services per CLAUDE.md — cost if wrong: none.
1. panel apply allowed for a paused/revoked/deleted agent's run — a person reviews and applies as themselves — cost if wrong: one ensureUsable call.
1. CommentService::add reads agent_id from attribution() — makes panel-applied comment the agent's — cost if wrong: comments' agent_id shifts in other bindings (reviewer to check).
1. forRunApply binding; inbox rows lack agent_run_id — not required — cost if wrong: one field on inbox rows.
1. Minor 3 (applying() binding not user-scoped) and Minor 5 (lookups in controller) parked for the final review — no current wrong output — cost if wrong: small refactor later.
1. props in PresentsIssue (page + peek); `ask` only with provider + Mode C on + viewer can contribute — Viewers can't apply — cost if wrong: one condition.
1. `run` shows without a provider (own past proposals still applicable) — spec "parts that need a provider" means starting — cost if wrong: hide one prop.
1. AgentRunResource gains `instruction` (starter-only) for "Propose again" — B-R8 needs a re-run — cost if wrong: one field.
1. Discard all asks via WarningConfirm; single discard doesn't — no Undo by T3 ruling — cost if wrong: one dialog.
1. custom role names unique per workspace, not a built-in name nor "Instruction" (any case) — PR 52 rescan fallback — cost if wrong: one rule.
1. list start `issues` distinct 1–25 — closes parked startMany duplicates — cost if wrong: none.
1. recent runs list (admins) shows who/agent/key/role/status/tokens/when, never instruction, steps or changes — B-D6 — cost if wrong: less detail for admins.
1. day-limit dialog "2 of 5 used" with 5 selected is accepted for Review Focus 5 — spec asks for the count and the limit — cost if wrong: one message string.
1. demo seed run — temp openai_compatible provider row via AiProvider model (no key, localhost:11434), fake AiClient bound before start, run, row deleted in finally; skip if unusable (Cloud). No provider left, no audit noise — spec 5.1 hides provider parts without one — cost if wrong: demo needs a provider for new runs (README says so).
1. I2 — runs get their own `agent-runs` connection (database driver, retry_after 660; sync when QUEUE_CONNECTION=sync), dev command adds a runs listener, README adds a second Supervisor program; loop stops on any non-Running status — reviewer scenario (blocked broadcasts; double pickup with ≥2 workers) — cost if wrong: one extra worker process for installs.
1. take M1, M2, M3, M4, M5, M6, M8, M9 (via I1), M10; keep M7 parked (role read at run start, as #14) — cheap and user-visible vs intended behavior — cost if wrong: small.
1. all 10 "Declined to judge" lines accepted as stated (each is an owner/manager ruling, spec wording, or pre-existing behavior) — cost if wrong: revisit per line.
1. accept applyOne blocking Cancelled+Failed (final comment applies after Finished) and mb_strcut 65000 bytes (TEXT is bytes) — both more correct than the brief — cost if wrong: none.
1. park both — safe direction, negligible memory — cost if wrong: a spurious conflict row on a re-proposed field under direct apply.
