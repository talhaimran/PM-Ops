<?php

namespace App\Http\Controllers\Web;

use App\Enums\VersionStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Web\Concerns\PresentsIssue;
use App\Http\Requests\Versions\PublishReleaseNotesRequest;
use App\Http\Requests\Versions\ReleaseVersionRequest;
use App\Http\Requests\Versions\StoreVersionRequest;
use App\Http\Requests\Versions\UpdateVersionRequest;
use App\Http\Resources\IssueResource;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\VersionResource;
use App\Models\Issue;
use App\Models\IssueScopeEvent;
use App\Models\Project;
use App\Models\Version;
use App\Services\AiSettingsService;
use App\Services\IssueService;
use App\Services\ReleaseNotesService;
use App\Services\RenderedText;
use App\Services\ReportService;
use App\Services\VersionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 7.7 on the web: thin over VersionService, the same Form Requests as the API. Anyone who may contribute writes (8-R2). */
class VersionController extends Controller
{
    use PresentsIssue;

    public function __construct(private VersionService $versions, private IssueService $issues) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('view', $project);
        // Every status in one query: unreleased, released, then archived.
        $all = $this->versions->withCounts($project->versions()->getQuery())
            ->orderByRaw('field(status, ?, ?, ?)', [VersionStatus::Unreleased->value, VersionStatus::Released->value, VersionStatus::Archived->value])->orderBy('name')->get();

        return Inertia::render('Projects/Versions', [
            'project' => (new ProjectResource($project))->resolve(),
            'versions' => VersionResource::collection($all)->resolve(),
            'can' => ['contribute' => $request->user()->can('contribute', $project)],
        ]);
    }

    public function store(StoreVersionRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $this->versions->create($project, $request->user(), $request->validated());

        return back();
    }

    public function show(Request $request, Project $project, Version $version): Response
    {
        Gate::authorize('view', $project);
        $user = $request->user();
        $version->setRelation('project', $project);
        // An unreleased version also carries what the release dialog offers (8-R9); the preview changes nothing.
        $summary = $version->status === VersionStatus::Unreleased
            ? $this->versions->release($version, $user, [])['preview']
            : $this->versions->summary($version, $user);
        // Queried by id, not through the filter: a version named "none" would read as the filter's keyword.
        $issues = $this->issues->query($user, $project, [])->whereHas('fixVersions', fn ($v) => $v->whereKey($version->id))
            ->withBlocked($user)->withPr()->with(IssueService::DISPLAY)->paginate(50);

        $contribute = $user->can('contribute', $project);

        return Inertia::render('Projects/Release', [
            'peek' => $this->peek($request),
            'project' => (new ProjectResource($project))->resolve(),
            'version' => (new VersionResource($this->versions->withCounts(Version::query())->findOrFail($version->id)))->resolve(),
            'summary' => $summary,
            // 10-R6: the release's burnup, the same report as the Reports page (visible issues, history window).
            'burnup' => app(ReportService::class)->report($project, $user, 'burnup', ['version' => $version->name, ...$this->burnupRange($version)]),
            'issues' => IssueResource::collection($issues)->response()->getData(true),
            // 8-D1: published notes as safe HTML (no raw HTML, no unsafe links); keys link only to issues this viewer can see.
            // No issue owns the notes, so no attachment:ID resolves (an unsaved Issue carries the project only).
            'notes' => [
                'html' => $version->release_notes ? app(RenderedText::class)->html($version->release_notes, $user, (new Issue)->setRelation('project', $project)) : null,
                'published_by' => $version->notesPublishedBy?->name,
            ],
            'can' => ['contribute' => $contribute, 'draft_notes' => $contribute && app(AiSettingsService::class)->modeCEnabled($project)],
        ]);
    }

    /**
     * The version's own span: its start date, else its first scope event, else its creation; to its release date, or today.
     * Kept inside the report's longest range (the service clips the Free window).
     *
     * @return array{from: string, to: string}
     */
    private function burnupRange(Version $version): array
    {
        $day = fn ($d) => CarbonImmutable::parse($d, 'UTC')->startOfDay();
        $today = $day(now());
        $first = IssueScopeEvent::where('scope', 'version')->where('scope_id', $version->id)->min('created_at');
        $to = $version->release_date ? $day($version->release_date) : $today;
        $to = $to->gt($today) ? $today : $to;
        $from = $day($version->start_date ?? $first ?? $version->created_at);
        $from = $from->gt($to) ? $to : $from->max($to->subDays(ReportService::MAX_DAYS - 1));

        return ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
    }

    public function update(UpdateVersionRequest $request, Project $project, Version $version): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $this->versions->update($version->setRelation('project', $project), $request->user(), $request->validated());

        return back();
    }

    /** 8-R13: an AI draft for the editor, as JSON; nothing is stored. */
    public function draftNotes(Request $request, Project $project, Version $version, ReleaseNotesService $notes): JsonResponse
    {
        Gate::authorize('contribute', $project);

        return response()->json(['notes' => $notes->draft($version->setRelation('project', $project), $request->user())]);
    }

    public function publishNotes(PublishReleaseNotesRequest $request, Project $project, Version $version, ReleaseNotesService $notes): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $notes->publish($version->setRelation('project', $project), $request->user(), $request->validated('notes'));

        return back()->with('warning', "Release notes for {$version->name} published.");
    }

    public function release(ReleaseVersionRequest $request, Project $project, Version $version): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $result = $this->versions->release($version->setRelation('project', $project), $request->user(), $request->validated());

        if (! $result['released']) {
            return back();
        }
        $message = "{$version->name} released.";
        if ($result['moved'] > 0) {
            $noun = $result['moved'] === 1 ? 'issue' : 'issues';
            $message .= " {$result['moved']} open {$noun} moved to {$result['target']}.";
        }

        return back()->with('warning', $message);
    }
}
