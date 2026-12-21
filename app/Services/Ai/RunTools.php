<?php

namespace App\Services\Ai;

use App\Enums\AgentRunChangeStatus;
use App\Enums\IssuePriority;
use App\Enums\LinkType;
use App\Http\Requests\Issues\StoreIssueRequest;
use App\Http\Requests\Issues\UpdateIssueRequest;
use App\Models\Agent;
use App\Models\AgentRole;
use App\Models\AgentRun;
use App\Models\AgentRunChange;
use App\Models\Issue;
use App\Models\IssueType;
use App\Services\ActivityLogger;
use App\Services\AgentService;
use App\Services\CustomFieldService;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\ReleaseNotesService;
use App\Services\VersionService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Step B (B-R4, B-R5, B-R17, PR 51 owner review), 8-R15: the six tools of an in-app run. They read and propose only; no
 * status, delete or settings tool exists. call() is the gate: a fixed name list (never a method or class named by the
 * model), the run's role allowlist, each tool's validation rules, the agent re-checked, and every issue looked up
 * again as the agent (ActivityLogger::forRun), so a result never holds what the agent can't see.
 */
class RunTools
{
    public const ALL = ['read_issue', 'search_issues', 'propose_fields', 'propose_child_issue', 'propose_link', 'read_version'];

    /** Every field propose_fields knows ("summary" in the role table is the issue's title). */
    private const FIELDS = ['title', 'description', 'type', 'priority', 'labels', 'custom_fields'];

    /** B-R5: the built-in roles' narrower field and link sets; other roles and typed instructions get them all. */
    private const ROLE_FIELDS = ['Triage' => ['type', 'priority', 'labels', 'custom_fields'], 'Writer' => ['title', 'description', 'custom_fields']];

    private const ROLE_LINKS = ['Triage' => ['duplicates', 'relates to']];

    /** Most changes one run may propose, so a model can't fill the table. */
    public const MAX_CHANGES = 50;

    private const SEARCH_LIMIT = 10;

    /** The version of its own issue each run last showed the model, by run id: field proposals are checked against it (B-R8). */
    private array $shown = [];

    public function __construct(private IssueService $issues, private AgentService $agents, private FieldValueService $fieldValues, private CustomFieldService $customFields, private IssueTypeService $types) {}

    public function shown(AgentRun $run, int $version): void
    {
        $this->shown[$run->id] = $version;
    }

    /** The tools $role may call (null: a typed instruction, B-R17), as provider-neutral {name, description, parameters}. */
    public static function for(?AgentRole $role, bool $direct = false): array
    {
        $review = $direct ? 'It is applied as proposed.' : 'A person reviews it.';
        $names = $role ? array_values(array_intersect(self::ALL, $role->allowed_tools)) : self::ALL;
        $string = fn (string $description, ?array $enum = null) => ['type' => 'string', 'description' => $description, ...($enum ? ['enum' => $enum] : [])];
        $key = ['type' => 'object', 'properties' => ['key' => $string('An issue key like WEB-12.')], 'required' => ['key']];
        $fields = [
            'title' => $string('A new title (summary).'),
            'description' => $string('A new description (Markdown).'),
            'type' => $string('Issue type: a type name of this workspace, e.g. Task, Bug or Story.'),
            'priority' => $string('Priority.', IssuePriority::values()),
            'labels' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Label names; the full new set.'],
            'custom_fields' => ['type' => 'object', 'description' => 'Custom field values by key, e.g. {"severity": "S1"}; null clears one. The fields of the issue\'s type are in custom_fields_schema.'],
        ];
        $tools = [
            'read_issue' => ['Read one issue: fields, parent, links and recent comments.', $key],
            'search_issues' => ['Find issues by text in the title, or by key.', ['type' => 'object', 'properties' => ['q' => $string('Words from the title, or a key.')], 'required' => ['q']]],
            'propose_fields' => ['Propose new values for fields of the issue you work on. '.($direct ? 'They are applied as proposed.' : 'A person reviews them.'),
                ['type' => 'object', 'properties' => Arr::only($fields, self::fieldsFor($role))]],
            'propose_child_issue' => ['Propose a new child issue under the issue you work on. '.$review, ['type' => 'object', 'properties' => [
                ...Arr::only($fields, ['title', 'description', 'type', 'priority', 'custom_fields']),
                'estimate' => ['type' => 'number', 'minimum' => 0, 'description' => 'Estimate in the project\'s unit (read_issue estimate_unit): whole story points, or hours in halves.'],
            ], 'required' => ['title']]],
            'propose_link' => ['Propose a link from the issue you work on to another issue. '.$review, ['type' => 'object', 'properties' => [
                'type' => $string('Link type.', self::linksFor($role)),
                'issue' => $string('The other issue\'s key.'),
            ], 'required' => ['type', 'issue']]],
            'read_version' => ['Read a version of this issue\'s project: its resolution Done issues, grouped into features, fixes and improvements.',
                ['type' => 'object', 'properties' => ['version' => $string('The version\'s name, e.g. 1.0.')], 'required' => ['version']]],
        ];

        return array_map(fn ($name) => ['name' => $name, 'description' => $tools[$name][0], 'parameters' => $tools[$name][1]], $names);
    }

