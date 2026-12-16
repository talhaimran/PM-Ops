<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Timeline\TimelineRequest;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\ProjectService;
use App\Services\TimelineService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_timeline')]
#[Description('A project\'s timeline over the issues you can see: its Initiatives, then Epics not under one of them, as bars (start/due; derived = the span of the children\'s dates), with progress (percent of the children\'s estimates done, in unit). expand lists keys whose children to add. Undated rows are in unscheduled; arrows are precedes links between rows; releases are dated versions. Change dates with update_issue.')]
#[IsReadOnly]
class GetTimeline extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, TimelineService $timeline): Response
    {
        $rules = new TimelineRequest;
        $data = $request->validate(['project' => 'required|string', ...$rules->rules()], $rules->messages());
        $project = $projects->resolve($request->user(), $data['project']);
        $result = $timeline->timeline($project, $request->user(), $data);

        return $this->result("{$project->key} timeline: ".count($result['rows']).' bars, '.count($result['unscheduled']).' unscheduled, '
            .count($result['releases']).' releases.'.($result['truncated'] ? ' Cut at the limit.' : ''), $result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'expand' => $schema->array()->items($schema->string())->description('Keys of rows whose visible children to add, e.g. ["WEB-3"]. At most 50.'),
        ];
    }
}
