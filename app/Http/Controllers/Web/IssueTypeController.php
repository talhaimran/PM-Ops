<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Fields\PresetRequest;
use App\Http\Requests\Fields\TypeFieldsRequest;
use App\Http\Requests\Fields\TypeTemplateRequest;
use App\Http\Requests\IssueTypes\SaveIssueTypeRequest;
use App\Services\CurrentWorkspace;
use App\Services\FieldValueService;
use App\Services\IssueTypeService;
use App\Support\FieldCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Issue types (spec 7.6, 9-R5): Owners and Admins, web only; the rules are IssueTypeService's. */
class IssueTypeController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private IssueTypeService $types, private FieldValueService $values) {}

    public function index(): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $used = $this->types->usage($workspace);
        $types = $workspace->issueTypes()->orderByDesc('level')->orderBy('id')->get();
        $defs = $this->values->definitions($workspace);
        $counts = $this->values->valueCounts($workspace, auth()->user());
        $ids = $workspace->customFields()->pluck('id', 'key');

        return Inertia::render('Workspaces/Settings/IssueTypes', [
            'types' => $types->map(fn ($t) => [
                'id' => $t->id, 'name' => $t->name, 'key' => $t->key, 'level' => $t->level, 'icon' => $t->icon, 'color' => $t->color, 'issues_count' => $used[$t->id] ?? 0,
                // 11-R9, 11-R19: its live fields in order (defaults as names) and its description template.
                // `values`: live issues of this type holding one, for the remove confirm (11-R9).
                'fields' => array_map(fn ($f) => [...$f, 'values' => $counts[$t->id][$ids[$f['key']]] ?? 0], $defs[$t->id]['fields']), 'description_template' => $defs[$t->id]['template'],
            ])->values(),
            // 11-R3: what a type can add, live fields only; the catalog by group.
            'library' => $workspace->customFields()->live()->orderBy('name')->get()
                ->sortBy(fn ($f) => $f->catalog ? array_search($f->key, array_column(FieldCatalog::FIELDS, 'key')) : PHP_INT_MAX) // catalog order, own fields last (name order)
                ->map(fn ($f) => [
                    'key' => $f->key, 'name' => $f->name, 'type' => $f->type->value, 'catalog' => $f->catalog,
                    'fits_on_card' => $f->type->fitsOnCard(), 'takes_default' => $f->type->takesDefault(),
                    'group' => $f->catalog ? FieldCatalog::group($f->key) : null, 'options' => collect($f->options)->pluck('name')->all(),
                ])->values(),
            // 11-R4: one entry per preset; `added` when a type of that name exists (any case).
            'presets' => collect(IssueTypeService::PRESETS)->map(fn ($p, $key) => [
                'key' => $key, 'name' => $p['name'], 'icon' => $p['icon'], 'added' => $types->contains(fn ($t) => mb_strtolower($t->name) === mb_strtolower($p['name'])),
            ])->values(),
            'icons' => IssueTypeService::ICONS,
            'colors' => IssueTypeService::COLORS,
        ]);
    }

    public function store(SaveIssueTypeRequest $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->create($workspace, $request->user(), $request->validated());

        return back();
    }

    public function update(SaveIssueTypeRequest $request, int $type): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->update($this->types->find($workspace, $type), $request->user(), $request->validated());

        return back();
    }

    public function destroy(int $type): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->delete($this->types->find($workspace, $type), auth()->user());

        return back();
    }

    /** 11-R9: replaces the type's fields (all rows, in order). */
    public function fields(TypeFieldsRequest $request, int $type): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->setFields($this->types->find($workspace, $type), $request->user(), $request->validated()['fields']);

        return back();
    }

    /** 11-R19: the description template; blank clears it. */
    public function template(TypeTemplateRequest $request, int $type): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $this->types->setTemplate($this->types->find($workspace, $type), $request->user(), $request->validated()['description_template'] ?? null);

        return back();
    }

    /** 11-R4: "Add Spike" / "Add Incident". */
    public function preset(PresetRequest $request): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageIssueTypes', $workspace);
        $added = $this->types->addPreset($workspace, $request->user(), $request->validated()['preset']);

        return back()->with($added['left_off'] ? ['warning' => "{$added['type']->name} added. Left off: ".implode(', ', $added['left_off']).'.'] : []);
    }
}
