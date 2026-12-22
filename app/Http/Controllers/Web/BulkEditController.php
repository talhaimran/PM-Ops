<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Bulk\BulkEditRequest;
use App\Services\BulkEditService;
use App\Services\CurrentWorkspace;
use App\Services\CustomFieldService;
use Illuminate\Http\RedirectResponse;

/** 4-R16, 4-R17: the bulk edit bar on Search and the project list. Web only; each issue is checked on its own in the service. */
class BulkEditController extends Controller
{
    /** Change => how the Undo toast names it. */
    private const NAMES = ['assignee' => 'assignee', 'group' => 'team', 'status' => 'status', 'priority' => 'priority', 'labels_add' => 'labels', 'labels_remove' => 'labels', 'fix_versions_add' => 'fix versions', 'fix_versions_remove' => 'fix versions', 'affects_versions_add' => 'affects versions', 'affects_versions_remove' => 'affects versions', 'sprint' => 'sprint', 'estimate' => 'estimate'];

    public function __construct(private BulkEditService $bulk) {}

    public function preview(BulkEditRequest $request): RedirectResponse
    {
        return back()->with('bulk', ['preview' => $this->bulk->preview($request->user(), $request->selection(), $request->validated('changes'))]);
    }

    public function apply(BulkEditRequest $request): RedirectResponse
    {
        $changes = $request->validated('changes');
        $result = $this->bulk->apply($request->user(), $request->validated('items'), $changes, $request->boolean('confirm'));
        $back = back()->with('bulk', ['result' => ['applied' => $result['applied'], 'skipped' => $result['skipped'], 'unchanged' => $result['unchanged']]]);
        if ($result['refused']) {
            $back->with('warning', $result['refused']);
        }

        return $result['undo'] ? $back->with('undo', [
            'message' => $this->message($changes, count($result['applied'])),
            'method' => 'post',
            'url' => route('bulk-edit.undo'),
            'data' => ['token' => $result['undo']],
        ]) : $back;
    }

    public function undo(BulkEditRequest $request): RedirectResponse
    {
        $result = $this->bulk->undo($request->user(), $request->validated('token'));
        if (! $result['skipped']) {
            return back();
        }
        $total = count($result['applied']) + count($result['skipped']);
        $reasons = collect($result['skipped'])->pluck('reason')->unique()->values();
        // shortcut: names the first five skipped issues, list them all in a dialog if people undo big mixed batches.
        $more = $reasons->count() > 5 ? ' And '.($reasons->count() - 5).' more.' : '';

        return back()->with('warning', 'Undid '.count($result['applied'])." of {$total}. ".$reasons->take(5)->implode(' ').$more);
    }

    private function message(array $changes, int $count): string
    {
        $issues = $count === 1 ? '1 issue' : "{$count} issues";
        if (! empty($changes['delete'])) {
            return "Deleted {$issues}";
        }
        $names = collect(self::NAMES)->only(array_keys($changes))->unique();
        if (isset($changes['custom_fields'])) {
            // 11-R16: the field by its name; apply() already resolved it.
            $names->push(app(CustomFieldService::class)->resolve(app(CurrentWorkspace::class)->get(), (string) array_key_first($changes['custom_fields']))->name);
        }

        return $names->count() === 1 ? "Changed {$names->first()} on {$issues}" : "Changed {$issues}";
    }
}
