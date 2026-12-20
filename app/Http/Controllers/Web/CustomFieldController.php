<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fields\SaveFieldRequest;
use App\Models\CustomField;
use App\Policies\FieldPolicy;
use App\Services\CurrentWorkspace;
use App\Services\CustomFieldService;
use App\Support\FieldCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Fields (spec 7.6, 11-R5): the workspace field library, web only and people only; the rules are CustomFieldService's and FieldPolicy's. */
class CustomFieldController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private CustomFieldService $fields) {}

    public function index(): Response
    {
        $workspace = $this->current->get();
        $user = auth()->user();
        Gate::authorize('view', [CustomField::class, $workspace]);
        $usage = $this->fields->usage($workspace, $user);
        $all = $workspace->customFields()->orderBy('name')->get();
        $editable = app(FieldPolicy::class)->editable($user, $workspace, $all->modelKeys());
        $types = $workspace->issueTypes()->orderByDesc('level')->orderBy('id')->with('fields')->get();

        return Inertia::render('Workspaces/Settings/Fields', [
            'fields' => $all->map(fn (CustomField $f) => [
                'id' => $f->id, 'key' => $f->key, 'name' => $f->name, 'type' => $f->type->value, 'options' => $f->options, 'help' => $f->help,
                'catalog' => $f->catalog, 'group' => $f->catalog ? FieldCatalog::group($f->key) : null, 'archived' => $f->archived_at !== null,
                'usage' => $usage[$f->id] ?? ['issues' => 0, 'projects' => 0, 'hidden' => false],
                'types' => $types->filter(fn ($t) => $t->fields->contains('custom_field_id', $f->id))->pluck('name')->values(),
                // FieldPolicy::editable: the update rule for every field in a fixed number of queries.
                'can_edit' => $editable[$f->id],
            ])->values(),
            'limits' => $this->fields->limits($workspace),
            // A suspended or archived workspace can be read, not changed.
            'read_only' => ! $this->current->get()->isWritable(),
        ]);
    }

    public function store(SaveFieldRequest $request): RedirectResponse
    {
        $this->fields->create($this->current->get(), $request->user(), $request->validated());

        return back();
    }

    public function update(SaveFieldRequest $request, int $field): RedirectResponse
    {
        $this->fields->update($this->find($field), $request->user(), $request->validated());

        return back();
    }

    public function archive(int $field): RedirectResponse
    {
        $this->fields->archive($this->find($field), auth()->user());

        return back();
    }

    public function restore(int $field): RedirectResponse
    {
        $this->fields->restore($this->find($field), auth()->user());

        return back();
    }

    public function destroy(int $field): RedirectResponse
    {
        $this->fields->delete($this->find($field), auth()->user());

        return back();
    }

    /** The row, after the person is known to manage fields: a refusal never lists field names to someone who may not see them. */
    private function find(int $id): CustomField
    {
        $workspace = $this->current->get();
        Gate::authorize('view', [CustomField::class, $workspace]);

        return $this->fields->find($workspace, $id);
    }
}
