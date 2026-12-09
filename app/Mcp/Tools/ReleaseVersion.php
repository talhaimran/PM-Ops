<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Versions\ReleaseVersionRequest;
use App\Http\Resources\VersionResource;
use App\Mcp\Tools\Concerns\ResolvesVersion;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Models\Version;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('release_version')]
#[Description('Release an unreleased version. Without confirm: true it only previews (open issues, warnings, suggested target) and changes nothing. With it, open issues move to move_open_issues_to (another unreleased version, or none) and the version is released.')]
#[IsDestructive]
class ReleaseVersion extends Tool
{
    use ResolvesVersion, RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, VersionService $versions): Response
    {
        [$project, $version] = $this->projectAndVersion($request, $projects, $versions);
        $rules = new ReleaseVersionRequest;
        $result = $versions->release($version, $request->user(), $request->validate($rules->rules(), $rules->messages()));
        $data = [...(new VersionResource($versions->withCounts(Version::query())->findOrFail($version->id)))->resolve(), ...Arr::except($result, 'version')];

        if (! $result['released']) {
            $open = $result['preview']['open'];
            $target = $result['preview']['suggested_target'] ? " Suggested target: {$result['preview']['suggested_target']}." : '';

            return $this->result("Preview only: {$version->name} has {$open} open ".Str::plural('issue', $open).".{$target} Nothing changed; resend with confirm: true to release.", $data);
        }
        $moved = $result['moved'];
        $where = $moved ? "; {$moved} open ".Str::plural('issue', $moved).' moved to '.$versions->resolve($project, (string) $request->get('move_open_issues_to'))->name : '';

        return $this->result("Released {$version->name}{$where}.", $data);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'version' => $schema->string()->description('Name or id of the unreleased version.')->required(),
            'move_open_issues_to' => $schema->string()->description('Another unreleased version for the open issues, or "none" (default) to leave them on this one.'),
            'release_date' => $schema->string()->format('date')->description('Default today.'),
            'confirm' => $schema->boolean()->description('true to release. Without it the answer is a preview and nothing changes. A released version leaves the pickers.'),
        ];
    }
}
