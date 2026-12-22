<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lists\IssueListRequest;
use App\Services\CurrentWorkspace;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Support\Csv;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 4-R19: the list's columns for the current filter and sort, the first `pm.export_limit` rows. Same query as the list and Search. */
class IssueExportController extends Controller
{
    private const CHUNK = 1000;

    public function __construct(private IssueService $issues, private FieldValueService $fieldValues, private CurrentWorkspace $current) {}

    public function __invoke(IssueListRequest $request): StreamedResponse
    {
        $user = $request->user();
        $cap = max(1, (int) config('pm.export_limit'));
        $query = $this->issues->query($user, null, array_filter($request->validated(), fn ($v) => $v !== null && $v !== ''));
        $total = (clone $query)->reorder()->count();
        // 11-R15: the list's field columns, after the built-in ones.
        $fields = $this->fieldValues->columns($this->current->id(), $request->validated('columns'));

        return response()->streamDownload(function () use ($query, $cap, $fields) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Key', 'Title', 'Type', 'Status', 'Priority', 'Assignee', 'Team', 'Estimate', 'Unit', 'Story points', 'Hours', 'Due', 'Created', 'Updated', ...$fields->pluck('name')->map(Csv::cell(...))], escape: '');
            for ($page = 0, $sent = 0; $sent < $cap; $page++) {
                $issues = (clone $query)->with(['project', 'status', 'assignee', 'group'])->offset($page * self::CHUNK)->limit(min(self::CHUNK, $cap - $sent))->get();
                $fields->isNotEmpty() && $this->fieldValues->loadFor($issues, $fields->pluck('id')->all());
                foreach ($issues as $issue) {
                    fputcsv($out, array_map(Csv::cell(...), [
                        $issue->key, $issue->title, $issue->issueType->name, $issue->status->name, $issue->priority->value,
                        $issue->assignee?->name, $issue->group?->name, $issue->estimate(), $issue->project->estimate_unit, $issue->story_points, $issue->estimate_hours, $issue->due_date?->toDateString(),
                        $issue->created_at->toIso8601String(), $issue->updated_at->toIso8601String(), ...$this->fieldValues->cells($issue, $fields),
                    ]), escape: '');
                }
                $sent += $issues->count();
                if ($issues->count() < self::CHUNK) {
                    break;
                }
            }
            fclose($out);
        }, 'pmops-issues-'.now()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            // The total and the cap, so the page can say "Exported the first 10,000 of 25,311".
            ...($total > $cap ? ['X-Truncated' => (string) $total, 'X-Export-Limit' => (string) $cap] : []),
        ]);
    }
}
