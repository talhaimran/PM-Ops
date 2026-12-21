<?php

namespace Database\Seeders;

use App\Enums\ProjectRole;
use App\Enums\Reaction;
use App\Enums\WorkspaceRole;
use App\Models\Agent;
use App\Models\AgentRole;
use App\Models\AiProvider;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AgentRunService;
use App\Services\AgentService;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiReply;
use App\Services\AiRequestGuard;
use App\Services\AiSettingsService;
use App\Services\ApprovalService;
use App\Services\AttachmentService;
use App\Services\BoardService;
use App\Services\ColumnService;
use App\Services\CommentService;
use App\Services\CurrentWorkspace;
use App\Services\CustomFieldService;
use App\Services\DashboardService;
use App\Services\DevLinkService;
use App\Services\GithubService;
use App\Services\GroupService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\LabelService;
use App\Services\LinkService;
use App\Services\ProjectCategoryService;
use App\Services\ProjectService;
use App\Services\ReactionService;
use App\Services\ReleaseNotesService;
use App\Services\SavedFilterService;
use App\Services\SprintService;
use App\Services\StatusService;
use App\Services\VersionService;
use App\Services\WatcherService;
use App\Services\WebhookService;
use App\Services\WorkspaceService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * Demo workspace built through the real services, so keys, ranks and the activity log are valid.
 * Logins (local only): demo@example.com / password; alex@example.com and sam@example.com use the same password.
 * Workspace "Demo" (/demo): demo is Owner, alex Admin, sam Member (a direct Viewer in WEB, Member there through the QA group).
 */
