<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Reports\ReportRequest;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\FilterService;
use App\Services\ProjectService;
use App\Services\ReportService;
use Illuminate\Contracts\JsonSchema\JsonSchema as Schema;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_report')]
#[Description('A project report over the issues you can see: burndown, sprint (completed / not completed / added / removed), velocity (last 8 sprints), burnup (of a version or an epic), cumulative_flow (issues per status per day) or cycle_time (first In Progress to Done). Only resolution Done counts as completed. series is the chart, rows the table; meta.history_limited says the plan cut the range.')]
#[IsReadOnly]
class GetReport extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, ReportService $reports): Response
    {
        $rules = new ReportRequest;
        $data = $request->validate(['project' => 'required|string', 'report' => 'required|string|max:30', ...$rules->rules()], $rules->messages());
        $project = $projects->resolve($request->user(), $data['project']);
        $report = $reports->report($project, $request->user(), $data['report'], Arr::except($data, ['project', 'report']));

        return $this->result("{$report['report']} for {$project->key}, {$report['from']} to {$report['to']}, in ".($report['measure'] === 'count' ? 'issues' : $report['unit']).'.'
            .($report['meta']['history_limited'] ? ' Older history is hidden on this plan.' : ''), $report);
    }

    public function schema(Schema $schema): array
    {
        $filter = fn (string $field) => JsonSchema::fromArray(FilterService::schema()['properties'][$field]);

        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'report' => $schema->string()->enum(ReportService::REPORTS)->description('Sprint reports (burndown, sprint, velocity) need the project\'s sprints on.')->required(),
            'sprint' => $schema->string()->description('burndown and sprint: sprint name or id; default the active sprint, else the last completed one.'),
            'version' => $schema->string()->description('burnup: version name or id.'),
            'epic' => $schema->string()->description('burnup: an epic or initiative key, e.g. WEB-3 (instead of version).'),
            'from' => $schema->string()->format('date')->description('YYYY-MM-DD (UTC). Default: the sprint start, or 30 days ago.'),
            'to' => $schema->string()->format('date')->description('YYYY-MM-DD (UTC), on or after from. Default: the sprint end, or now.'),
            'measure' => $schema->string()->enum(['estimate', 'count'])->description('Sum of estimates in the project\'s unit, or number of issues. Default estimate (count for cumulative_flow and cycle_time).'),
            'assignee' => $filter('assignee'),
            'type' => $filter('type'),
            'priority' => $filter('priority'),
            'label' => $filter('label'),
        ];
    }
}
