export interface User {
    id: number;
    name: string;
    email: string;
    email_verified_at?: string;
    /** Spec 7.5: what to do with successors when a due date moves. */
    date_shift: 'ask' | 'always' | 'never';
    my_issues_group?: string | null;
    /** Spec 7.10: watch what you report, are assigned or comment on. */
    auto_watch: boolean;
}

export type WorkspaceRole = 'owner' | 'admin' | 'member';

export interface CurrentWorkspace {
    id: number;
    name: string;
    slug: string;
    role: WorkspaceRole | null;
    /** 3-R16/3-R17: suspended shows the read-only notice; archived pages render Workspaces/Archived instead. */
    state: 'active' | 'suspended' | 'archived';
    /** 6-D4: signed link to the logo, null without one. */
    logo: string | null;
    /** 11-R5: sent on the settings pages only; project Admins get the Fields tab. */
    can_manage_fields?: boolean;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
    };
    workspace: CurrentWorkspace | null;
    workspaces: { name: string; slug: string; logo: string | null }[];
    /** 4-D2: the most issues one bulk edit takes (PM_BULK_LIMIT). */
    bulkLimit: number;
    edition: 'self_hosted' | 'cloud';
    /** 9-R4: the workspace's issue types in level order (empty outside a workspace). */
    issue_types: IssueTypeOption[];
    /** 11-R20: each type's description template and live fields, by type name (definitions only). */
    field_defs: Record<string, { template: string | null; fields: FieldDef[] }>;
    ai: { enabled: boolean };
    /** 3-R25: unread inbox items you can still see, in the current workspace. */
    unread_notifications: number;
    /** 4-R12: the sidebar's starred saved filters (at most 20), each with the URL that opens it. */
    starredFilters: { id: number; name: string; url: string }[];
    /** 5-R6: the sidebar's Projects section, grouped by category; `more` when the person has over 30. */
    sidebarProjects: { groups: { name: string; projects: { key: string; name: string }[] }[]; more: boolean };
    /** 3-R19: staff viewing as this user, read-only; ends_at is HH:MM server time. */
    /** 3-R24: the Billing link (Owners, when configured) and the billing banners. */
    billing: { link: string | null; trial_days: number | null; notice: 'past_due' | 'canceling' | 'read_only' | null } | null;
    /** 6-R13: at 90% of the storage limit, for Owners and Admins; used_mb has one decimal under 10 MB. */
    storage: { percent: number; used_mb: number; allowed_mb: number } | null;
    support_session: { staff: string; user: string; ends_at: string } | null;
};

/** 9-R1: a workspace issue type; key names a built-in (null for custom), level −1..2. */
export interface IssueTypeOption {
    name: string;
    key: string | null;
    level: number;
    icon: string;
    color: string;
}

export type FieldKind = 'short_text' | 'long_text' | 'number' | 'date' | 'select' | 'multi_select' | 'user' | 'checkbox' | 'url';

/** 11-R9, 11-R20: one field on a type; options and default as names (a person by email). */
export interface FieldDef {
    key: string;
    name: string;
    type: FieldKind;
    help: string | null;
    options: string[];
    catalog: boolean;
    required: boolean;
    default: unknown;
    on_card: boolean;
    /** FieldType::fitsOnCard / takesDefault, from the server. */
    fits_on_card: boolean;
    takes_default: boolean;
    /** Settings → Issue types only: live issues of the type the viewer can see holding a value. */
    values?: number;
}

export type ProjectRole = 'admin' | 'member' | 'viewer';

export interface Member {
    id: number;
    name: string;
    email: string;
    role: ProjectRole;
}

export interface Project {
    id: number;
    key: string;
    name: string;
    description: string | null;
    // Only on the project settings page: notes the project's admins wrote for agents.
    agent_instructions?: string | null;
    my_role: ProjectRole | null;
    members?: Member[];
    /** 5-R3: set when the project is archived (read-only). */
    archived_at?: string | null;
    /** Only on archived projects: whether this person may restore it. */
    can_archive?: boolean;
    /** 10-R1: planning settings. */
    estimate_unit?: EstimateUnit;
    sprints_enabled?: boolean;
    done_clear_days?: number;
}

export type EstimateUnit = 'points' | 'hours';

