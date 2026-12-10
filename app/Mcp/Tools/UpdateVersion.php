<?php

namespace App\Mcp\Tools;

use App\Enums\VersionStatus;
use App\Http\Requests\Versions\UpdateVersionRequest;
use App\Http\Resources\VersionResource;
use App\Mcp\Tools\Concerns\ResolvesVersion;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_version')]
#[Description('Rename a version or change its description or dates; archive or restore it with status, or set status unreleased to undo a release. status released is refused: use the Release action.')]
#[IsIdempotent]
class UpdateVersion extends Tool
{
    use ResolvesVersion, RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, VersionService $versions): Response
    {
        [, $version] = $this->projectAndVersion($request, $projects, $versions);
        $rules = new UpdateVersionRequest;
        $version = $versions->update($version, $request->user(), $request->validate($rules->rules(), $rules->messages()));

        return $this->result("Updated version {$version->name} ({$version->status->value}).", new VersionResource($version));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'version' => $schema->string()->description('Current version name or id.')->required(),
            'name' => $schema->string()->max(60),
            'description' => $schema->string()->nullable(),
            'start_date' => $schema->string()->format('date')->nullable(),
            'release_date' => $schema->string()->format('date')->nullable(),
            'status' => $schema->string()->enum(VersionStatus::class)->description('archived to archive; unreleased to restore an archived version (it returns to released if it was released before archiving, then unreleased again to undo that release); unreleased also undoes a release.'),
        ];
    }
}
