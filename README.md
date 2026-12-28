# PmOps

A lightweight, self-hosted, Jira-like project tracker that people use through a web UI and AI agents use through an MCP server and a documented REST API.

- **Workspaces** hold projects and people, with roles Owner, Admin and Member, an audit log, plan limits, two-factor authentication and Google or GitHub sign-in. Every page lives under the workspace's address (`/acme/projects/WEB`).
- **Projects** with short keys (`WEB`) and issues numbered per project (`WEB-12`). Roles per project: Admin, Member, Viewer.
- **Issues:** workspace issue types (Initiative, Epic, Story, Task, Bug and Sub-task built in), priorities, assignee, labels, story points, due dates, a parent hierarchy (Initiative, Epic, Story/Task/Bug, Sub-task). Descriptions and comments are Markdown, and an activity log records who changed what and whether it came via web, API or MCP (with the token name).
- **Kanban board** with drag and drop and per-project columns. Each column shows one or more **statuses** from the workspace's status library; a status has a category (To do, In progress, Done), and Done means "category Done", wherever its column sits. **Backlog** with drag-to-rank. **Sprints:** create, start and complete, with unfinished issues moved to the backlog or the next sprint.
- **List view**, cross-project **search**, and **dashboards** (a personal default plus shared ones) of widgets such as my issues, sprint progress and charts, plus **reports** and a **timeline** (see Planning and reporting).
- **For agents:** 58 MCP tools over HTTP or stdio, a REST API with OpenAPI docs, agents with read, write or delete levels and project-scoped tokens, Idempotency-Key, per-agent rate limits, bulk create/update, and errors that list the valid options.

See [AGENTS.md](AGENTS.md) for how agents should use it. [SPEC.md](SPEC.md) is the product spec, and [PROGRESS.md](PROGRESS.md) logs the decisions made while building it.

## Requirements

- PHP 8.4.1+ (tested on 8.5) with `pdo_mysql`, `mbstring`, `intl`, `bcmath`, `gd` (with JPEG and WebP) and `exif` (attachments: images are re-encoded to drop location data)
- Composer 2
- MySQL 8+
- Node 20+ and npm

On macOS: `brew install php composer mysql node && brew services start mysql`.

## Setup

```bash
git clone <this repo> PM-Ops && cd PM-Ops
composer install
npm install
cp .env.example .env
php artisan key:generate
php artisan passport:keys    # signing keys for MCP clients' OAuth tokens (storage/oauth-*.key, not committed)
```

Create the databases and a user that matches `.env` (`pm_monkey` / `pm_monkey` by default; change both for anything beyond local use):

```bash
mysql -uroot -p -e "CREATE DATABASE pm_monkey; CREATE DATABASE pm_monkey_test;
  CREATE USER 'pm_monkey'@'localhost' IDENTIFIED BY 'pm_monkey'; CREATE USER 'pm_monkey'@'127.0.0.1' IDENTIFIED BY 'pm_monkey';
  GRANT ALL ON pm_monkey.* TO 'pm_monkey'@'localhost'; GRANT ALL ON pm_monkey_test.* TO 'pm_monkey'@'localhost';
  GRANT ALL ON pm_monkey.* TO 'pm_monkey'@'127.0.0.1'; GRANT ALL ON pm_monkey_test.* TO 'pm_monkey'@'127.0.0.1';"
```

Migrate and load the demo workspace:

```bash
php artisan migrate:fresh --seed
```

The seed prints a **demo API token** (for the "Demo token" agent) and creates workspace **Demo** at `/demo`:

| Login | Password | Workspace role | Role in WEB |
|---|---|---|---|
| demo@example.com | password | Owner | Admin |
| alex@example.com | password | Admin | Member |
| sam@example.com | password | Member | Member (Viewer directly, Member through the QA group) |

It also creates project **WEB** (about 37 issues, labels, epics, sub-tasks, a completed sprint with dated history, the active sprint and a planned one), project **OPS** (a Kanban board counted in hours, with a WIP limit of 3 on In Progress), demo's default dashboard and one dashboard shared with WEB, a "Demo token" agent at Read and write, and one pending approval (the agent asks to move WEB-5 to Done) that demo@example.com can decide on the dashboard. Use `php artisan migrate` without `--seed` for an empty install, then register at `/register`: the first person creates the workspace and becomes its Owner.

### Editions

`PM_EDITION` picks how sign-up works:

- **`self_hosted`** (the default): one workspace per install. The first person to register creates it; everyone after needs an invitation from an Owner or Admin. There are no plan limits unless you set them.
- **`cloud`**: anyone can sign up and gets their own workspace, can belong to several and switches between them from the top bar. New workspaces start on the free plan limits (2 billed users, 3 viewers, 1 project, 60 API requests per token per minute and 2,000 per day).

Change a workspace's limits with `pm:entitlements`:

```bash
php artisan pm:entitlements demo --list                 # every limit, its value and where it came from
php artisan pm:entitlements demo --set=projects=5       # override one
php artisan pm:entitlements demo --unset=billed_users   # no limit
```

When a limit is reached, the web app shows a dialog naming it (with an upgrade link if `PM_BILLING_URL` is set), and the API and MCP return 403 with `"error": "plan_limit"`. Everyone in the workspace sees current use at **Settings → Usage**.

### Environment

