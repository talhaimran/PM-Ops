<?php

namespace App\Services;

use App\Enums\SprintState;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SprintService
{
    public const DEFAULT_LENGTH_DAYS = 14;

    public function __construct(private ActivityLogger $activity, private HistoryRecorder $history, private WebhookService $webhooks) {}

    /** @param array{name?: ?string, goal?: ?string, start_date?: ?string, end_date?: ?string} $data */
    public function create(Project $project, array $data): Sprint
    {
        self::ensureEnabled($project);
        $name = trim($data['name'] ?? '') ?: $this->defaultName($project);
        $this->ensureUnique($project, $name);
        $this->ensureDateOrder($data['start_date'] ?? null, $data['end_date'] ?? null);

        return $project->sprints()->create([...$data, 'name' => $name, 'state' => SprintState::Planned]);
    }

    public function update(Sprint $sprint, array $data): Sprint
    {
        $this->ensureNotCompleted($sprint);
        if (isset($data['name'])) {
            $this->ensureUnique($sprint->project, $data['name'], $sprint);
            $data['name'] = trim($data['name']);
        }
        $this->ensureDateOrder(
            array_key_exists('start_date', $data) ? $data['start_date'] : $sprint->start_date?->toDateString(),
            array_key_exists('end_date', $data) ? $data['end_date'] : $sprint->end_date?->toDateString(),
        );
        $sprint->update($data);

        return $sprint;
    }

    /** Planned sprints only; their issues go back to the backlog. */
    public function delete(Sprint $sprint): void
    {
        if ($sprint->state !== SprintState::Planned) {
            throw ValidationException::withMessages(['sprint' => "{$sprint->name} is {$sprint->state->value}; only planned sprints can be deleted."]);
        }

        DB::transaction(function () use ($sprint) {
            // A sprint change bumps the version (1-D4).
            $sprint->issues()->update(['sprint_id' => null, 'version' => DB::raw('version + 1')]);
            $sprint->delete();
        });
    }

    /** @param array{start_date?: ?string, end_date?: ?string} $data ($actor: who started it, named by the sprint.started webhook event) */
    public function start(Sprint $sprint, array $data, ?User $actor = null): Sprint
    {
        return DB::transaction(function () use ($sprint, $data, $actor) {
            // 10-R8: read under the lock, so sprints can't be turned off meanwhile.
            self::ensureEnabled(Project::whereKey($sprint->project_id)->lockForUpdate()->firstOrFail());

            if ($sprint->state !== SprintState::Planned) {
                throw ValidationException::withMessages(['sprint' => "{$sprint->name} is {$sprint->state->value}; only planned sprints can be started."]);
            }

            $active = $sprint->project->sprints()->where('state', SprintState::Active)->first();
            if ($active) {
                throw ValidationException::withMessages(['sprint' => "{$active->name} is already active. Complete it before starting {$sprint->name}."]);
            }

            $start = Carbon::parse($data['start_date'] ?? $sprint->start_date ?? today());
            $end = Carbon::parse($data['end_date'] ?? $sprint->end_date ?? $start->copy()->addDays(self::DEFAULT_LENGTH_DAYS));
            $this->ensureDateOrder($start->toDateString(), $end->toDateString());

            $sprint->update([
                'state' => SprintState::Active,
                'start_date' => $start,
                'end_date' => $end,
                'started_at' => now(),
                'active_project_id' => $sprint->project_id,
            ]);
            $this->webhooks->emit($sprint->project, 'sprint.started', ['sprint' => $sprint, 'changes' => ['state' => ['from' => SprintState::Planned->value, 'to' => SprintState::Active->value]]], $actor);

            return $sprint;
        });
    }

    /**
     * Complete the active sprint. Issues whose status isn't Done-category move to the backlog or to a planned sprint.
     *
     * @return int number of unfinished issues moved
     */
    public function complete(Sprint $sprint, User $actor, string $moveTo): int
    {
        if ($sprint->state !== SprintState::Active) {
            throw ValidationException::withMessages(['sprint' => "{$sprint->name} is {$sprint->state->value}; only the active sprint can be completed."]);
        }

        $target = $this->resolveCompletionTarget($sprint, $moveTo);

        return DB::transaction(function () use ($sprint, $actor, $target) {
            // 10-R5: taken before the moves, so their `left` rows are never before completed_at (the sprint report's "not completed").
            $at = now();
            $open = $sprint->issues()->open()->get();

            foreach ($open as $issue) {
                // A sprint change bumps the version (1-D4); atomic, as the row isn't locked here.
                // shortcut: the activity's issue_version comes from this copy, so an edit committing meanwhile can make it one low; lock the open issues if "changes since" must be exact here.
                $issue->increment('version', 1, ['sprint_id' => $target?->id]);
                $this->history->sprintChanged($issue, $sprint, $target, $actor, ['points' => $issue->story_points, 'hours' => $issue->estimate_hours]);
                $this->activity->log($issue, $actor, 'updated', ['sprint' => ['from' => $sprint->name, 'to' => $target?->name]]);
            }

            $sprint->update(['state' => SprintState::Completed, 'completed_at' => $at, 'active_project_id' => null]);
            $this->webhooks->emit($sprint->project, 'sprint.completed', ['sprint' => $sprint, 'changes' => ['state' => ['from' => SprintState::Active->value, 'to' => SprintState::Completed->value]]], $actor);

            return $open->count();
        });
    }

    /** The project's active sprint with issue/point stats, or null. */
    public function active(Project $project): ?Sprint
    {
        return $this->withStats($project->sprints()->getQuery(), $project)->where('state', SprintState::Active->value)->first();
    }

    /** Find a sprint by id or name (case-insensitive); 404 lists the project's sprints. */
    public function resolve(Project $project, string $ref): Sprint
    {
        $sprints = $project->sprints()->orderBy('id')->get();
        $sprint = $sprints->first(fn ($s) => (string) $s->id === trim($ref) || strcasecmp($s->name, trim($ref)) === 0);

        if (! $sprint) {
            $names = $sprints->pluck('name')->take(-30)->implode(', ') ?: 'none yet';
            throw ValidationException::withMessages([
                'sprint' => "Sprint \"{$ref}\" was not found in {$project->key}. Sprints: {$names}.",
            ])->status(404);
        }

        return $sprint->setRelation('project', $project);
    }

    /** Adds issue_count, points_total and points_done (resolution Done only) to a sprint query, in $project's unit (10-R2; the keys keep their names). */
    public function withStats(Builder $query, Project $project): Builder
    {
        $column = $project->estimateColumn();

        return $query
            ->with('project')
            ->withCount('issues')
            ->withSum('issues as points_total', $column)
            ->withSum(['issues as points_done' => fn ($q) => $q->completed()], $column);
    }

    private function resolveCompletionTarget(Sprint $sprint, string $moveTo): ?Sprint
    {
        if (strcasecmp(trim($moveTo), 'backlog') === 0) {
            return null;
        }
        // CR4 (owner ruling, PR C fix round 1): with sprints off, unfinished issues never move into another sprint.
        if (! $sprint->project->sprints_enabled) {
            throw ValidationException::withMessages(['move_open_issues_to' => "{$sprint->project->key} has sprints turned off, so unfinished issues go to the backlog. Valid targets: backlog."]);
        }

        $planned = $sprint->project->sprints()->where('state', SprintState::Planned)->orderBy('id')->get();
        $target = $planned->first(fn ($s) => (string) $s->id === trim($moveTo) || strcasecmp($s->name, trim($moveTo)) === 0);

        if (! $target) {
            throw ValidationException::withMessages([
                'move_open_issues_to' => "\"{$moveTo}\" is not a planned sprint. Valid targets: ".collect(['backlog'])->merge($planned->pluck('name'))->implode(', ').'.',
            ]);
        }

        return $target;
    }

    private function defaultName(Project $project): string
    {
        $n = $project->sprints()->count() + 1;
        while ($project->sprints()->where('name', "{$project->key} Sprint {$n}")->exists()) {
            $n++;
        }

        return "{$project->key} Sprint {$n}";
    }

    private function ensureUnique(Project $project, string $name, ?Sprint $except = null): void
    {
        if ($project->sprints()->where('name', trim($name))->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists()) {
            throw ValidationException::withMessages(['name' => "{$project->key} already has a sprint named \"{$name}\"."]);
        }
    }

    private function ensureDateOrder(?string $start, ?string $end): void
    {
        if ($start && $end && Carbon::parse($end)->lt(Carbon::parse($start))) {
            throw ValidationException::withMessages(['end_date' => 'The end date must be on or after the start date.']);
        }
    }

    /**
     * CR4 (step 11 cleanup): with sprints off an issue keeps the sprint it has or loses it, on every channel. Why $ref (a name
     * or id, as sent) is refused, or null when it names $current, the issue's own sprint.
     */
    public static function offRefusal(Project $project, ?Sprint $current, string $ref): ?string
    {
        return $current && ((string) $current->id === trim($ref) || strcasecmp($current->name, trim($ref)) === 0)
            ? null : "{$project->key} has sprints turned off. Turn them on in project settings, or leave sprint out.";
    }

    /** 10-R8: with sprints off, no sprint is created or started (planned ones stay as they are). */
    private static function ensureEnabled(Project $project): void
    {
        if (! $project->sprints_enabled) {
            throw ValidationException::withMessages(['sprint' => "{$project->key} has sprints turned off."]);
        }
    }

    private function ensureNotCompleted(Sprint $sprint): void
    {
        if ($sprint->state === SprintState::Completed) {
            throw ValidationException::withMessages(['sprint' => "{$sprint->name} is completed and can no longer be changed."]);
        }
    }
}
