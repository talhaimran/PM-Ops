<?php

use App\Services\IssueTypeService;
use App\Support\FieldCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 11 (11-D1, 11-R3): the field library, issue types' fields and typed values, and issue_types.description_template.
 * Every workspace gets the catalog, the built-in defaults on Bug and Story, and Bug's template, as a new one does
 * (FieldCatalog is shared with CustomFieldService::seed). MySQL DDL commits per statement, so up() resumes after a partial run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('custom_fields')) {
            Schema::create('custom_fields', function (Blueprint $table) {
                $table->id();
                $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
                $table->string('key', 40);
                $table->string('name', 40);
                $table->string('type', 12);
                $table->json('options')->nullable();
                $table->string('help', 500)->nullable();
                $table->boolean('catalog')->default(false);
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
                // The columns' collation makes names (and keys) unique per workspace in any case.
                $table->unique(['workspace_id', 'key']);
                $table->unique(['workspace_id', 'name']);
            });
        }
        if (! Schema::hasTable('issue_type_fields')) {
            Schema::create('issue_type_fields', function (Blueprint $table) {
                $table->id();
                $table->foreignId('issue_type_id')->constrained()->cascadeOnDelete();
                $table->foreignId('custom_field_id')->constrained()->cascadeOnDelete();
                $table->unsignedSmallInteger('position')->default(0);
                $table->boolean('required')->default(false);
                $table->json('default')->nullable();
                $table->boolean('on_card')->default(false);
                $table->unique(['issue_type_id', 'custom_field_id']);
            });
        }
        if (! Schema::hasTable('issue_field_values')) {
            Schema::create('issue_field_values', function (Blueprint $table) {
                $table->id();
                $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
                // Restrict: a field with values is archived, never deleted (11-R7).
                $table->foreignId('custom_field_id')->constrained()->restrictOnDelete();
                $table->unsignedTinyInteger('seq')->default(0);
                $table->text('value_text')->nullable();
                $table->decimal('value_number', 20, 4)->nullable();
                $table->date('value_date')->nullable();
                $table->foreignId('value_user_id')->nullable()->constrained('users');
                $table->unique(['issue_id', 'custom_field_id', 'seq']);
                $table->index(['custom_field_id', 'value_number']);
                $table->index(['custom_field_id', 'value_date']);
                $table->index(['custom_field_id', 'value_user_id']);
            });
        }
        if (! Schema::hasColumn('issue_types', 'description_template')) {
            Schema::table('issue_types', fn (Blueprint $table) => $table->text('description_template')->nullable()->after('level'));
        }

        $now = now();
        foreach (DB::table('workspaces')->pluck('id') as $workspace) {
            DB::table('custom_fields')->insertOrIgnore(FieldCatalog::rows($workspace, $now));
        }
        foreach (FieldCatalog::DEFAULTS as $type => $keys) {
            foreach ($keys as $position => $key) {
                DB::table('issue_type_fields')->insertOrIgnoreUsing(['issue_type_id', 'custom_field_id', 'position'], DB::table('issue_types')
                    ->join('custom_fields', fn ($j) => $j->on('custom_fields.workspace_id', '=', 'issue_types.workspace_id')->where('custom_fields.key', $key))
                    ->where('issue_types.key', $type)->select('issue_types.id', 'custom_fields.id', DB::raw((int) $position)));
            }
        }
        DB::table('issue_types')->where('key', 'bug')->whereNull('description_template')->update(['description_template' => IssueTypeService::BUG_TEMPLATE]);
    }

    public function down(): void
    {
        if (Schema::hasTable('issue_field_values') && ($rows = DB::table('issue_field_values')->count())) {
            throw new RuntimeException("Can't roll back: {$rows} custom field values would be lost. Clear them first.");
        }
        if (Schema::hasTable('custom_fields') && ($rows = DB::table('custom_fields')->where('catalog', false)->count())) {
            throw new RuntimeException("Can't roll back: {$rows} own custom fields would be lost. Delete them first.");
        }
        if (Schema::hasTable('custom_fields') && ($changes = $this->changedSinceSeed())) {
            throw new RuntimeException('Rollback refused: '.implode('; ', $changes).'. Undo these first, or they are lost.');
        }
        Schema::dropIfExists('issue_field_values');
        Schema::dropIfExists('issue_type_fields');
        Schema::dropIfExists('custom_fields');
        if (Schema::hasColumn('issue_types', 'description_template')) {
            Schema::table('issue_types', fn (Blueprint $table) => $table->dropColumn('description_template'));
        }
    }

    /**
     * What an Admin changed since up() seeded it, which down() would lose without a word: catalog fields (name,
     * options including removed ones, help, archived), a type's fields, a built-in Bug's template that isn't the seeded one
     * (cleared included), and any other type's template.
     *
     * @return list<string>
     */
    private function changedSinceSeed(): array
    {
        $seeded = collect(FieldCatalog::rows(0, null))->keyBy('key');
        $workspaces = DB::table('workspaces')->pluck('name', 'id');
        $in = fn (int $workspace) => $workspaces->count() > 1 ? " in {$workspaces[$workspace]}" : '';
        $changes = [];
        foreach (DB::table('custom_fields')->where('catalog', true)->orderBy('id')->get() as $f) {
            $s = $seeded[$f->key] ?? null;
            // Loose != on the decoded options: MySQL's JSON may reorder an object's keys.
            if (! $s || $f->name !== $s['name'] || json_decode($f->options ?? 'null', true) != json_decode($s['options'] ?? 'null', true) || $f->help !== $s['help'] || $f->archived_at !== null) {
                $changes[] = 'catalog field '.($s['name'] ?? $f->name).' was edited'.$in($f->workspace_id);
            }
        }
        $bindings = DB::table('issue_type_fields')->join('custom_fields', 'custom_fields.id', '=', 'issue_type_fields.custom_field_id')->orderBy('position')
            ->get(['issue_type_id', 'custom_fields.key', 'position', 'required', 'default', 'on_card'])->groupBy('issue_type_id');
        foreach (DB::table('issue_types')->orderBy('id')->get() as $t) {
            $keys = FieldCatalog::DEFAULTS[$t->key ?? ''] ?? [];
            $want = array_map(fn ($key, $i) => [$key, $i, false, null, false], $keys, array_keys($keys));
            $have = collect($bindings[$t->id] ?? [])->map(fn ($b) => [$b->key, (int) $b->position, (bool) $b->required, $b->default, (bool) $b->on_card])->values()->all();
            if ($have !== $want) {
                $changes[] = "{$t->name}'s fields were changed".$in($t->workspace_id);
            }
            // Every built-in Bug (key 'bug', kept through renames and level changes) got the template from up() or the
            // seed, so anything else there, null included, is a change; other types got none.
            if ($t->key === 'bug' ? $t->description_template !== IssueTypeService::BUG_TEMPLATE : $t->description_template !== null) {
                $changes[] = ($t->key === 'bug' ? "{$t->name}'s description template was changed" : "{$t->name} has a description template").$in($t->workspace_id);
            }
        }

        return $changes;
    }
};