    /** Runs one tool call the model asked for; any refusal comes back as ['error' => plain text] and changes nothing. */
    public function call(AgentRun $run, string $name, array $args): array
    {
        $allowed = self::allowed($run);
        if (! in_array($name, $allowed, true)) {
            return ['error' => 'Unknown tool "'.Str::limit($name, 60).'". Tools you can use: '.implode(', ', $allowed).'.'];
        }
        if ($stop = $this->unusable($run->agent)) {
            return ['error' => $stop];
        }

        try {
            return ActivityLogger::forRun($run, fn () => match ($name) {
                'read_issue' => $this->readIssue($run, $args),
                'search_issues' => $this->searchIssues($run, $args),
                'propose_fields' => $this->proposeFields($run, $args),
                'propose_child_issue' => $this->proposeChildIssue($run, $args),
                'propose_link' => $this->proposeLink($run, $args),
                'read_version' => $this->readVersion($run, $args),
            });
        } catch (ValidationException $e) {
            return ['error' => collect($e->errors())->flatten()->implode(' ')];
        }
    }

    /** Why $agent can't act now (AgentService::ensureUsable's message), or null when it can. A deleted agent can't. */
    public function unusable(?Agent $agent): ?string
    {
        if (! $agent) {
            return 'The agent was removed.';
        }
        try {
            $this->agents->ensureUsable($agent);

            return null;
        } catch (HttpResponseException $e) {
            return $e->getResponse()->getData(true)['message'] ?? 'The agent can\'t act now.';
        }
    }

    /**
     * The run's role allowlist; a typed instruction (no role, B-R17) gets every tool.
     * A custom role named "Instruction" would be mistaken for a typed instruction once deleted: Task 5 refuses that name.
     */
    private static function allowed(AgentRun $run): array
    {
        return $run->role ? array_values(array_intersect(self::ALL, $run->role->allowed_tools)) : ($run->role_name === 'Instruction' ? self::ALL : []);
    }

    private static function fieldsFor(?AgentRole $role): array
    {
        return ($role && $role->workspace_id === null ? self::ROLE_FIELDS[$role->name] ?? null : null) ?? self::FIELDS;
    }

    private static function linksFor(?AgentRole $role): array
    {
        return ($role && $role->workspace_id === null ? self::ROLE_LINKS[$role->name] ?? null : null) ?? array_column(LinkType::cases(), 'value');
    }

    private function readIssue(AgentRun $run, array $args): array
    {
        $data = Validator::make($args, ['key' => ['required', 'string', 'max:30']])->validate();

        $issue = $this->issues->resolve($run->user, $data['key']);
        if ($issue->id === $run->issue_id) {
            $this->shown($run, $issue->version);
        }

        return RunPrompt::issue($issue, $run->user);
    }

    private function searchIssues(AgentRun $run, array $args): array
    {
        $data = Validator::make($args, ['q' => ['required', 'string', 'max:200']])->validate();

        return ['issues' => $this->issues->list($run->user, null, ['q' => $data['q'], 'per_page' => self::SEARCH_LIMIT])->getCollection()
            ->map(fn (Issue $i) => ['key' => $i->key, 'title' => $i->title, 'type' => $i->issueType->name, 'status' => $i->status->name, 'priority' => $i->priority->value])->all()];
    }

    /** 8-R14's grouped sources, for a version of the run's own project only, as the agent may see them. */
    private function readVersion(AgentRun $run, array $args): array
    {
        $data = Validator::make($args, ['version' => ['required', 'string', 'max:100']])->validate();
        $version = app(VersionService::class)->resolve($this->issue($run)->project, $data['version']);

        return ['version' => $version->name, ...app(ReleaseNotesService::class)->sources($version, $run->user)];
    }

    private function proposeFields(AgentRun $run, array $args): array
    {
        $fields = self::fieldsFor($run->role);
        if (array_diff(array_keys($args), $fields)) {
            throw ValidationException::withMessages(['fields' => "{$run->role_name} can propose: ".implode(', ', $fields).'.']);
        }
        if (! $args) {
            throw ValidationException::withMessages(['fields' => 'Propose at least one of: '.implode(', ', $fields).'.']);
        }
        $data = $this->validated($args, [...$fields, 'labels.*'], new UpdateIssueRequest);
        $issue = $this->issue($run);
        $now = ['title' => $issue->title, 'description' => $issue->description, 'type' => $issue->issueType->name, 'priority' => $issue->priority->value,
            'labels' => $issue->labels()->pluck('name')->all()];
        // [target => [before, after]]; a custom field is one change each, targeted `field:{key}` as the activity log names it (B-R8).
        $changes = [];
        foreach (Arr::except($data, 'custom_fields') as $field => $value) {
            $changes[$field] = [$now[$field], $value, null];
        }
        foreach ($this->customChanges($issue, $data['custom_fields'] ?? [], isset($data['type']) ? $this->types->resolve($issue->project->loadMissing('workspace')->workspace, $data['type']) : $issue->issueType) as $key => $change) {
            $changes["field:{$key}"] = $change;
        }
        $this->ensureRoom($run, count($changes));
        $version = $this->shown[$run->id] ?? $issue->version;
        foreach ($changes as $target => [$before, $after, $name]) {
            // A newer proposal for the same field replaces the one not yet applied; the lock keeps an apply in flight from being rewritten.
            DB::transaction(function () use ($run, $target, $before, $after, $name, $version) {
                $key = ['run_id' => $run->id, 'kind' => 'field', 'target' => $target, 'status' => AgentRunChangeStatus::Proposed];
                $values = ['before' => ['value' => $before], 'after' => ['value' => $after, ...($name ? ['field' => $name] : [])], 'issue_version' => $version];
                ($row = AgentRunChange::where($key)->lockForUpdate()->first()) ? $row->update($values) : AgentRunChange::create([...$key, ...$values]);
            });
        }

        return ['proposed' => array_keys($changes)];
    }

