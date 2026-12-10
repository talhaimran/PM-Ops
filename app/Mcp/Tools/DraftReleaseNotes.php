<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ResolvesVersion;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\ProjectService;
use App\Services\ReleaseNotesService;
use App\Services\VersionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** 8-R14: data, not AI text. The agent has its own model; AI drafting in PmOps is only when a person asks. */
#[Name('draft_release_notes')]
#[Description('The material for a version\'s release notes: its resolution Done issues you can see (at most 200, newest resolved first), grouped into features (stories, epics, initiatives), fixes (bugs) and improvements (the rest), each with key, title, type and resolved_at; truncated is true when more were left out. Write the notes yourself; a person publishes them in PmOps.')]
#[IsReadOnly]
class DraftReleaseNotes extends Tool
{
    use ResolvesVersion, RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, VersionService $versions, ReleaseNotesService $notes): Response
    {
        [, $version] = $this->projectAndVersion($request, $projects, $versions, write: false);
        $groups = $notes->sources($version, $request->user());
        $counts = collect($groups)->except('truncated')->map(fn ($g, $name) => count($g)." {$name}")->implode(', ');
        $cut = $groups['truncated'] ? ' Only the newest '.ReleaseNotesService::MAX_ISSUES.' resolved are listed (truncated: true); the oldest are left out.' : '';

        return $this->result("{$version->name}: {$counts}.{$cut} ".ReleaseNotesService::AGENT_HINT, $groups);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'version' => $schema->string()->description('Name or id of the version.')->required(),
        ];
    }
}