export interface Invitation {
    id: number;
    email: string;
    role: ProjectRole;
    project?: { key: string; name: string };
}

export interface UserSummary {
    id: number;
    name: string;
    email: string;
}

export interface Label {
    id: number;
    name: string;
    color: string;
}

export type StatusCategory = 'to_do' | 'in_progress' | 'done';

export type Resolution = 'done' | 'wont_do' | 'duplicate' | 'cannot_reproduce';

export interface IssueLink {
    key: string;
    title: string;
    type?: string;
    status?: string;
    category?: StatusCategory;
    status_color?: string | null;
}

export interface Comment {
    id: number;
    body: string;
    /** Spec 7.11: sent back with an edit. */
    version: number;
    body_html?: string;
    can_edit?: boolean;
    /** 3-R13: one per emoji in use; `mine` = you (or your agent) reacted. */
    reactions?: { emoji: string; count: number; people: string[]; mine: boolean }[];
    author: UserSummary | null;
    agent?: AgentRef | null;
    created_at: string;
}

/** The agent that acted, when one did: its name and its owner's name. */
export interface AgentRef {
    name: string;
    owner: string;
}

/** Spec 7.8 on the issue page: signed `url` / `thumb` (10 minutes) only for what this viewer may open; `can_delete` is the server's answer. */
/** Spec 7.14 (7-R19): a branch, PR or commit linked from GitHub. */
export interface DevLinkItem {
    type: 'branch' | 'pr' | 'commit';
    repo: string;
    title: string;
    state: 'open' | 'draft' | 'merged' | 'closed' | null;
    check_status: 'passing' | 'failing' | 'pending' | null;
    url: string;
    updated_at: string | null;
}

/** On the full issue page `connected` says whether the project has a GitHub repo. */
export interface DevLinks {
    branches: DevLinkItem[];
    pull_requests: DevLinkItem[];
    commits: DevLinkItem[];
    commits_total: number;
    connected?: boolean;
}

export interface AttachmentItem {
    id: number;
    name: string;
    mime: string;
    size: number;
    by: UserSummary | null;
    agent: AgentRef | null;
    comment_id: number | null;
    created_at: string;
    url: string;
    thumb: string | null;
    can_delete: boolean;
}

/** 9-R11: over the direct children the reader can see. */
export interface Rollup {
    children: number;
    done: number;
    percent: number;
    points: { total: number; done: number };
    /** 10-R2: in the project's unit. */
    estimate: { unit: EstimateUnit; total: number; done: number };
    due: { earliest: string | null; latest: string | null };
}

export interface IssueChild extends IssueLink {
    type: string;
    status: string;
    category: StatusCategory;
    status_color: string | null;
}

export interface Issue {
    id: number;
    key: string;
    /** Spec 7.11: sent back with every edit. */
    version: number;
    project: string;
    title: string;
    description: string | null;
    description_html?: string;
    type: string;
    /** 11-R10: the type's fields that have a value, by key (a person as {name, email}). */
    custom_fields?: Record<string, unknown>;
    /** 11-R1: long text fields as the page shows them (rendered server-side). */
    custom_fields_html?: Record<string, string>;
    priority: string;
    status: string;
    category: StatusCategory;
    /** The status's custom colour; null = the category's. */
    status_color: string | null;
    /** Null while the issue isn't in a Done-category status. */
    resolution: Resolution | null;
    resolved_at: string | null;
    assignee: UserSummary | null;
    /** 5-D4: the Team, a group on the project. */
    group: { name: string; handle: string } | null;
    reporter: UserSummary | null;
    labels: string[];
    /** 8-R5: version names; an archived one stays on an issue that has it. */
    fix_versions: string[];
    affects_versions: string[];
    /** 10-R2: in the project's unit; both stored values follow. */
    estimate: number | null;
    estimate_unit: EstimateUnit;
    story_points: number | null;
    estimate_hours: number | null;
    due_date: string | null;
    start_date: string | null;
    /** Only on the single issue: a successor starting before its predecessor's due date, on both issues (spec 7.5). */
    schedule_warning?: string | null;
    epic: IssueLink | null;
    parent: IssueLink | null;
    sprint: { id: number; name: string; state: string } | null;
    /** 9-R12, only on the single issue: the children, ancestors (top-down; a hidden one ends the list) and rollup the reader can see. */
    children?: IssueChild[];
    children_truncated?: boolean;
    ancestors?: { key: string; title: string; type: string; level: number }[];
    rollup?: Rollup;
    comments?: Comment[];
    attachments?: AttachmentItem[];
    dev_links?: DevLinks;
    /** 7-R19: the PR badge's state on lists. */
    pr?: 'open' | 'merged' | null;
    pending_approvals?: ApprovalRequest[];
    /** Spec 5.1: the viewer's latest agent run here and what "Ask agent" offers (null without Mode C or a provider). */
    ai?: { run: AgentRun | null; ask: AskAgentData | null };
    /** Spec 7.5: an unresolved blocker you can see. On lists and the single issue. */
    blocked?: boolean;
    /** Spec 5.1: the Focus group; only on My issues, null for done ones. */
    focus?: string | null;
    /** Spec 7.10, only on the single issue. */
    watchers_count?: number;
    watching?: boolean;
    watchers?: UserSummary[];
    /** Only on the single issue: linked issues you can see, by type name as read from this issue ("is blocked by"). */
    links?: Record<string, IssueLink[]>;
    created_at: string;
    updated_at: string;
}