class DemoSeeder extends Seeder
{
    /** Seeding moves the clock for the history (step 10); it is always put back. */
    public function run(
        ProjectService $projects,
        IssueService $issues,
        LabelService $labels,
        SprintService $sprints,
        CommentService $comments,
        AgentService $agents,
        ApprovalService $approvals,
        WorkspaceService $workspaces,
        CurrentWorkspace $current,
    ): void {
        try {
            $this->seed($projects, $issues, $labels, $sprints, $comments, $agents, $approvals, $workspaces, $current);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function seed(
        ProjectService $projects,
        IssueService $issues,
        LabelService $labels,
        SprintService $sprints,
        CommentService $comments,
        AgentService $agents,
        ApprovalService $approvals,
        WorkspaceService $workspaces,
        CurrentWorkspace $current,
    ): void {
        if (User::where('email', 'demo@example.com')->exists()) {
            $this->command?->warn('Demo data already seeded; run `php artisan migrate:fresh --seed` to start over.');

            return;
        }

        $demo = User::factory()->create(['name' => 'Demo User', 'email' => 'demo@example.com']);
        $alex = User::factory()->create(['name' => 'Alex Rivera', 'email' => 'alex@example.com']);
        $sam = User::factory()->create(['name' => 'Sam Chen', 'email' => 'sam@example.com']);

        $workspace = $workspaces->create($demo, 'Demo', 'demo');
        $workspace->addMember($alex, WorkspaceRole::Admin);
        $workspace->addMember($sam, WorkspaceRole::Member);
        User::whereKey([$alex->id, $sam->id])->update(['current_workspace_id' => $workspace->id]);
        $current->set($workspace);

        $project = $projects->create($demo, [
            'key' => 'WEB',
            'name' => 'Website Relaunch',
            'description' => "Rebuild the marketing site and customer portal.\n\n- New design system\n- Faster checkout\n- Accessible by default",
        ]);
        $project->members()->attach($alex, ['role' => ProjectRole::Member->value, 'direct_role' => ProjectRole::Member->value]);
        $project->members()->attach($sam, ['role' => ProjectRole::Viewer->value, 'direct_role' => ProjectRole::Viewer->value]);

        // Step 5 (spec 7.15): group "QA" gives sam Member on WEB (his direct Viewer role stays; the highest wins), and one category.
        $groups = app(GroupService::class);
        $qa = $groups->create($workspace, $demo, ['name' => 'QA', 'handle' => 'qa']);
        $groups->addMembers($qa, $demo, [$sam->email]);
        $groups->attach($project, $qa, ProjectRole::Member, $demo);
        $categories = app(ProjectCategoryService::class);
        $categories->assign($project, $categories->create('Marketing', $demo), $demo);

        foreach (['frontend' => '#3b82f6', 'backend' => '#10b981', 'ux' => '#a855f7', 'devops' => '#f59e0b', 'bug-bash' => '#ef4444'] as $name => $color) {
            $labels->create($project, ['name' => $name, 'color' => $color]);
        }

        // Step 11 (spec 7.6): an own field and Bug's fields, through the services. Severity is required on create, so every demo bug names it.
        app(CustomFieldService::class)->create($workspace, $demo, ['name' => 'Customer tier', 'type' => 'select', 'options' => ['Free', 'Pro', 'Enterprise']]);
        app(IssueTypeService::class)->setFields($workspace->issueTypes()->where('key', 'bug')->firstOrFail(), $demo, [
            ['field' => 'severity', 'required' => true, 'on_card' => true], ['field' => 'environment'], ['field' => 'customer_tier', 'on_card' => true],
        ]);
        // [severity, environment, customer tier] by bug title.
        $bugFields = [
            'Cart total rounds wrong with 3+ discounts' => ['S2', 'Production', 'Enterprise'],
            'Focus ring missing on dark buttons' => ['S4', 'Staging', 'Free'],
            'Cookie banner blocks footer on iOS' => ['S3', 'Production', 'Pro'],
            'Newsletter signup double-submits' => ['S3', 'Production', 'Free'],
            'Old order emails show wrong logo' => ['S4', 'Production', 'Pro'],
        ];

        $sprint1 = $sprints->create($project, ['goal' => 'Ship the new checkout behind a feature flag.']);
        $sprint2 = $sprints->create($project, ['goal' => 'Accessibility pass and performance budget.']);

        $base = now()->toImmutable();
        $d = fn (int $days) => $base->addDays($days)->toDateString();
        // Step 10: the history is made by the services with the clock moved back, so reports have real past dates.
        $ago = fn (int $days) => Carbon::setTestNow($base->subDays($days));
        $me = 'demo@example.com';
        $al = 'alex@example.com';

        // [title, type, priority, status, assignee, points, labels, epic, sprint, due, description]
        $rows = [
            ['Design system', 'epic', 'high', 'In Progress', $me, null, ['ux'], null, null, null, 'Tokens, components and docs shared by marketing and portal.'],
            ['Checkout redesign', 'epic', 'highest', 'In Progress', $al, null, ['frontend', 'backend'], null, null, null, 'Fewer steps, saved addresses, Apple Pay.'],
            ['Performance & accessibility', 'epic', 'medium', 'To Do', null, null, [], null, null, null, 'Hit Lighthouse 90+ and WCAG AA.'],
            ['Define color and spacing tokens', 'story', 'high', 'In Progress', $me, 3, ['ux'], 'WEB-1', $sprint1, null, null],
            ['Button and input components', 'story', 'high', 'In Review', $me, 5, ['frontend', 'ux'], 'WEB-1', $sprint1, $d(3), 'All states: hover, focus, disabled, loading.'],
            ['Modal and dropdown components', 'story', 'medium', 'In Progress', $al, 5, ['frontend'], 'WEB-1', $sprint1, $d(6), null],
            ['Single-page checkout layout', 'story', 'highest', 'In Progress', $al, 8, ['frontend'], 'WEB-2', $sprint1, $d(5), "Collapse shipping + payment into one page.\n\n**Acceptance:** completes in under 60 seconds on mobile."],
            ['Saved addresses API', 'story', 'high', 'In Progress', $me, 5, ['backend'], 'WEB-2', $sprint1, null, null],
            ['Apple Pay integration', 'story', 'high', 'To Do', $me, 8, ['backend', 'frontend'], 'WEB-2', $sprint1, $d(9), null],
            ['Cart total rounds wrong with 3+ discounts', 'bug', 'highest', 'In Progress', $me, 2, ['backend', 'bug-bash'], 'WEB-2', $sprint1, $d(1), "Steps: add three 10% codes, total is off by one cent.\n\n```\nexpected 72.90, got 72.91\n```"],
            ['Feature flag for new checkout', 'task', 'medium', 'In Progress', $al, 1, ['devops'], 'WEB-2', $sprint1, null, null],
            ['Checkout analytics events', 'task', 'low', 'To Do', null, 2, ['frontend'], 'WEB-2', $sprint1, null, null],
            ['Focus ring missing on dark buttons', 'bug', 'medium', 'To Do', $al, 1, ['ux', 'bug-bash'], 'WEB-1', $sprint1, null, null],
            ['Audit color contrast', 'task', 'medium', 'To Do', null, 3, ['ux'], 'WEB-3', $sprint2, null, null],
            ['Lazy-load product images', 'story', 'medium', 'To Do', $al, 3, ['frontend'], 'WEB-3', $sprint2, null, null],
            ['Set a JS bundle budget in CI', 'task', 'low', 'To Do', null, 2, ['devops'], 'WEB-3', $sprint2, null, null],
            ['Screen reader labels for cart', 'story', 'high', 'To Do', $me, 3, ['frontend', 'ux'], 'WEB-3', $sprint2, null, null],
            ['Migrate legacy blog posts', 'task', 'low', 'To Do', null, 5, ['backend'], null, null, null, null],
            ['Cookie banner blocks footer on iOS', 'bug', 'high', 'To Do', null, 1, ['frontend', 'bug-bash'], null, null, $d(-2), null],
            ['Staging deploys take 15 minutes', 'task', 'medium', 'To Do', $al, 3, ['devops'], null, null, null, null],
            ['Newsletter signup double-submits', 'bug', 'medium', 'To Do', null, 1, ['frontend'], null, null, null, null],
            ['Write component usage docs', 'task', 'low', 'To Do', $me, 2, ['ux'], 'WEB-1', null, null, null],
            ['Gift card support', 'story', 'low', 'To Do', null, 8, ['backend'], 'WEB-2', null, null, null],
            ['Old order emails show wrong logo', 'bug', 'lowest', 'Done', $al, 1, ['bug-bash'], null, null, null, null],
        ];

        $ago(6);
        foreach ($rows as [$title, $type, $priority, $status, $assignee, $points, $labelNames, $epic, $sprint, $due, $description]) {
            $issues->create($project, $demo, array_filter([
                'title' => $title, 'type' => $type, 'priority' => $priority, 'status' => $status,
                'assignee' => $assignee, 'story_points' => $points, 'labels' => $labelNames, 'epic' => $epic,
                'sprint' => $sprint?->name, 'due_date' => $due, 'description' => $description,
                'custom_fields' => isset($bugFields[$title]) ? array_combine(['severity', 'environment', 'customer_tier'], $bugFields[$title]) : null,
            ], fn ($v) => $v !== null && $v !== []));
        }

        // Attachments (spec 7.8): one small PNG, made with GD here (no binary in the repo), attached to WEB-1 through the service
        // and shown inline in its description through the `attachment:ID` form RenderedText renders.
        $png = imagecreatetruecolor(240, 80);
        imagefilledrectangle($png, 0, 0, 239, 79, imagecolorallocate($png, 59, 130, 246));
        imagefilledrectangle($png, 20, 20, 219, 59, imagecolorallocate($png, 255, 255, 255));
        $tmp = tempnam(sys_get_temp_dir(), 'seed');
        imagepng($png, $tmp);
        $web1 = $issues->resolve($demo, 'WEB-1');
        try {
            $attachment = app(AttachmentService::class)->store($web1, $demo, $tmp, 'design-system-sketch.png');
        } finally {
            @unlink($tmp);
        }
        $issues->update($web1, $demo, ['description' => $web1->description."\n\n![design-system-sketch.png](attachment:{$attachment->id})"]);

        // Closed without being done: Done category, resolution Won't do.
        $issues->create($project, $demo, [
            'title' => 'Animated hero video', 'type' => 'task', 'priority' => 'low', 'status' => 'Done', 'resolution' => 'wont_do',
            'description' => 'Dropped: it fails the performance budget.',
        ]);

        // Sub-tasks (one level): WEB-7 checkout layout, WEB-10 rounding bug.
        foreach ([
            ['Shipping form step', 'WEB-7', 'Done', $al],
            ['Payment form step', 'WEB-7', 'In Progress', $al],
            ['Order summary sidebar', 'WEB-7', 'To Do', null],
            ['Write failing test for rounding', 'WEB-10', 'Done', $me],
            ['Switch discount math to integer cents', 'WEB-10', 'In Progress', $me],
        ] as [$title, $parent, $status, $assignee]) {
            $issues->create($project, $demo, array_filter([
                'title' => $title, 'parent' => $parent, 'status' => $status, 'assignee' => $assignee,
                'sprint' => $sprint1->name, 'story_points' => 1,
            ]));
        }

        // Links (spec 7.5): WEB-9 is blocked by WEB-7, and a dated chain WEB-14 -> WEB-15 -> WEB-17 that date shifting can move.
        $links = app(LinkService::class);
        $links->link($issues->resolve($demo, 'WEB-7'), 'blocks', $issues->resolve($demo, 'WEB-9'), $demo);
        foreach ([['WEB-14', 11, 13], ['WEB-15', 14, 16], ['WEB-17', 17, 19]] as [$key, $from, $to]) {
            $issues->update($issues->resolve($demo, $key), $demo, ['start_date' => $d($from), 'due_date' => $d($to)]);
        }
        $links->link($issues->resolve($demo, 'WEB-14'), 'precedes', $issues->resolve($demo, 'WEB-15'), $demo);
        $links->link($issues->resolve($demo, 'WEB-15'), 'precedes', $issues->resolve($demo, 'WEB-17'), $demo);
        $issues->clone($issues->resolve($demo, 'WEB-12'), $demo);

        // Hierarchy (9-R6): an Initiative above two epics.
        $initiative = $issues->create($project, $demo, ['title' => 'Spring launch', 'type' => 'initiative', 'priority' => 'high', 'description' => 'Everything that ships with the spring release.']);
        foreach (['WEB-2', 'WEB-3'] as $key) {
            $issues->update($issues->resolve($demo, $key), $demo, ['parent' => $initiative->key]);
        }

        $this->seedCompletedSprint($project, $demo, $sprints, $issues, $base);

        $ago(4);
        $sprints->start($sprint1, ['start_date' => $base->subDays(4)->toDateString(), 'end_date' => $d(10)]);
        // The sprint's progress: three stories finish, one is re-estimated, after it started.
        foreach ([[3, 'Define color and spacing tokens'], [2, 'Saved addresses API'], [1, 'Feature flag for new checkout']] as [$days, $title]) {
            $ago($days);
            $issues->update($this->issueTitled($project, $title), $demo, ['status' => 'Done']);
        }
        $ago(2);
        $issues->update($this->issueTitled($project, 'Apple Pay integration'), $demo, ['story_points' => 5]);
        Carbon::setTestNow();

        $comment = fn (string $key, User $who, string $body) => $comments->add($issues->resolve($demo, $key), $who, $body);
        $comment('WEB-10', $alex, 'Reproduced on staging. Looks like we round each discount instead of the total.');
        $agreed = $comment('WEB-10', $demo, 'Agreed. Moving the math to integer cents; sub-tasks added.');
        $comment('WEB-7', $demo, "Design review notes:\n\n1. Keep the summary sticky on desktop\n2. Show delivery estimate before payment");
        $comment('WEB-5', $alex, 'Looks great. One nit: the loading spinner shifts the label by 2px.');

        // Collaboration (spec 7.10, 7.11): alex mentions demo, sam watches a couple of issues, demo gets a reaction; demo's inbox fills from the above.
        $mention = $comment('WEB-9', $alex, '@demo@example.com can you confirm the Apple Pay sandbox keys are in 1Password?');
        $watchers = app(WatcherService::class);
        foreach (['WEB-7', 'WEB-10'] as $key) {
            $watchers->watch($issues->resolve($demo, $key), $sam, $sam);
        }
        app(ReactionService::class)->add($mention, Reaction::Eyes, $demo);
        app(ReactionService::class)->add($agreed, Reaction::ThumbsUp, $alex);

        // A custom status colour (spec 7.4) so the pills show something other than the category colours.
        $statuses = app(StatusService::class);
        $statuses->recolour($statuses->resolveFor($project, 'In Review'), $demo, 'cobalt');

        // Saved filters (spec 7.12): one private, one shared with WEB, both starred so the sidebar lists them.
        $saved = app(SavedFilterService::class);
        foreach ([
            ['name' => 'My open work', 'filter' => ['assignee' => ['me'], 'category' => ['to_do', 'in_progress']]],
            ['name' => 'High priority in WEB', 'filter' => ['priority' => ['high', 'highest'], 'category' => ['to_do', 'in_progress']], 'visibility' => 'project', 'project' => 'WEB'],
        ] as $data) {
            $saved->star($saved->create($demo, $data), $demo);
        }

        [$agent, $token] = $agents->create($demo, ['name' => 'Demo token', 'level' => 'write']);

        // One pending approval so the dashboard's "Pending approvals" and the issue's AI box have something to show.
        $approvals->requestDone(
            $issues->resolve($demo, 'WEB-5'), $demo, $agent,
            app(StatusService::class)->resolveFor($project, 'Done'), 'Review notes are addressed and checks are green.',
        );

        $this->seedOps($demo, $alex, $issues, $base);
        $this->seedDashboards($workspace, $demo, $project);
        $this->seedVersions($project, $demo);
        $this->seedIntegrations($project, $demo);
        $this->seedRun($workspace, $demo, $agent, $issues->resolve($demo, 'WEB-19'));

        $this->command?->newLine();
        $this->command?->info('Demo workspace ready: project WEB with '.$project->issues()->count().' issues, active sprint "'.$sprint1->name.'".');
        $this->command?->line('  Log in at '.url('/login').' as demo@example.com / password');
        $this->command?->line('  Demo API token: '.$token);
        $this->command?->line('  REST: curl -H "Authorization: Bearer <token>" '.url('/api/v1/projects'));
        $this->command?->line('  MCP over HTTP: '.url('/mcp').' (Authorization: Bearer <token>)');
        $this->command?->line('  MCP over stdio: PM_MCP_TOKEN=<token> php artisan mcp:start pm');
        $this->command?->warn('  The token is shown only now. Revoke it at '.url('/demo/settings/agents').' when you are done.');
    }

    /**
     * Step 10: "WEB Sprint 0", completed five days ago: four issues, one re-estimated, one added after the start, one left
     * unfinished (it goes back to the backlog at completion). Every change is a service call made with the clock moved back.
     */
    private function seedCompletedSprint(Project $project, User $demo, SprintService $sprints, IssueService $issues, CarbonImmutable $base): void
    {
        $at = fn (int $days) => Carbon::setTestNow($base->subDays($days));
        $at(21);
        $sprint = $sprints->create($project, ['name' => 'WEB Sprint 0', 'goal' => 'Audit the old site and agree the design direction.']);
        foreach ([['Inventory legacy pages', 3], ['Interview five customers', 5], ['Pick a design direction', 2], ['Draft the information architecture', 5]] as [$title, $points]) {
            $issues->create($project, $demo, ['title' => $title, 'type' => 'story', 'status' => 'To Do', 'story_points' => $points, 'sprint' => $sprint->name, 'assignee' => 'demo@example.com']);
        }
        $at(20);
        $sprints->start($sprint, ['start_date' => $base->subDays(20)->toDateString(), 'end_date' => $base->subDays(6)->toDateString()], $demo);
        foreach ([[19, 'Inventory legacy pages', 'In Progress'], [16, 'Inventory legacy pages', 'Done'], [15, 'Interview five customers', 'In Progress'], [12, 'Pick a design direction', 'Done']] as [$days, $title, $status]) {
            $at($days);
            $issues->update($this->issueTitled($project, $title), $demo, ['status' => $status]);
        }
        $at(14);
        $issues->create($project, $demo, ['title' => 'Fix broken links on the pricing page', 'type' => 'bug', 'status' => 'Done', 'story_points' => 1, 'sprint' => $sprint->name,
            'custom_fields' => ['severity' => 'S4', 'environment' => 'Production', 'customer_tier' => 'Free']]);
        $at(10);
        $issues->update($this->issueTitled($project, 'Interview five customers'), $demo, ['story_points' => 8]);
        $at(5);
        $sprints->complete($sprint, $demo, 'backlog');
        Carbon::setTestNow();
    }

    /**
     * Step 10: OPS, a Kanban project counted in hours with no sprints: "In Progress" holds three issues and its WIP limit is 3.
     * Two Done issues are old enough for the board to clear them.
     */
    private function seedOps(User $demo, User $alex, IssueService $issues, CarbonImmutable $base): void
    {
        $projects = app(ProjectService::class);
        $ops = $projects->create($demo, ['key' => 'OPS', 'name' => 'Operations', 'description' => 'Platform upkeep and incident follow-ups.', 'template' => 'kanban']);
        $ops->members()->attach($alex, ['role' => ProjectRole::Member->value, 'direct_role' => ProjectRole::Member->value]);
        $projects->updatePlanning($ops, $demo, ['estimate_unit' => 'hours', 'sprints_enabled' => false, 'done_clear_days' => 14]);

        $make = fn (string $title, string $status, float $hours) => $issues->create($ops, $demo, ['title' => $title, 'type' => 'task', 'status' => $status, 'estimate' => $hours, 'assignee' => 'alex@example.com']);
        foreach ([['Rotate TLS certificates', 4.0, 30, 20], ['Archive 2024 audit logs', 2.5, 28, 18]] as [$title, $hours, $created, $finished]) {
            Carbon::setTestNow($base->subDays($created));
            $issue = $make($title, 'In Progress', $hours);
            Carbon::setTestNow($base->subDays($finished));
            $issues->update($issue, $demo, ['status' => 'Done']);
        }
        Carbon::setTestNow($base->subDays(9));
        $recent = $make('Move cron jobs to the queue', 'In Progress', 6.0);
        Carbon::setTestNow($base->subDays(2));
        $issues->update($recent, $demo, ['status' => 'Done']);
        Carbon::setTestNow($base->subDays(3));
        foreach ([['Upgrade MySQL minor version', 3.0], ['Add disk alerts to the dashboard', 1.5], ['Document the restore runbook', 2.0]] as [$title, $hours]) {
            $make($title, 'In Progress', $hours);
        }
        foreach ([['Review the backup retention policy', 'Ready', 1.0], ['Clean up unused DNS records', 'Backlog', 0.5]] as [$title, $status, $hours]) {
            $make($title, $status, $hours);
        }
        Carbon::setTestNow();
        app(BoardService::class)->setWipLimit(app(ColumnService::class)->resolve($ops, 'In Progress'), $demo, 3);
    }

    /** Step 10 (10-D3, 10-R13): demo's default dashboard (made first, so it is their own one), then one shared with WEB. */
    private function seedDashboards(Workspace $workspace, User $demo, Project $web): void
    {
        $dashboards = app(DashboardService::class);
        $dashboards->ensureDefault($demo, $workspace);
        $shared = $dashboards->create($demo, ['name' => 'WEB delivery', 'visibility' => 'project', 'project' => $web->key]);
        foreach (['sprint_progress', 'burndown', 'velocity', 'cumulative_flow'] as $type) {
            $dashboards->addWidget($shared, $demo, $type, ['project' => $web->key]);
        }
        $dashboards->addWidget($shared, $demo, 'breakdown', ['project' => $web->key, 'by' => 'priority', 'chart' => 'bar']);
    }

    /**
     * Step 8 (spec 7.7): 1.0 released with published notes (its three Done issues), 1.1 unreleased with open issues (WEB-9 is
     * blocked by WEB-7) and an archived 0.9. All through the services; publishing stores the text and makes no AI call.
     */
    private function seedVersions(Project $project, User $demo): void
    {
        $versions = app(VersionService::class);
        $issues = app(IssueService::class);
        $at = fn (int $days) => now()->addDays($days)->toDateString();

        $versions->update($versions->create($project, $demo, ['name' => '0.9', 'description' => 'Early preview.']), $demo, ['status' => 'archived']);
        $v10 = $versions->create($project, $demo, ['name' => '1.0', 'description' => 'First release of the new design system.', 'start_date' => $at(-30)]);
        $versions->create($project, $demo, ['name' => '1.1', 'description' => 'The new checkout.', 'start_date' => $at(-2), 'release_date' => $at(21)]);

        foreach (['Define color and spacing tokens', 'Saved addresses API', 'Feature flag for new checkout'] as $title) {
            $issues->update($this->issueTitled($project, $title), $demo, ['fix_versions' => ['1.0']]);
        }
        foreach (['Single-page checkout layout', 'Apple Pay integration', 'Cart total rounds wrong with 3+ discounts', 'Button and input components'] as $title) {
            $issues->update($this->issueTitled($project, $title), $demo, ['fix_versions' => ['1.1']]);
        }
        $issues->update($this->issueTitled($project, 'Button and input components'), $demo, ['affects_versions' => ['1.0']]);

        $versions->release($v10, $demo, ['confirm' => true, 'release_date' => $at(-3)]);
        app(ReleaseNotesService::class)->publish($v10->refresh(), $demo, "## Features\n\n- Color and spacing tokens\n- Saved addresses API\n\n## Improvements\n\n- New checkout is behind a feature flag");
    }

    private function issueTitled(Project $project, string $title): Issue
    {
        return $project->issues()->where('title', $title)->firstOrFail();
    }

    /**
     * Step 7 (spec 7.14): one webhook on WEB (turned off, so nothing sends) and a GitHub connection whose branch, merged PR with
     * passing checks and two commits are linked to WEB-3, made by feeding GitHub-shaped events to DevLinkService. Seeding makes no
     * network call: connect() verifies the repo with GitHub, so that one request is faked and DNS answered, both only for these lines.
     */
    private function seedIntegrations(Project $project, User $demo): void
    {
        $webhooks = app(WebhookService::class);
        AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
        Http::fake(['api.github.com/*' => Http::response(['full_name' => 'acme/website'], 200)]);
        try {
            ['webhook' => $webhook] = $webhooks->create($project, $demo, ['url' => 'https://example.com/hooks/pm', 'events' => ['issue.created', 'issue.moved', 'issue.resolved']]);
            $webhooks->update($webhook, $demo, ['active' => false]);

            // A made-up token: the demo never reaches GitHub, and the secret it returns is not used.
            ['connection' => $connection] = app(GithubService::class)->connect($project, $demo, 'acme/website', 'github_pat_demo_token_not_real_0000');
        } finally {
            AiRequestGuard::resolveUsing(null);
            app()->forgetInstance(Factory::class);
            Http::clearResolvedInstance(); // the facade's own key, so the fake is gone
        }

        $dev = app(DevLinkService::class);
        $sha = str_repeat('a1', 20);
        $at = fn (int $hours) => now()->subHours($hours)->toIso8601String();
        $repo = ['full_name' => 'acme/website'];
        $dev->handle($connection, 'push', ['ref' => 'refs/heads/WEB-3-audit-contrast', 'repository' => $repo, 'head_commit' => ['timestamp' => $at(5)], 'commits' => [
            ['id' => str_repeat('b2', 20), 'message' => "WEB-3 list failing contrast pairs\n\nFound by the audit script.", 'timestamp' => $at(6)],
            ['id' => str_repeat('c3', 20), 'message' => 'WEB-3 raise muted text to AA', 'timestamp' => $at(5)],
        ]]);
        $pr = fn (string $state, bool $merged, int $hours) => ['number' => 12, 'title' => 'WEB-3 Audit color contrast', 'body' => 'Fixes the failing pairs.', 'state' => $state,
            'merged' => $merged, 'draft' => false, 'head' => ['ref' => 'WEB-3-audit-contrast', 'sha' => $sha], 'updated_at' => $at($hours)];
        $dev->handle($connection, 'pull_request', ['action' => 'opened', 'pull_request' => $pr('open', false, 4)]);
        // Checks need the PR open (they merge into open and draft rows), so they come before the merge.
        $dev->handle($connection, 'check_run', ['action' => 'completed', 'check_run' => ['id' => 9001, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'head_sha' => $sha, 'app' => ['id' => 15368]]]);
        $dev->handle($connection, 'pull_request', ['action' => 'closed', 'pull_request' => $pr('closed', true, 2)]);
    }

    /**
     * One finished Triage run (WEB-19) with a proposed priority change, through AgentRunService with a scripted client.
     * Starting a run needs a provider, so a keyless local one exists only for these lines and is removed in finally;
     * it is made with the model, not AiSettingsService, so the audit log shows no provider change.
     */
    private function seedRun(Workspace $workspace, User $demo, Agent $agent, Issue $issue): void
    {
        $row = AiProvider::create(['workspace_id' => $workspace->id, 'provider' => 'openai_compatible', 'model' => 'demo', 'endpoint' => 'http://localhost:11434']);
        try {
            // shortcut: skipped where a local endpoint is refused (Cloud edition); upgrade if the demo needs runs there.
            if (! app(AiSettingsService::class)->for($workspace)) {
                return;
            }
            $script = [
                new AiReply(null, [['id' => 'call_demo', 'name' => 'propose_fields', 'args' => ['priority' => 'highest']]], 120, 25),
                new AiReply('The footer is unreachable for iOS users, so I proposed raising the priority to Highest.', [], 160, 30),
            ];
            // Bound before the service is resolved: with a sync queue the dispatched job runs at once through it.
            app()->instance(AiClient::class, new class($script) extends AiClient
            {
                public function __construct(private array $script) {}

                public function chat(Workspace $workspace, string $system, array $messages, array $tools, int $timeout): AiReply
                {
                    return array_shift($this->script) ?? new AiReply('Done.', [], 1, 1);
                }
            });
            app()->forgetInstance(AgentRunService::class);
            $runs = app(AgentRunService::class);
            $run = $runs->start($demo, $agent, $issue, AgentRole::whereNull('workspace_id')->where('name', 'Triage')->firstOrFail(), null);
            // A queued database job would do this later; the run is already finished then, so that job does nothing.
            $runs->run($run->id, (int) $workspace->setting('run_timeout_seconds'));
        } finally {
            app()->forgetInstance(AiClient::class);
            app()->forgetInstance(AgentRunService::class);
            $row->delete();
        }
    }
}
