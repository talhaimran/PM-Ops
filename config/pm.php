<?php

return [
    // self_hosted allows one workspace per install; cloud allows many (spec 7.0).
    'edition' => env('PM_EDITION', 'self_hosted'),

    // Requests per minute per API token (or per user/IP without a token). Applies to /api/v1 and the MCP web endpoint.
    'api_rate_limit' => (int) env('PM_API_RATE_LIMIT', 120),

    // Where Owners upgrade when a plan limit is reached (spec 7.0c). Empty: the plan-limit dialog shows no upgrade button.
    'billing_url' => env('PM_BILLING_URL') ?: null,
    // 3-R23: signs the Billing link's token. The Billing link needs both this and billing_url.
    'billing_link_secret' => env('PM_BILLING_LINK_SECRET') ?: null,

    // 3-R22: system events (spec 9) go to this URL, signed with the secret. Both must be set, else nothing is recorded.
    'system_events_url' => env('PM_SYSTEM_EVENTS_URL') ?: null,
    'system_events_secret' => env('PM_SYSTEM_EVENTS_SECRET') ?: null,

    // Invitation emails per hour per user (web and API), so the server can't be used to spam.
    'invite_rate_limit' => (int) env('PM_INVITE_RATE_LIMIT', 30),

    // 3-R18: the internal admin API (/internal/v1) is on only with a token; _next is also accepted while rotating.
    'internal_api_token' => env('PM_INTERNAL_API_TOKEN'),
    'internal_api_token_next' => env('PM_INTERNAL_API_TOKEN_NEXT'),

    // API token the stdio MCP server (`php artisan mcp:start pm`) acts as. Create an agent at /{workspace}/settings/agents.
    'mcp_token' => env('PM_MCP_TOKEN'),

    // Seconds a blocks/precedes link waits for another one in the same workspace before "try again" (LinkService).
    'link_lock_timeout' => (int) env('PM_LINK_LOCK_TIMEOUT', 5),

    // Most issues one due date change may reach through precedes links (LinkService); more is refused, nothing saved.
    'shift_limit' => (int) env('PM_SHIFT_LIMIT', 500),
    // 4-R19: rows in a CSV export of issues.
    'export_limit' => (int) env('PM_EXPORT_LIMIT', 10_000),
    // 5-R18: issues read per chunk in a project's JSON export (memory grows with this, not the project).
    'export_chunk' => 200,
    // 4-D2: issues in one web bulk edit ("select all N matching" included).
    'bulk_limit' => (int) env('PM_BULK_LIMIT', 500),
    // 5-D7: one CSV import takes at most this many rows and kilobytes (all or nothing).
    'import_rows' => (int) env('PM_IMPORT_ROWS', 1_000),
    'import_kb' => (int) env('PM_IMPORT_KB', 2_048),
    // Labels one import may create (5-R17 creates unknown ones), so a mis-mapped column can't leave hundreds behind.
    'import_new_labels' => (int) env('PM_IMPORT_NEW_LABELS', 50),

    // At most this many sub-tasks, and separately this many links, are copied by one clone (spec 7.9).
    'clone_limit' => (int) env('PM_CLONE_LIMIT', 100),

    // 10-R12: the timeline shows at most this many roots (Initiatives, then Epics) and expanded children; `truncated` says when it cut.
    'timeline_roots' => (int) env('PM_TIMELINE_ROOTS', 200),
    'timeline_children' => (int) env('PM_TIMELINE_CHILDREN', 500),

    // Spec 7.8 (6-R2): the disk attachments live on; never a public one. shortcut: only the local disk is tested, and video
    // seeking (Range) works on it only; add league/flysystem-aws-s3-v3 and a Range path when Cloud deploys on S3.
    'attachment_disk' => env('PM_ATTACHMENTS_DISK', 'attachments'),
    // 6-R4: the largest file when the workspace has no max_file_mb entitlement (self-hosted), in MB.
    'attachment_max_mb' => (int) env('PM_ATTACHMENT_MAX_MB', 100),
    // 6-R9: how long a signed download link works.
    'attachment_link_minutes' => 10,
    // 6-D2: larger images are refused before decoding (width x height x 4 bytes of memory).
    'image_max_pixels' => 50_000_000,

    // 3-R6: quick changes by one person to one issue join the recipient's newest unread notification for this many minutes.
    'notification_batch_minutes' => (int) env('PM_NOTIFICATION_BATCH_MINUTES', 5),

    // 7-R10: a webhook turns off after this many failed sends in a row with none delivered for 24 hours.
    'webhook_failure_limit' => (int) env('PM_WEBHOOK_FAILURE_LIMIT', 10),
    // 7-R12: webhooks one project may have. shortcut: no per-workspace cap, add one with an entitlement if Cloud needs it.
    'webhooks_per_project' => (int) env('PM_WEBHOOKS_PER_PROJECT', 20),
    // 7-R16: the largest GitHub delivery accepted, in KB (refused before the signature is hashed).
    'github_max_kb' => (int) env('PM_GITHUB_MAX_KB', 5120),
    // 7-R17: issue-item links one GitHub delivery may write; the rest are ignored.
    'github_max_links' => (int) env('PM_GITHUB_MAX_LINKS', 200),

    // 11-D2: own custom fields a workspace may have, in every edition; custom_fields_own_max can only lower it. Archived ones don't count.
    'custom_fields_cap' => 25,
    // CR2 (step 11 cleanup): own fields counting archived ones; a create over it is refused. Deleting an archived field frees a slot.
    'custom_fields_total_cap' => 100,

    // 3-R11: @mentions one agent may send per hour; over it the text saves, nobody is notified and the response warns.
    'agent_mention_limit' => (int) env('PM_AGENT_MENTION_LIMIT', 20),

    // How long a replayable Idempotency-Key response is kept.
    'idempotency_ttl_hours' => (int) env('PM_IDEMPOTENCY_TTL_HOURS', 24),

    // Self-hosted AI connection (spec 8, A5). With a provider here, Settings → AI is read-only ("Configured by your server")
    // and the key never leaves the server. Providers: anthropic, openai, google, openai_compatible.
    'ai' => [
        'provider' => env('PM_AI_PROVIDER'),
        'model' => env('PM_AI_MODEL'),
        'endpoint' => env('PM_AI_ENDPOINT'),
        'key' => env('PM_AI_KEY'),
    ],
];