| Variable | Default | Purpose |
|---|---|---|
| `DB_*` | mysql / `pm_monkey` | Database connection. Tests use `pm_monkey_test` (see `phpunit.xml`). |
| `APP_URL` | `http://localhost` | Base URL used in links and printed endpoints. Set it to where you serve the app. |
| `MAIL_MAILER` | `log` | Invitations are written to `storage/logs/laravel.log`. Set SMTP to really send them. |
| `PM_EDITION` | `self_hosted` | `self_hosted` (one workspace, sign-up by invitation after the first person) or `cloud` (anyone signs up, many workspaces, free plan limits). See [Editions](#editions). |
| `PM_API_RATE_LIMIT` | `120` | Requests per minute per agent (REST and MCP over HTTP), when the workspace has no `api_per_minute` limit. |
| `PM_IDEMPOTENCY_TTL_HOURS` | `24` | How long a response is kept for `Idempotency-Key` replay. |
| `PM_INVITE_RATE_LIMIT` | `30` | Invitation emails per hour per user (web and API). |
| `PM_MCP_TOKEN` | — | Token the stdio MCP server acts as. Usually set in the MCP client's config, not `.env`. |
| `PM_MCP_REDIRECT_DOMAINS` | `localhost,127.0.0.1,claude.ai,claude.com` | Hosts an MCP client may register as its OAuth callback (comma list; `https` unless a scheme is given; `localhost` and `127.0.0.1` also allow `http://localhost:<port>`). A trust boundary (see [MCP server](#mcp-server)): keep only the callbacks you use. Anything else is refused at registration. |
| `PM_MCP_REDIRECT_SCHEMES` | `cursor,vscode` | App schemes (`cursor://…`) allowed as OAuth callbacks. `javascript`, `data`, `file` and `vbscript` are always refused. Empty allows none; keep only the apps you use. |
| `PM_MCP_ALLOWED_ORIGINS` | — | Origins besides `APP_URL` and localhost that may call `/mcp` (comma list; `https` unless a scheme is given; include the port if it isn't the default). Matched exactly; `*` is not supported. See [MCP server](#mcp-server). |
| `PM_AI_PROVIDER` | — | `anthropic`, `openai`, `google` or `openai_compatible` (Ollama, company gateways). Set, it makes **Settings → AI** read-only; empty, Owners and Admins set the provider there and the key is stored encrypted. |
| `PM_AI_MODEL`, `PM_AI_ENDPOINT`, `PM_AI_KEY` | — | Model, endpoint (required for `openai_compatible`; `https://`, or `http://localhost…`) and key for `PM_AI_PROVIDER`. The key is never shown in the app or returned by any API. |
| `PM_LINK_LOCK_TIMEOUT` | `5` | Seconds a change to links or dates waits for another link change in the same workspace before it answers "try again" (409). |
| `PM_SHIFT_LIMIT` | `500` | Most issues one due-date change may shift through `precedes` links. Over it, nothing is shifted (422 when you asked for the shift). |
| `PM_CLONE_LIMIT` | `100` | Most sub-tasks, and separately most links, one clone copies. Over it the clone is refused and nothing is saved. |
| `PM_EXPORT_LIMIT` | `10000` | Most rows one CSV export of issues holds. Over it, the first rows are exported and the page says so. |
| `PM_IMPORT_ROWS`, `PM_IMPORT_KB` | `1000`, `2048` | Most rows, and kilobytes, one CSV import takes (all or nothing). |
| `PM_IMPORT_NEW_LABELS` | `50` | Most new labels one CSV import may create. |
| `PM_ATTACHMENTS_DISK` | `attachments` | Filesystem disk attachments are stored on: private, local (`storage/app/attachments`) by default. See [Attachments](#attachments). |
| `PM_ATTACHMENT_MAX_MB` | `100` | Largest file in MB when the workspace has no `max_file_mb` plan limit (self-hosted). |
| `PM_BULK_LIMIT` | `500` | Most issues one bulk edit (or "all matching") takes. Over it, the page asks to narrow the filters. |
| `PM_BILLING_URL` | — | Upgrade link in the plan-limit dialog, and where Owners' **Billing** link goes. Leave empty on self-hosted. |
| `PM_BILLING_LINK_SECRET` | — | Signs the Billing link's 5-minute token. The link is hidden unless this and `PM_BILLING_URL` are set. The token rides in the URL and its claims are readable: the billing side should accept each nonce once and keep the query string out of its logs. |
| `PM_SYSTEM_EVENTS_URL`, `PM_SYSTEM_EVENTS_SECRET` | — | Where Cloud sends signed system events (members, projects, workspace changes) for Platform management; retried for 24 hours. Delivery is at least once, so the receiver should dedupe by `X-Pm-Event-Id`. Both empty: nothing is recorded. |
| `PM_INTERNAL_API_TOKEN`, `PM_INTERNAL_API_TOKEN_NEXT` | — | Service token(s) for the internal admin API (`/internal/v1`) Platform management calls on Cloud. Empty: the API is off and every path answers 404. `_NEXT` is accepted too, so you can rotate: set the new token as `_NEXT`, switch Platform management to it, then move it to `PM_INTERNAL_API_TOKEN`. |
| `PM_WEBHOOK_FAILURE_LIMIT`, `PM_WEBHOOKS_PER_PROJECT` | `10`, `20` | Failed sends in a row (with nothing delivered for 24 hours) before a webhook turns itself off, and most webhooks one project may have. See [Webhooks](#webhooks). |
| `PM_GITHUB_MAX_KB`, `PM_GITHUB_MAX_LINKS` | `5120`, `200` | Largest GitHub delivery accepted (KB), and most issue links one delivery may write. See [GitHub](#github). |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | — | Google sign-in. Leave empty to hide the button. See below. |
| `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET` | — | GitHub sign-in. Leave empty to hide the button. See below. |

## Google and GitHub sign-in

Both are optional. A provider's button appears only once its client id and secret are set; leave them empty to hide it.

**Google**
1. In the [Google Cloud console](https://console.cloud.google.com/apis/credentials), create an OAuth client ID of type *Web application*.
2. Add `APP_URL/auth/google/callback` (for example `http://localhost:8000/auth/google/callback`) as an authorised redirect URI.
3. Set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` in `.env`.

**GitHub**
1. In GitHub, go to *Settings → Developer settings → OAuth Apps → New OAuth App*.
2. Set the callback URL to `APP_URL/auth/github/callback`.
3. Set `GITHUB_CLIENT_ID` and `GITHUB_CLIENT_SECRET` in `.env`.

How it behaves:
- A provider account links to an existing user only through a **verified** email that matches. For GitHub that means the primary verified email.
- New people follow the usual sign-up rules: on Cloud they get their own workspace; on self-hosted they need an invitation, unless they're the first person to sign up.
- Two-factor authentication still applies after a provider sign-in.
- Workspace Owners and Admins can limit which sign-in methods may enter, under *Workspace settings → Security*.
- Someone who signed up with a provider has no password until they set one with *Forgot your password?*.
- Nobody can unlink their last way to sign in.
- A provider links to an existing account only when that account's email is verified; otherwise sign in with the password, verify the email, then link it from the profile.
- If one of your workspaces doesn't allow the method you signed in with, you can't link a provider or change your email in that session.
- Changing your password signs you out everywhere except the browser you changed it in; resetting it by email signs you out everywhere. Agents' tokens and OAuth connections keep working: revoke the agent to stop those.
- Creating lasting access asks for your password if you last signed in or confirmed more than two hours ago (`AUTH_PASSWORD_TIMEOUT`, in seconds, default `7200`): creating, editing or resuming an agent, a new agent token, connecting an MCP client, the agent policy, custom agent roles, inviting people, changing a workspace or project role, adding people to a group or a group to a project, reactivating someone, webhooks and the AI provider. Pausing, revoking and removing never ask. With no password, confirm through your linked Google or GitHub account.
- Changing your email needs your current password. If you only sign in with Google or GitHub, set one first: sign out and use *Forgot password*. Five wrong passwords in a minute, counted across every form that asks a signed-in person for one, pause those forms until the minute is over.

## Running

```bash
composer run dev          # app server, queue worker, Vite with hot reload, and Reverb when configured
```

Or separately: `php artisan serve` and `npm run dev`.

### Live updates (Reverb)

Boards, backlogs, issue lists, issue pages and the inbox bell update while you look at them: a card someone moves slides to its new place, new comments and reactions appear, and the bell count goes up. Text you are typing is never replaced and a card you are dragging is never moved. Without Reverb, pages check for changes every 30 seconds instead.

To turn it on, set `BROADCAST_CONNECTION=reverb` and give `REVERB_APP_ID`, `REVERB_APP_KEY` and `REVERB_APP_SECRET` random values in `.env` (the `VITE_REVERB_*` lines copy them for the browser; run `npm run build` again after changing them). `composer run dev` then also starts `php artisan reverb:start`. Changes are sent through the queue, so the queue worker must run too.

In production, Reverb and a queue worker each need their own long-running process. Point `REVERB_HOST`, `REVERB_PORT` and `REVERB_SCHEME` at the address browsers reach (usually your domain on 443 over `https`, with your web server proxying WebSocket traffic to Reverb on port 8080). Reverb accepts sockets only from the `APP_URL` host; if the app is served from other hosts too, list them in `REVERB_ALLOWED_ORIGINS` (comma separated, `*.example.com` wildcards). A Supervisor example:

```ini
[program:pm-reverb]
command=php /var/www/pm/artisan reverb:start --host=127.0.0.1 --port=8080
autostart=true
autorestart=true
user=www-data
stdout_logfile=/var/log/pm-reverb.log

[program:pm-queue]
command=php /var/www/pm/artisan queue:work --tries=3
autostart=true
autorestart=true
user=www-data
stdout_logfile=/var/log/pm-queue.log

[program:pm-agent-runs]
command=php /var/www/pm/artisan queue:work agent-runs --queue=agent-runs --tries=1
autostart=true
autorestart=true
user=www-data
stdout_logfile=/var/log/pm-agent-runs.log
```

For production, run `npm run build` and serve `public/` with any PHP host over HTTPS. Then:
- Set `APP_ENV=production` and `APP_DEBUG=false`. With debug on, API and MCP errors include internal details.
- Set `SESSION_SECURE_COOKIE=true`.
- For live updates, run Reverb and a queue worker as their own processes (see Live updates above).
- Configure real SMTP so verification and invitation emails arrive.
- Run the scheduler (`php artisan schedule:work`, or cron with `schedule:run`). It runs `issues:purge`, `workspaces:purge`, `approvals:expire`, `links:reconcile-duplicates`, `notifications:agent-summary`, `system-events:activity`, `system-events:pending` and `support-sessions:end` (see `routes/console.php`).
- On `cloud`, registration is open to anyone. On `self_hosted`, only the first person and invited people can register.
- Leave `PM_INTERNAL_API_TOKEN` and `PM_INTERNAL_API_TOKEN_NEXT` empty unless Platform management calls this install; when set, use long random values (`openssl rand -hex 32`), serve `/internal/v1` over HTTPS only, and never log or commit them.

The app is at <http://localhost:8000>, and the API docs are at <http://localhost:8000/docs/api> (OpenAPI JSON at `/docs/api.json`).

Keyboard shortcuts: **c** creates an issue (board, backlog and list), **/** focuses search, **Esc** closes dialogs. The sun/moon button toggles light, dark and system themes.

### Deleting workspaces

An Owner can delete a workspace at **Settings → General**. It locks at once and goes for good after 7 days, when `workspaces:purge` runs; until then an Owner can restore it from the locked page.

### Deleted issues

Deleting an issue or comment (web, API or MCP) is a soft delete: it disappears everywhere but can be restored from the web app. `php artisan issues:purge` removes anything deleted more than 30 days ago; it is scheduled daily, so run the scheduler in production (`php artisan schedule:work`, or cron with `schedule:run`). The scheduler also runs `links:reconcile-duplicates` daily, which adds the `duplicates` link to a Close as Duplicate whose link failed to save.

## Admin extras

All of these are web only and for people (agents get no settings tools). Owners and Admins of a workspace manage groups, categories and deactivation; the project actions need the project role named.

- **Groups:** **Settings → Groups** (Owners and Admins) makes a group with a name and a handle (`@qa`) and adds workspace members. A project Admin adds a group to a project under project settings → Members with one role; each person keeps the highest of their direct role and their groups' roles. `@qa` in a comment or description tells each person in the group who can see the issue (once), and an issue's **Team** can be a group. Adding someone through a group can need a seat on a limited plan.
- **Archiving:** a project Admin or Owner archives a project from project settings. It becomes read-only for everyone, drops out of lists, pickers, My issues and Search unless you filter for it, and stops counting toward the plan's project limit. Restore it from the same place (needs a free project slot). Joining an archived project stays allowed so an Owner can restore it.
- **Templates:** **New project** offers Scrum, Kanban and Bug tracking cards, or **Copy setup from** an existing project (columns, statuses, labels, agent instructions and Mode C; no issues, members or sprints).
- **Categories:** **Settings → Projects** (Owners and Admins) names and orders categories and assigns each project to one; the sidebar groups projects by category and the filter bar has a category field.
- **CSV import:** **Import CSV** on a project's Issues page (Members and Admins, not on archived projects). Upload a UTF-8 CSV (comma, semicolon or tab separated; up to `PM_IMPORT_KB` and `PM_IMPORT_ROWS` rows), map columns (built-in fields and custom fields), check the preview of every row, then import. It is all or nothing: any row error is listed with its row number as your spreadsheet shows it (the header is row 1) and nothing is saved. Unknown labels are created (up to `PM_IMPORT_NEW_LABELS`); that is the only place they are. The pending upload is kept in the cache for 30 minutes, per person and project.
- **Project export:** project settings → **Export project** (project Admins and workspace Owners and Admins) downloads a zip (`export.json` plus the issues' attachment files under `files/`; see [Attachments](#attachments)) with columns, statuses, labels, custom field definitions, groups, members, sprints and every issue (with all its custom field values) with its comments, links, watchers and history. It works on every plan, in a suspended workspace and for archived projects. Deleted issues and comments, and anything you couldn't see, are left out. It is read as the export starts, not a snapshot, so changes made while it streams may or may not be in it (`exported_at` says when it started). 10 a minute per person.
- **Deactivation and offboarding:** **Settings → Members → Deactivate** blocks a person's access without removing them: their sessions, tokens and agents are revoked, their group roles stop applying and they can't be assigned new issues, but their history stays. Deactivating the last Owner is refused (make someone else an Owner first); deactivating a project's only Admin asks you to pick a new Admin for each such project. **Reassign issues** moves their open issues to someone else in one batch (one Undo). Reactivate needs a free seat; Remove still works for a deactivated person.

## Tests and lint

```bash
php artisan test          # Pest: Feature + Integration suites (MySQL test DB)
vendor/bin/pint           # PHP code style
npm run build             # TypeScript check + production build
```

`tests/Integration` spawns the real stdio MCP server, so it uses `DatabaseTruncation` instead of transactions.

## Statuses, resolutions and edit conflicts

- **Statuses** belong to the workspace and every project's columns map to them. Workspace Owners and Admins rename, recolour, merge and delete statuses at **Settings → Statuses**; a status's category can't change. Project Admins attach or create statuses in a column from the project's settings, and anyone who can edit an issue changes its status from the menu on the issue page.
- **Resolution:** an issue in a Done-category status has a resolution: Done, Won't do, Duplicate (with the original's key) or Cannot reproduce. Moving into Done sets it (Done unless you pick another) and moving out clears it. Only Done counts as completed work in sprint progress.
- **Edit conflicts:** issues and comments carry a `version`. A save based on an old version is refused with the changes made meanwhile; on the web you can reload or save yours over theirs. REST and MCP edits must send the `version` they read (see REST API).
- **History:** status changes, sprint scope changes and estimate changes are recorded with who made them (and the agent and `via`, when there was one).

## Links, dates, cloning and Focus

- **Links:** link two issues from the issue's links section, the REST API or MCP. Types: blocks, precedes, relates to, duplicates and clones (reverse names such as "is blocked by" work too). Links can cross projects in the workspace, and blocks and precedes can't form a loop. An issue shows a **Blocked** badge (lists, board, My issues) while an issue that blocks it, and that you can see, isn't done. Closing an issue as Duplicate links it to its original.
- **Warning before starting:** moving a blocked issue into an In Progress status, or one that follows an unresolved issue, asks you to confirm first (web dialog; REST and MCP need `confirm: true`).
- **Visibility:** links are shown only for issues you can access. A hidden issue is never listed, counted or hinted at, including in warnings, activity and the Blocked badge.
- **Start dates and shifting:** issues have an optional start date (not after the due date). When a due date moves later, issues it `precedes` that would now start too early can move by the same gap, keeping their duration. Only issues you can edit move, resolved ones never do, and each moved issue gets its own history entry. **Profile → When a due date moves later** sets ask every time (the default: the date is saved and you choose in a dialog), always, or never. Shifting more than `PM_SHIFT_LIMIT` issues is refused. Undoing a due date doesn't undo the shifts.
- **Cloning:** **More actions → Clone** (REST `POST /api/v1/issues/{key}/clone`, MCP `clone_issue`) copies title, description, type, labels and story points into a new unassigned To Do issue with no sprint or dates and no parent (a Sub-task cloned alone keeps its parent, as it needs one), linked "clones" the original. Optionally copy its sub-tasks and its blocks, precedes and relates to links (only to issues you can see), or its attachments (the `attachments` option; files are copied, so the clone's storage grows). Comments and history aren't copied, and each option stops at `PM_CLONE_LIMIT`.
- **Focus:** the dashboard's My issues groups your open issues by what needs you: Waiting on you (approvals), Blocking others, Urgent or overdue, Due in the next 3 days, In progress, To do. Switch to grouping by status, priority, project or sprint from the same menu; the choice is remembered. Grouping applies to the issues loaded, so very long lists can be cut off.

## Attachments

Files go on a private disk, never a public URL. Every download is a signed link (10 minutes) that is also checked against the person's access when it is opened; REST and MCP check the token the same way. The file type is read from the bytes, so only images, MP4/WebM video and PDFs show inline; everything else (SVG, HTML, unknown) downloads. JPEG, PNG and WebP are re-encoded, which removes EXIF and location data; HEIC, TIFF, AVIF, animated WebP and images over 50 megapixels are refused with the fix in the message.

- **Disk:** `PM_ATTACHMENTS_DISK` (default `attachments`, local, `storage/app/attachments`). Back this folder up with the database. Files are stored as `{workspace}/{project}/{uuid}`; the name you see is only a label.
- **S3:** not included. For S3 or compatible storage, run `composer require league/flysystem-aws-s3-v3`, add an S3 disk to `config/filesystems.php` with `'throw' => true`, and set `PM_ATTACHMENTS_DISK` to it. It is untested, and video seeking (Range requests) works only on the local disk.
- **Size:** `PM_ATTACHMENT_MAX_MB` (default 100) is the largest file when the plan has no limit; Cloud plans use `max_file_mb` and `storage_mb`. Storage counts every file until it is purged, including deleted ones.
- **PHP limits:** set `upload_max_filesize` to at least the largest file in MB plus 1, `post_max_size` to at least 1.4 times that (MCP uploads are base64), and `memory_limit` to at least 256M. nginx and Apache have their own body limits (`client_max_body_size`).
- **Purge:** deleting an attachment is soft (Undo for a few seconds, restorable). `php artisan issues:purge` (daily) removes attachments deleted over 30 days ago and those of purged issues; deleting a project or purging a workspace removes its files.
- **Storage report:** `php artisan storage:report` runs hourly and sends `storage.changed` when a workspace's storage MB changed (only when system events are set up). Run the scheduler, as for `issues:purge`.
- **Use:** upload on the issue page; reference a file in Markdown as `![name](attachment:12)` or `[name](attachment:12)`. Only that issue's own attachments render; other images in Markdown show as plain links. Agents use REST `POST /api/v1/issues/{key}/attachments` and `GET /api/v1/attachments/{id}`, or the MCP tools `attach_file` and `get_attachment` (see AGENTS.md).

## Search, filters and export

- **Filter bar:** the board, a project's issue list and Search share one filter bar. Each chip is a field with one or more values (any of them), and separate chips must all match. Fields include project, type, status, category, resolution, priority, label, assignee (`me`, unassigned), reporter, watcher, mentioned, created/updated/resolved/due/start dates (exact or relative, e.g. last 7 days), overdue, sprint (current, open, backlog or a name), parent, epic, estimate, blocked, linked to, has attachments, and changed by an agent or via a channel. The filter lives in the URL, so a filtered view can be bookmarked or shared. Each field offers at most 200 choices.
- **Text search:** the search box matches issue titles, descriptions and live comments (words match as prefixes; an issue key such as `WEB-12` finds that issue). Without a chosen sort, the best matches come first. Search uses MySQL full-text indexes, which follow the server's stopword and token-size settings; after changing those, rebuild the indexes and restart workers.
- **Agents:** REST `GET /api/v1/issues` and MCP `search_issues` / `get_board` take the same filter (MCP as a `filter` object) and return the filter they used. See AGENTS.md.
- **CSV export:** **Export CSV** on the project list and Search downloads the current results and the list's columns, up to `PM_EXPORT_LIMIT` rows (the page says when it was cut), 10 exports a minute per person. Cells that start like a spreadsheet formula get a leading `'` so they open as text. Open exports read-only: re-saving one as CSV in Excel can drop that protection.
- **Saved filters:** **Save view** on the filter bar keeps the current filter under a name, private or shared with a project (sharing needs Member or Admin there; a shared filter always runs inside its project, and each person sees only the issues they may). Star up to 20 to list them in the sidebar. The plan limits how many filters each person owns. Agents run them with `list_saved_filters` / `run_saved_filter` (REST `GET /api/v1/saved-filters`); only people make or edit them.
- **Bulk edit:** select rows on the project list or Search (or "all N matching", up to `PM_BULK_LIMIT`, default 500) to change assignee, status, priority, labels, sprint or estimate, or delete. A preview lists what will change, what is already set and what will be skipped and why (issues you can't edit are skipped, issues you can't see are never counted); then one Undo reverts the batch, skipping any issue changed since. Web only; agents use `bulk_update_issues`.
- **Plain-English search:** with an AI provider set (Settings → AI), Search has a box where you describe what you want ("my open bugs due this week"). The model proposes filter chips you can adjust before **Apply**; nothing runs until you apply, and values it made up are dropped and listed. What is sent to the provider: your text and the filter choices you can see (field names, statuses, labels, open sprints, project keys and people's display names, never emails), marked as untrusted data. No issue titles, descriptions or comments are sent. Each search counts toward the workspace's monthly token cap (shown as search tokens in Settings → AI), including calls that time out; 10 searches a minute per person.

## Watching, inbox, mentions and reactions

- **Watching:** the **Watch** button on an issue shows the watcher count. You watch what you create, are assigned or comment on (turn this off under *Profile*); project Admins can add or remove other members. The issue list has a *Watching* filter, and the dashboard lists what you watch. REST `POST`/`DELETE /api/v1/issues/{key}/watchers`, MCP `watch_issue` / `unwatch_issue`; an agent watching counts as its owner watching.
- **Inbox:** **Inbox** in the sidebar (with an unread badge) lists changes to issues you watch: comments, status and assignee changes, resolve and reopen. You are never notified of your own changes, quick changes by one person join one item (`PM_NOTIFICATION_BATCH_MINUTES`, default 5), and an agent's changes reach its owner as one daily summary (`notifications:agent-summary`, 00:10 server time). Approval requests from your agents arrive at once. Opening an item marks it read. Agents read the same stream with `get_updates` (`GET /api/v1/me/updates`).
- **Mentions:** write `@` and a member's email in a comment or description (`@sam@example.com`; the editor suggests members). They are told at once and start watching. A non-member is saved as plain text and the author is warned (Admins get an invite prompt); agents can't be mentioned, and an agent may send `PM_AGENT_MENTION_LIMIT` mentions an hour. Mentions inside code or links count for nothing. An assigned issue where you were mentioned and haven't answered shows under *Waiting on you*. Issue keys in text (`WEB-12`) link, with a hover card, only for readers who can see that issue.
- **Reactions:** react to a comment with one of 👍 ✅ 👀 🎉 ❤️ 😄 (REST `POST`/`DELETE /api/v1/comments/{id}/reactions`, MCP `add_reaction` / `remove_reaction`). They don't notify anyone.

## Internal admin API, suspension and system events

For Platform management on Cloud; self-hosted installs leave all of it off.

- **Internal admin API** (`/internal/v1`, bearer `PM_INTERNAL_API_TOKEN` or `_NEXT`): list and show workspaces, usage, plan entitlements and overrides, suspend/unsuspend, archive/restore and support sessions. Writes need an `Idempotency-Key`. Schemas are in `docs/contract/admin-api/`.
- **Suspended and archived workspaces** are read-only on web, REST and MCP (403 `workspace_suspended` / `workspace_archived`); scheduled upkeep keeps running. An Owner can restore an archived workspace.
- **Support sessions:** staff open a read-only, time-boxed (1-60 minutes) session through a single-use link; they never write, and a banner shows while one is open. `support-sessions:end` runs every minute.
- **System events:** members, projects and workspace changes are recorded in an outbox and POSTed, signed, to `PM_SYSTEM_EVENTS_URL` (see the env table; schemas in `docs/contract/events/`). `system-events:activity` runs daily at 00:20 and `system-events:pending` every 10 minutes to queue events that were never attempted (a failed delivery retries on its own, with backoff, for 24 hours). Delivery runs on the queue, so system events need a running queue worker.
- **Billing link:** with `PM_BILLING_URL` and `PM_BILLING_LINK_SECRET` set, Owners get a **Billing** link that redirects with a signed 5-minute token (`docs/contract/billing-token.json`). Banners tell Owners about a trial ending, a past-due or canceling plan, and everyone about going over a limit.

## Versions and releases

A version is a release of a project (`1.0`, `2024.3`). Create them under **Versions** in the project's navigation, or with REST/MCP. Names are unique in a project, up to 60 characters, with no comma or slash.

- **On issues:** each issue has **Fix versions** (where it ships) and **Affects versions** (where the bug was seen). You can set them on the issue page, in bulk edit, in CSV import, and with `fix_versions` / `affects_versions` over REST and MCP. Archived versions can't be added to an issue, only removed.
- **Filters:** `fix_version` and `affects_version` work on the board, lists, Search, saved filters, webhooks and plain-English search. `none` means no version; `unreleased` means any unreleased one.
- **Status:** Unreleased, Released or Archived. Editing never sets Released: use **Release**.
- **Release:** the release page shows progress, counts and warnings (open, blocked, open pull requests; they never block). You pick where open issues move (another unreleased version, or nowhere), then confirm. Done issues are untouched. A released version can be set back to Unreleased by editing it (REST/MCP `update_version`).
- **Release notes:** on a version's page, **Draft with AI** writes notes from the version's Done issues, you edit them, then **Publish**. Drafting needs an AI provider (Settings -> AI) and Mode C turned on for the workspace and the project; it counts toward the monthly token cap. Without these you can still write and publish notes by hand. Nothing is stored until you publish. Agents get the Done issues as source material (`draft_release_notes`) and don't write the notes.
- **Webhook and export:** the `version.released` event fires on release; the project export lists every version.

## Planning and reporting

- **Units:** each project counts in **story points** (whole numbers, 0 to 1000) or **hours** (halves: 2 or 2.5, up to 999.5), set at Settings → Planning by project Admins. Each issue keeps both values. Switching converts and deletes nothing: totals, rollups and reports read the current unit, so issues without a value in it show as unestimated, and the points come back if you switch back. A sprint estimated in points reads as unestimated in hours. `estimate` is the input and output field in the project's unit (`estimate_unit` says which); `story_points` and `estimate_hours` still work.
- **Sprints on/off:** off hides Backlog and Sprints and the sprint field, and refuses sprint create and start over REST and MCP. It can't be turned off while a sprint is active ("Complete Sprint 14 first."). Planned sprints and every issue's sprint are kept, so turning it back on shows them again.
- **WIP limits:** project Admins set a limit on a column from its menu. Moving an issue into a column at its limit warns and never blocks: the web asks you to confirm, REST, MCP and agent runs save the change and return a `wip_limit` warning. Undo and approvals don't ask. The header reads "4 / 3" when over.
- **Done clearing:** the board hides Done issues that finished before the cutoff, and the column says "N cleared" with a link to the list. With sprints on the cutoff is the end of the latest completed sprint (none completed: nothing is hidden); with sprints off it is the project's "clear Done after" days (default 14). Nothing is changed: search, lists, reports, the timeline and exports still show them (the `cleared` filter finds them).
- **Board view:** swimlanes by assignee, epic or priority and a density choice are your own preference. Column totals show the estimate in the unit and the issue count; a column over 20 cards shows 20 and "Show N more".
- **Reports:** Reports in the project's navigation: burndown, sprint report, velocity, burnup, cumulative flow and cycle time (sprint reports are hidden when sprints are off). Each takes a date range, an assignee, type, priority or label filter, and counts the estimate or the number of issues. Each has a Table view, a CSV download and a PNG image. They show only issues you can see.
- **How the numbers are counted** (all from the recorded history, days are UTC days):
  - *Completed* means the issue's resolution is Done. Won't do, Duplicate and Cannot reproduce are closed but never counted as completed work.
  - *Reopened issues* stop being completed the moment they are reopened, and count again when they are completed again.
  - *Unestimated issues* count 0 in sums, are counted in `unestimated`, and the report says how many. The estimate used is the one the issue had at that moment, so a re-estimate mid-sprint shows on its own day.
  - *Issues moved out at completion*: when a sprint completes, its unfinished issues move to the backlog or the next sprint at that same instant. The sprint report still lists them as not completed.
  - *Cycle time* runs from the first time an issue entered an In Progress status to its final completion. An issue completed without ever being In Progress is left out of the average and median (they are listed as skipped); outliers are above the 85th percentile.
  - *Velocity* covers the last 8 completed sprints: committed is the scope at the start, completed is what finished of it.
  - *Old issues* from before history was recorded are treated as in their first known status from creation, and the report says how many were approximated.
- **Burnup scope history starts at the deploy date.** Nothing recorded when an issue joined or left a version or an epic before then, so before the first recorded change an issue counts as in scope from its creation if it is a member today. The chart says "Scope before <date> is approximate" and `meta.approximate_before` carries the date. From then on joins and leaves are exact.
- **History window:** the Free plan keeps 90 days. Reports, dashboard widgets, report CSV, `get_report`, `get_dashboard` and activity lists show only that window and say `history_limited: true`; project export and the audit log are not limited.
- **Timeline:** the project's Initiatives and Epics as bars on a time axis (weeks, months or quarters), with progress, dependency arrows and release markers. Drag or resize a bar to change its dates (the date-shift warning and Undo work as on the issue page). An epic with no dates of its own shows the span of its children's dates and can't be dragged until you give it its own.
- **Dashboards:** `/dashboard` is your default dashboard (made the first time you open it); more are under the dashboard menu. Widgets: saved filter, assigned to me, watching, my mentions, sprint progress, burndown, velocity, cumulative flow, cycle time, breakdown, created vs resolved, version progress, pending approvals and recent activity, each with a Table view for charts. Drag and resize on a three-column grid; at most 20 widgets. A dashboard can be shared with a project (Members and Admins share; the owner and that project's Admins edit it; anyone can copy it). Everyone sees widgets computed for them, so a widget about a project you can't see shows no data. The Free plan has one dashboard per person. Dashboards are web only for people; agents read them with `get_dashboard`.

## Custom fields

A workspace has one field library; issue types choose which fields they use. Settings → Fields (Owners and Admins, and project Admins for fields their projects use) manages the library; Settings → Issue types sets each type's fields.

- **Types:** short text, long text (Markdown), number (up to 15 digits, 4 decimals), date, select, multi-select (up to 20), user (an active member of the issue's project, never an agent), checkbox and URL (`http`/`https` only). A field's type never changes; make a new field instead. Its key comes from its name and never changes (agents and saved filters use it); the name can be renamed.
- **Catalog:** 18 predefined fields (Severity, Environment, Acceptance criteria, Business value, Reviewer and more) exist in every workspace and are off until a type uses them. Built-in Bug starts with Severity and Environment, Story with Acceptance criteria. The catalog has no "Team" field: the built-in **Team** (an issue's group) is it. Catalog fields can be renamed, archived and restored, never deleted. **Add Spike** and **Add Incident** on the Issue types page add those types with catalog fields.
- **Limits:** Free uses the catalog only, up to 3 catalog fields on types. Paid plans allow 25 own fields per workspace in every edition (`pm.custom_fields_cap`; archived fields don't count). Archived own fields keep their row, so creating one more is also refused once own fields including archived ones reach 100 (`pm.custom_fields_total_cap`); the message names archived fields you can delete. After a downgrade nothing is switched off; adding is refused with an upgrade prompt. Names are unique per workspace in any case, and a near-duplicate ("Severiti") asks before it is added.
- **On a type:** each type lists its fields in order, marks some **required on create**, gives defaults, shows up to 3 on board cards and has a description template (the create form fills it in). Required is checked when an issue is created only (web, REST, MCP, bulk, CSV import, clones and change sets); an edit may clear a field. "Required before a status" arrives with workflows. Taking a field off a type keeps its values (they come back if you add it again).
- **Input and output:** REST, MCP, bulk, import and change sets all take `custom_fields: {"severity": "S1", "browser_device": ["Chrome"], "reviewer": "sam@example.com", "approved": true, "business_value": 8}` (a key or a name, any case; only the keys you send change; `null` clears). Issues return `custom_fields` with the type's fields that have a value. Errors name the field and list the valid options. `describe_issue_type` returns a type's fields as a JSON Schema.
- **Changing an issue's type** removes the values of fields the new type lacks; the page asks first (REST and MCP need `confirm: true`), and Undo brings them back.
- **Find and show:** a `custom_fields` filter and `sort=field.<key>` work on lists, the board, Search, saved filters, bulk "all matching", REST and MCP (select, multi-select, user, date, number and checkbox fields; not text or URL). Lists and Search have a **Columns** menu (up to 8 fields) and the CSV export carries them. Bulk edit sets or clears one field.
- **CSV import:** the mapping page lists every live field after the built-in ones and suggests a column by header name. Multi-select cells split on `,` (an option name may contain `;`); a checkbox cell is Yes/True/1 or No/False/0 (No stays off even when the type ticks it by default); an empty cell takes the type's default. A row fails, with its row number, when its type lacks a mapped value, an option doesn't exist or a required field is empty. Imports never create fields or options.
- **Project export** has a top-level `custom_fields` (every definition, archived too) and, per issue, every value it holds (archived and hidden ones too; people by email, including people who have since left, as the assignee prints name and email).
- **Agent runs:** the run sees the issue's type schema and values; `propose_fields` takes `custom_fields` (one change per field in the panel); a proposed child issue still needs its type's required fields.
- **Demo seed:** an own field **Customer tier** (Free, Pro, Enterprise) and Bug's Severity (required), Environment and Customer tier, with values on every demo bug.

## Webhooks

A project's Admins (people, not agents) add webhooks under **Project settings → Webhooks**: a URL, the events to send, and an optional filter (the same filter bar as the board, or a copy of a saved filter; no `me`). Each send is a signed `POST` of JSON; the secret is shown once when you create or rotate it.

- **Events:** `issue.created`, `issue.updated`, `issue.moved`, `issue.resolved`, `issue.reopened`, `issue.deleted`, `issue.restored`, `comment.added`, `comment.edited`, `comment.deleted`, `link.added`, `link.removed`, `attachment.added`, `sprint.started`, `sprint.completed`, `version.released`. The body has `id`, `event`, `occurred_at`, `workspace`, `project`, `issue`, `comment`, `sprint`, `version`, `changes` and `actor`. `changes` holds each changed field's `from` and `to`; `comment.edited` sends `changes.body`, so the old text of an edited comment goes to the receiver too (`comment.deleted` never sends the body). `version.released` carries the version's name, description, status, dates, issue counts (total, resolved, open) and `open_issues_moved_to`, never issue keys. People appear by name only, never by email, and only the webhook's own project's issue keys are named.
- **Headers:** `X-Pm-Event`, `X-Pm-Delivery` (a stable id per delivery, so dedupe on it: a retry repeats it, while **Resend** makes a new delivery with a new `X-Pm-Delivery` and the same payload `id`), `X-Pm-Timestamp` (Unix seconds) and `X-Pm-Signature: sha256=<hex>`, the HMAC-SHA256 of `{timestamp}.{raw body}` with the secret. Verify the raw bytes before parsing, compare in constant time and reject a timestamp more than 5 minutes old.
- **Delivery:** only a `2xx` counts; redirects are not followed and the response body is not read. A failure is retried after 1, 5, 15 and 60 minutes, then hourly, for 24 hours, then marked failed. The delivery log (30 days) shows each attempt's status and lets you **Resend**. After `PM_WEBHOOK_FAILURE_LIMIT` failures in a row with nothing delivered for 24 hours, the webhook turns itself off and project Admins get an inbox notice. A webhook that is off, or paused because the plan no longer includes webhooks, sends nothing.
- **URL:** `https://` only, to a public address (private, loopback, link-local, reserved, shared and cloud-metadata addresses are refused when you save and again on every send). `http://localhost` is accepted only with `APP_ENV=local`.
- **Queue:** deliveries run on the queue, so a worker (`php artisan queue:work`) and the scheduler (`php artisan schedule:run` every minute: it re-queues deliveries no job picked up and purges the log) must be running.

```php
$body = file_get_contents('php://input');
$ts = $_SERVER['HTTP_X_PM_TIMESTAMP'] ?? '';
$sig = $_SERVER['HTTP_X_PM_SIGNATURE'] ?? '';
$ok = ctype_digit($ts) && abs(time() - (int) $ts) <= 300
    && hash_equals('sha256='.hash_hmac('sha256', "{$ts}.{$body}", $secret), $sig);
if (! $ok) { http_response_code(401); exit; }
```

```js
// Express: app.post('/hooks/pm', express.raw({ type: 'application/json' }), handler)
const crypto = require('node:crypto');
function verify(req, secret) {
  const ts = req.get('X-Pm-Timestamp') ?? '';
  const sig = Buffer.from(req.get('X-Pm-Signature') ?? '');
  if (!/^\d+$/.test(ts) || Math.abs(Date.now() / 1000 - Number(ts)) > 300) return false;
  const want = Buffer.from('sha256=' + crypto.createHmac('sha256', secret).update(`${ts}.`).update(req.body).digest('hex'));
  return sig.length === want.length && crypto.timingSafeEqual(sig, want);
}
```

## GitHub

Connect a repository to a project under **Project settings → GitHub** (project Admins; needs a plan with the GitHub integration). Branches, commits and pull requests that name the project's issue keys then show on the issue under **Development**, a pull request badge appears on cards and rows, and agents see them in `get_issue` (`dev_links`). github.com only; GitHub Enterprise Server is not supported.

1. In GitHub, create a **fine-grained personal access token** limited to that one repository with **Read-only access to Metadata** and nothing else (no Contents, Pull requests or Checks). PmOps uses it only when you connect or update the token, to check that the repository exists and the token can read it. Everything else arrives by webhook.
2. In PmOps, enter `owner/name` and the token. PmOps shows a **Payload URL** and a **Secret** once.
3. In the repository's **Settings → Webhooks → Add webhook**, paste the URL, set content type `application/json`, paste the secret, choose **Let me select individual events** and tick: Pushes, Pull requests, Branch or tag creation, Branch or tag deletion, Check suites, Check runs, Statuses. Save. The URL must be reachable from GitHub (a public address).

How it links: an issue key (`WEB-12`) in a branch name (any case, at a word edge: `feature/web-12-login`), or in a commit message, pull request title or description (uppercase), links that item to the project's own issue. Another project's keys are ignored, and one delivery writes at most `PM_GITHUB_MAX_LINKS` links. A pull request opened, merged or closed adds an entry to the issue's activity. Disconnecting keeps the existing links and stops new ones.

Check status comes from GitHub's `check_run` and `status` events (check suites are ignored), so it has limits:
- A pull request opened after its checks finished shows no status until the next check event.
- A missed or failed delivery leaves the status stale until the next one (GitHub's **Recent deliveries** can redeliver).
- A `stale` check counts as failing; a pull request keeps at most 100 checks.
- A check run is keyed by its app and name (`run:{app}:{name}`), so same-named jobs in different workflows merge into one entry and the latest result wins; a passing one can hide a failing one.

Each delivery is checked against the secret before anything is read, and a delivery id is processed once (a duplicate that arrives while the first is still being processed gets `409`, and GitHub's redelivery then succeeds). Deliveries over `PM_GITHUB_MAX_KB` are refused, and a connection accepts at most 600 deliveries a minute (GitHub doesn't retry a refused one).

## Agents

Create an agent at **sidebar → Agents** (`/demo/settings/agents`, under your workspace's address). Each agent has one token:

- **One workspace:** an agent belongs to the workspace it was made in and only sees that workspace. Make one per workspace if you need several.
- **Level:** Read, Read and write, or Read, write and delete. An agent never does more than you can (a Viewer's agent is read only). Only the Delete level can delete anything, including comments, labels, sprints and projects, and project settings, members and columns are people-only.
- **Existing tokens:** tokens made before agents existed became agents at their old level. A migrated write token lost delete until its owner picks "Read, write and delete" on the agent's edit page.
- **All my projects** or a chosen subset. A scoped agent can't see or create anything outside its projects.
- **Expiry:** 30 days, 90 days (the default), 1 year or never. Expired tokens stop working on REST and both MCP transports.
- The token is shown once. The page lists each agent's level, projects, status, **last used** time and expiry, and lets you **edit**, **pause**, **resume**, make a **new token** or **revoke** it. Workspace Owners and Admins also see everyone's agents and can pause, resume or revoke them.
- Owners and Admins can turn agents off for the whole workspace in Settings → Security; every agent call then gets `403 agents_disabled`.

### Approvals

An agent's move into a Done-category status doesn't happen at once. It opens an approval request and the agent is told `pending_approval` (REST 202). The agent's owner, or an Admin of the project who could make the move, decides on the dashboard under **Pending approvals** or in the **AI box** on the issue. If the issue changed since the request, approving needs a second confirm. A request goes stale if the issue is deleted, the status is no longer in the project, or the agent is revoked, and expires after 7 days. Agents learn the outcome with `get_updates`.

### Settings → AI

Workspace Owners and Admins set the AI provider (Anthropic, OpenAI, Google, or an OpenAI-compatible endpoint such as Ollama or a company gateway), model, key and a monthly token cap at **Settings → AI**. The key is stored encrypted and is never shown or returned. Changing the provider or endpoint needs a new key. Mode C sends issue content to the chosen provider; there is a workspace switch here and one per project.

To configure it on the server instead, set `PM_AI_PROVIDER`, `PM_AI_MODEL`, `PM_AI_KEY` and, for `openai_compatible`, `PM_AI_ENDPOINT`. The page is then read-only ("Configured by your server"); only the token cap stays editable. If the variables are incomplete or unusable (no key, no endpoint, a refused endpoint), they are ignored and the page says so, naming the variables and never their values. Endpoints must be `https://` (or `http://localhost`) and may not point at private or reserved addresses. The same check runs on every request to the provider: the host's DNS answers must all be public (private, loopback, link-local, carrier-grade NAT, multicast, cloud metadata and other reserved ranges, IPv4 or IPv6, are refused), the request connects to the address that was checked, and redirects aren't followed.

### Agent runs (Mode C)

With a provider set and Mode C on (workspace switch in Settings → AI, one per project), people can ask one of their own agents to work on an issue: **Ask agent** in the AI box, or on selected rows of the Search/list page (up to 25). Pick a role (built-in Triage, Writer, Planner, Summariser, or a custom one) or type an instruction. Runs are started in the web app only; tokens can't start them.

- **Own queue worker required.** Runs wait on a model for minutes, so they use their own queue (`agent-runs`) and never hold up live updates and mail. In production run the second worker above (one more per extra concurrent run); `composer run dev` starts it. Without it runs stay queued.
- **Propose only.** A run reads issues and proposes field changes, child issues and links, plus a final comment. Nothing changes until its starter applies the proposals in the panel (all, or one by one), unless the role is switched to apply directly. A move to Done is never part of a run. Conflicts with edits made since are shown per field.
- **Limits** (Settings → AI, Owners and Admins): steps (default 15), tokens per run (50,000) and seconds (180; fixed when the run is queued). The plan's runs per day and the monthly token cap (soft: runs and searches already in flight may pass it) apply too. Each call to the provider asks for at most 4,096 output tokens; a call that times out is counted at that limit. Settings → AI shows usage; the Agents page shows tokens per agent.
- **Roles:** Owners and Admins add custom roles at Settings → Agents → Roles (instructions and a set of the five run tools).
- **What goes to the provider:** the role's instructions, the project's agent instructions, your typed instruction, and the issue the agent can see: its fields (custom fields too, with its type's field schema), parent, children, visible links and its last 20 comments, plus whatever the agent reads or searches with its tools. Issue text is marked as untrusted data in the prompt. Only issues the agent's own project scope allows are read. No keys or other workspace data are sent.
- **Privacy:** only the person who started a run sees its steps and instruction. After 30 days steps and the instruction are deleted and unapplied proposals are cleared (marked discarded); who, when, issue and tokens stay. Runs skip projects with Mode C off.
- **Demo seed:** the demo workspace has one finished Triage run on WEB-19 with a proposed change. It has no provider (the seed adds none), so "Ask agent" stays hidden until you set one in Settings → AI.

Every REST and MCP call uses the token as `Authorization: Bearer <token>`.

### Untrusted text

Agent instructions, issue descriptions and comments are untrusted input to agents. The server enforces access whatever any text says, in this order: your role in the project, then the agent's level, then its project list. Project settings, members and columns are people-only, a move to Done needs a person's approval, and deletes need the Delete level. Every agent action is recorded with the agent's label and `via`.

Residual risk: an agent with legitimate access to several projects can be talked into copying data between them. Scope each agent to the projects it needs.

## REST API

The base URL is `/api/v1`, documented at `/docs/api`. Highlights:

- Issues are addressed by key everywhere: `GET /api/v1/issues/WEB-12`.
- Fields take names, not ids: `status` is a status name (or a column name when that column has one status), `assignee` an email, `labels` label names, `epic`/`parent` issue keys, `sprint` a sprint name. Wrong values return 422 with the valid options listed.
- Destructive calls need `"confirm": true`: deleting a project or issue, and completing a sprint.
- **Issue types (breaking change in step 9):** `type` in issue output is now the type's name (`"Task"`, `"Sub-task"`), not a lowercase key; input still takes the built-in key (`task`) or a name, in any case, and the `type` filter does too. A sub-task is its own type (Sub-task): setting `parent` on a Task needs `type: "Sub-task"` too (left out on create, it's picked for you). Scripts that compare `type` to `"task"` must compare names or lower-case them. Owners and Admins manage types in Settings → Issue types (web only); an unused built-in type can be deleted and is not re-seeded.
- **Child order (breaking change in step 9):** a single issue's `children`, `subtasks` and `epic_issues` are now ordered by project, then rank (board order), not by issue number. They list at most 100 children; `children_truncated` (new) is true when more exist, and `GET /api/v1/issues/{key}/tree` reads the whole branch.
- **Hierarchy (step 9):** every issue has one `parent` (an issue key), exactly one level up: Initiative (2) > Epic (1) > Story, Task, Bug (0) > Sub-task (−1). A Sub-task needs a parent; the others may have none; a parent in another project must be an Initiative. `get_issue_tree` / `GET /api/v1/issues/{key}/tree` reads a whole branch. Parents show a rollup of their visible children (done count, points, due dates).
- **Old names (aliases):** `epic` as input is `parent` for an Epic key (not together with `parent`), the `epic` filter matches an Epic's children and their sub-tasks (`parent` only the direct children), and `epic`, `subtasks` and `epic_issues` in output still appear (the nearest Epic and the child list). They stay until retired.
- **Upgrading to step 9:** the migrations run large UPDATEs over `issues` (types, then parents) and the last one drops `issues.epic_id` and `issues.type` (`down()` re-adds and refills them; an Initiative parent is lost on the way down, and a sub-task's old `epic_id` is not restored). On a big install, take a database backup first and run it in a quiet period.
- **Idempotency:** send `Idempotency-Key: <uuid>` on any POST. A retry with the same key and body returns the original response (header `Idempotent-Replayed: true`). The same key with a different body gets 422.
- **Bulk:** `POST /api/v1/projects/WEB/issues/bulk` and `PATCH /api/v1/issues/bulk`, up to 50 items, all or nothing.
- **Edit conflicts (breaking change in step 1):** every issue and comment edit (`PATCH /issues/{key}`, each item of `PATCH /issues/bulk`, `PATCH /comments/{id}`, MCP `update_issue`, `bulk_update_issues`, `update_comment`) must send the `version` it read; issues and comments return it, and `fields` never drops it. Without it the call is a 422. If the issue or comment changed since, nothing is saved and you get 409 `{"error": "conflict", "message": "WEB-12 changed since version 3. Read it again and resend.", "current_version": 5, "changes": [{"field", "from", "to", "by", "agent", "via", "at"}], "issue": {…}}` (`changes` covers the newest 200 changes; `"changes_truncated": true` says older ones were left out) (a stale bulk item stops the whole call and the 409 lists every stale key under `conflicts`). Moves (`POST /issues/{key}/move`, `/rank`) need no version. Existing scripts must read the issue first and send its `version`.
- **Rate limit:** per token, the workspace's `api_per_minute` and `api_per_day` limits (or `PM_API_RATE_LIMIT` per minute when unset); a 429 says when to retry.

```bash
TOKEN=...   # from the seed output or /demo/settings/agents
curl -s http://localhost:8000/api/v1/me/issues -H "Authorization: Bearer $TOKEN"
curl -s -X POST http://localhost:8000/api/v1/projects/WEB/issues \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -H "Idempotency-Key: $(uuidgen)" \
  -d '{"title":"Fix footer on iOS","type":"bug","priority":"high","status":"To Do","labels":["frontend"]}'
```

## MCP server

The same server (`App\Mcp\Servers\PmServer`, 58 tools plus `issue://{key}` and `project://{key}` resources) is available over two transports. Both act as one of your agents, so that agent's level and project scope apply.

| Transport | How it runs | Auth |
|---|---|---|
| HTTP | `POST http://localhost:8000/mcp` (the app must be running) | `Authorization: Bearer <token>` header |
| stdio | `php artisan mcp:start pm` (the client starts it) | `PM_MCP_TOKEN=<token>` environment variable |

**OAuth (HTTP only).** Run `php artisan passport:keys` once per install (see Setup) before the first client connects; without keys OAuth refuses to start. A client that speaks MCP OAuth (Claude Desktop's and claude.ai's custom connectors, Cursor, VS Code, the MCP Inspector) needs no token: add `http://localhost:8000/mcp` as the server URL (in Cursor or VS Code, as a remote HTTP server with no headers). It registers itself, opens a consent screen in the browser, and you pick which of your agents (in your current workspace) it acts as, or create "{First name}'s {client} agent" at Read and write. The consent screen says where the client will send you back and that it registered itself (PmOps doesn't verify apps), and applies the workspace's rules (sign-in methods, required two-factor, agents turned on). When a workspace requires two-factor, creating an agent needs it on; agents that already exist keep working. Each connection shows under that agent in Settings → Agents; pausing or revoking the agent stops it. A **new token** for the agent does not disconnect its OAuth clients: revoke the agent to cut them off (disconnecting one client is planned).

The redirect allowlist is a trust boundary: any app can register itself, and the allowlist decides where a consent code may be sent. The defaults (`claude.ai`, `claude.com`, `localhost`, and the `cursor`/`vscode` schemes) rely on those clients' own state checks to reject a code they didn't ask for. On a self-hosted install, set `PM_MCP_REDIRECT_DOMAINS` and `PM_MCP_REDIRECT_SCHEMES` to only the callbacks your people actually use, for example `PM_MCP_REDIRECT_DOMAINS=claude.ai` and `PM_MCP_REDIRECT_SCHEMES=` (empty) if everyone connects from claude.ai. OAuth tokens work on `/mcp` only, not the REST API. In production, set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` instead of the key files if storage isn't persistent.

**Origin check (HTTP only).** `/mcp` answers 403 "The request origin is not allowed" when a request carries an `Origin` header that isn't `APP_URL`, localhost or listed in `PM_MCP_ALLOWED_ORIGINS`. Requests without an `Origin` are not affected. If a client you trust gets this 403, add exactly its origin, for example `PM_MCP_ALLOWED_ORIGINS=https://claude.ai`. The list doesn't replace the token or OAuth sign-in, and it doesn't add CORS headers, so a web page on another domain still can't call `/mcp` from the browser.

Use the **absolute path** to `php` (`which php`, e.g. `/opt/homebrew/bin/php`) and to `artisan`, because desktop apps don't inherit your shell `PATH`. The stdio server needs MySQL reachable, but not `php artisan serve`.

### Claude Code

stdio (Claude Code starts the server itself):

```bash
claude mcp add pm-ops --env PM_MCP_TOKEN=<token> -- /opt/homebrew/bin/php /path/to/PM-Ops/artisan mcp:start pm
```

HTTP (the app must be running):

```bash
claude mcp add --transport http pm-ops http://localhost:8000/mcp --header "Authorization: Bearer <token>"
```

Add `--scope user` to make it available in every project, or `--scope project` to write a shareable `.mcp.json`. For a shared `.mcp.json`, reference an environment variable instead of pasting the token:

```json
{
  "mcpServers": {
    "pm-ops": {
      "type": "http",
      "url": "http://localhost:8000/mcp",
      "headers": { "Authorization": "Bearer ${PM_OPS_TOKEN}" }
    }
  }
}
```

Check with `claude mcp list`, or `/mcp` inside Claude Code.

### Claude Desktop

Edit `claude_desktop_config.json` (macOS: `~/Library/Application Support/Claude/`, Windows: `%APPDATA%\Claude\`), then fully quit and reopen Claude Desktop.

stdio (recommended):

```json
{
  "mcpServers": {
    "pm-ops": {
      "command": "/opt/homebrew/bin/php",
      "args": ["/path/to/PM-Ops/artisan", "mcp:start", "pm"],
      "env": { "PM_MCP_TOKEN": "<token>" }
    }
  }
}
```

HTTP, through the `mcp-remote` bridge (a third-party npm package, needs Node), which forwards stdio to `/mcp` with your header:

```json
{
  "mcpServers": {
    "pm-ops-http": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "http://localhost:8000/mcp", "--header", "Authorization:${PM_AUTH}"],
      "env": { "PM_AUTH": "Bearer <token>" }
    }
  }
}
```

(The header is written without a space after the colon and the value comes from `env`. This avoids an argument-quoting problem in some clients.)

### Debugging

```bash
php artisan mcp:inspector pm        # opens the MCP Inspector against the stdio server
```

If the stdio server exits at once with "PM_MCP_TOKEN is missing or invalid", the token is wrong or revoked. Create a new agent at `/{workspace}/settings/agents`. Raw HTTP check:

```bash
curl -s -X POST http://localhost:8000/mcp -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json, text/event-stream" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"project_summary","arguments":{"project":"WEB"}}}'
```

## Architecture

Laravel 13 with Inertia, React, TypeScript and Tailwind (Breeze). Sanctum handles tokens, laravel/mcp the MCP server, Scramble the OpenAPI docs, dnd-kit drag and drop, and Pest the tests.

All business logic lives in `app/Services`. Web controllers (`app/Http/Controllers/Web`), API controllers (`app/Http/Controllers/Api/V1`) and MCP tools (`app/Mcp/Tools`) are thin layers over the same services, Form Requests, Policies and API Resources. Conventions are in [CLAUDE.md](CLAUDE.md).

## Known gaps

Out of scope by design: a workflows engine, plugins, time tracking, SSO, email notifications and presence (live updates refresh pages; there are no shared cursors or typing indicators).

Also not done:
- The board and backlog load at most 500 and 1000 issues, with a notice when they're cut off.
- There's no in-app list of keyboard shortcuts.
- MCP tools don't take an idempotency key; use the REST API when you need replay safety.

## License

This project is licensed under the [GNU Affero General Public License v3.0 only](LICENSE) (`AGPL-3.0-only`). Copyright (C) 2026 ogmnt.io.

- You can use, self-host and change it freely.
- If you change the code and let other people use your version over a network, you must offer those users the source code of your version under the same licence.
- Contributions need a signed [Contributor License Agreement](CLA.md) before they can be merged. A bot asks for it on your first pull request; see [CONTRIBUTING.md](CONTRIBUTING.md).