    /**
     * 11-R18: $input ({key or name: value}) checked as the issue form checks it, against $type (the one sent in the same call,
     * else the issue's own; apply checks again), as [key => [before, after, name]] in input shape.
     *
     * @return array<string, array{0: mixed, 1: mixed, 2: string}>
     */
    private function customChanges(Issue $issue, array $input, IssueType $type): array
    {
        if (! $input) {
            return [];
        }
        $this->fieldValues->resolve($issue->project, $type, $input, $issue);
        $found = $this->customFields->resolveMany($issue->project->workspace->customFields()->get(), array_keys($input));
        $before = $this->fieldValues->input($issue, refs: array_keys($input));
        $out = [];
        foreach (array_keys($input) as $i => $ref) {
            $out[$found[$i]->key] = [$before[$found[$i]->key] ?? null, $input[$ref], $found[$i]->name];
        }

        return $out;
    }

    private function proposeChildIssue(AgentRun $run, array $args): array
    {
        $data = $this->validated($args, ['title', 'description', 'type', 'priority', 'estimate', 'custom_fields'], new StoreIssueRequest);
        $issue = $this->issue($run);
        if (! empty($data['custom_fields'])) {
            // Checked now against the child's type (the one sent, else the level below this issue), as apply would; nothing is written.
            $workspace = $issue->project->loadMissing('workspace')->workspace;
            $type = isset($data['type']) ? $this->types->resolve($workspace, $data['type']) : $this->types->defaultFor($workspace, $issue->issueType->level);
            $this->fieldValues->resolve($issue->project, $type, $data['custom_fields'], null);
        }
        $this->ensureRoom($run, 1);
        AgentRunChange::create(['run_id' => $run->id, 'kind' => 'child_issue', 'after' => $data, 'issue_version' => $issue->version, 'status' => AgentRunChangeStatus::Proposed]);

        return ['proposed' => 'child_issue'];
    }

    private function proposeLink(AgentRun $run, array $args): array
    {
        $data = Validator::make($args, ['type' => ['required', 'string', 'max:30'], 'issue' => ['required', 'string', 'max:30']])->validate();
        [$type, $reverse] = LinkType::parse($data['type']);
        $links = self::linksFor($run->role);
        if (! in_array($type->value, $links, true)) {
            throw ValidationException::withMessages(['type' => "{$run->role_name} can propose these links: ".implode(', ', $links).'.']);
        }
        $issue = $this->issue($run);
        $other = $this->issues->resolve($run->user, $data['issue']);
        if ($other->id === $issue->id) {
            throw ValidationException::withMessages(['issue' => 'An issue can\'t link to itself.']);
        }
        $this->ensureRoom($run, 1);
        AgentRunChange::create(['run_id' => $run->id, 'kind' => 'link', 'target' => $other->key, 'issue_version' => $issue->version, 'status' => AgentRunChangeStatus::Proposed,
            'after' => ['type' => $reverse ? $type->reverse() : $type->value, 'issue' => $other->key]]);

        return ['proposed' => 'link'];
    }

    /** $args checked against the issue form's own rules and messages (which list the valid options). */
    private function validated(array $args, array $keys, StoreIssueRequest $form): array
    {
        return Validator::make($args, Arr::only($form->rules(), $keys), $form->messages())->validate();
    }

    /** The run's issue, looked up again as the agent on every call: deleted or out of sight, nothing is proposed. */
    private function issue(AgentRun $run): Issue
    {
        return Issue::visibleTo($run->user)->with('project')->find($run->issue_id)
            ?? throw ValidationException::withMessages(['issue' => "{$run->issue_key} was deleted, or the agent can no longer see it."])->status(404);
    }

    private function ensureRoom(AgentRun $run, int $adding): void
    {
        if ($run->changes()->count() + $adding > self::MAX_CHANGES) {
            throw ValidationException::withMessages(['run' => 'This run already proposed '.self::MAX_CHANGES.' changes, the most one run can.']);
        }
    }
}