/** An agent's move waiting for a person (A2). `moved`: the issue left `from` since; it is in `now`. `changed`: anything changed since (7.11). */
export interface ApprovalRequest {
    id: number;
    status: 'pending' | 'approved' | 'rejected' | 'expired' | 'stale';
    issue: string;
    title: string;
    /** Null only when that status was deleted since. */
    from: string | null;
    from_category: StatusCategory | null;
    from_color: string | null;
    to: string;
    now: string;
    moved: boolean;
    changed: boolean;
    reason: string | null;
    resolution: Resolution | null;
    duplicate_of: string | null;
    agent: AgentRef;
    expires_at: string;
    created_at: string;
    can_decide?: boolean;
}

export interface ActivityEntry {
    id: number;
    action: string;
    changes: Record<string, { from: unknown; to: unknown }> | null;
    /** On an approved or rejected agent request: which request, and the status it asked for. */
    approval_request?: { id: number; to: string };
    user: UserSummary | null;
    agent?: AgentRef | null;
    via: 'web' | 'api' | 'mcp' | 'agent_run' | 'github';
    token_name: string | null;
    created_at: string;
}

export interface MentionGroup {
    name: string;
    handle: string;
    people: number;
    team: boolean;
}

export interface IssueOptions {
    /** The project's statuses in board order. */
    statuses: { name: string; category: StatusCategory; color: string | null }[];
    members: { name: string; email: string }[];
    /** The workspace's groups for the @ list; `team`: on this project, so the Team picker offers it. */
    groups: MentionGroup[];
    labels: Label[];
    types: string[];
    priorities: string[];
    sprints: string[];
    /** 8-R7: unreleased then released, never archived. */
    versions: { name: string; status: 'unreleased' | 'released' }[];
    /** 10-R1: the estimate field's unit; the sprint field hides when sprints are off. */
    estimate_unit: EstimateUnit;
    sprints_enabled: boolean;
}

export type AgentRunStatus = 'queued' | 'running' | 'finished' | 'failed' | 'cancelled';
export type AgentRunChangeStatus = 'proposed' | 'applied' | 'discarded' | 'conflict';

export interface AgentRunChange {
    id: number;
    kind: 'field' | 'child_issue' | 'link' | 'comment';
    target: string | null;
    before: Record<string, unknown> | null;
    after: Record<string, unknown> | null;
    status: AgentRunChangeStatus;
    message: string | null;
}

export interface AgentRunCall {
    tool: string;
    args?: unknown;
    result?: unknown;
    error?: string;
}

export interface AgentRun {
    id: number;
    status: AgentRunStatus;
    role_id: number | null;
    role_name: string | null;
    instruction: string | null;
    agent_id: number;
    agent: string;
    steps: { calls?: AgentRunCall[] }[] | null;
    tokens_in: number;
    tokens_out: number;
    error: string | null;
    changes: AgentRunChange[];
}

export interface AskAgentData {
    agents: { id: number; label: string }[];
    roles: { id: number; name: string }[];
}
