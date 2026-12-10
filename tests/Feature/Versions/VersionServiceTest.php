<?php

use App\Enums\VersionStatus;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Version;
use App\Services\VersionService;
use Illuminate\Validation\ValidationException;

// Spec 7.7 (8-R1, 8-R4): a version belongs to one project; status moves only as 8-R4 says.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
});

test('create makes an unreleased version and writes an audit row', function () {
    $v = $this->svc->create($this->project, $this->ann, ['name' => '  1.0 ', 'description' => 'First', 'start_date' => '2026-01-01', 'release_date' => '2026-02-01']);

    expect($v->name)->toBe('1.0')->and($v->status)->toBe(VersionStatus::Unreleased)->and($v->released_at)->toBeNull()
        ->and(AuditLog::where('action', 'version.created')->sole()->target_label)->toBe('1.0');
});

test('names are unique per project in any case, and never hold a comma', function () {
    $this->svc->create($this->project, $this->ann, ['name' => 'Beta']);
    $this->svc->create($this->ops, $this->ann, ['name' => 'Beta']);

    expect(fn () => $this->svc->create($this->project, $this->ann, ['name' => ' beta']))->toThrow(ValidationException::class, 'already has a version')
        ->and(fn () => $this->svc->create($this->project, $this->ann, ['name' => '1,0']))->toThrow(ValidationException::class, 'comma')
        ->and(fn () => $this->svc->create($this->project, $this->ann, ['name' => '1/2']))->toThrow(ValidationException::class, 'slash');
});

test('the release date can not be before the start date', function () {
    expect(fn () => $this->svc->create($this->project, $this->ann, ['name' => '1.0', 'start_date' => '2026-03-01', 'release_date' => '2026-02-01']))
        ->toThrow(ValidationException::class, 'The release date must be on or after the start date.');
    $v = $this->svc->create($this->project, $this->ann, ['name' => '1.1', 'start_date' => '2026-03-01']);

    expect(fn () => $this->svc->update($v, $this->ann, ['release_date' => '2026-01-01']))->toThrow(ValidationException::class, 'on or after');
});

test('update renames, archives, restores and unreleases; it never releases', function () {
    $v = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);

    expect(fn () => $this->svc->update($v, $this->ann, ['status' => 'released']))->toThrow(ValidationException::class, 'Release');
    $v = $this->svc->update($v, $this->ann, ['name' => '1.0.1', 'description' => 'x']);
    expect($v->fresh()->name)->toBe('1.0.1');

    $v = $this->svc->update($v, $this->ann, ['status' => 'archived']);
    expect($v->status)->toBe(VersionStatus::Archived);
    $v = $this->svc->update($v, $this->ann, ['status' => 'unreleased']);
    expect($v->status)->toBe(VersionStatus::Unreleased);

    // A released one: archive and restore go back to released; unrelease clears released_at and keeps the date.
    $v->forceFill(['status' => VersionStatus::Released, 'released_at' => now(), 'release_date' => '2026-05-05'])->save();
    $v = $this->svc->update($v, $this->ann, ['status' => 'archived']);
    $v = $this->svc->update($v, $this->ann, ['status' => 'unreleased']);
    expect($v->status)->toBe(VersionStatus::Released);
    $v = $this->svc->update($v, $this->ann, ['status' => 'unreleased']);
    expect($v->status)->toBe(VersionStatus::Unreleased)->and($v->released_at)->toBeNull()->and($v->release_date->toDateString())->toBe('2026-05-05');

    expect(AuditLog::where('action', 'like', 'version.%')->orderBy('id')->pluck('action')->all())
        ->toBe(['version.created', 'version.updated', 'version.archived', 'version.restored', 'version.archived', 'version.restored', 'version.updated']);
    expect(AuditLog::where('action', 'version.updated')->first()->metadata)->toMatchArray(['before' => ['name' => '1.0'], 'after' => ['name' => '1.0.1']]);
});

test('resolve finds by name or id in this project only', function () {
    $a = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $other = $this->svc->create($this->ops, $this->ann, ['name' => '9.9']);

    expect($this->svc->resolve($this->project, '1.0')->is($a))->toBeTrue()
        ->and($this->svc->resolve($this->project, (string) $a->id)->is($a))->toBeTrue()
        ->and($this->svc->resolve($this->project, $a->id)->is($a))->toBeTrue();
    try {
        $this->svc->resolve($this->project, (string) $other->id);
        $this->fail('found a version of another project');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(404)->and(json_encode($e->errors()))->toContain('1.0')->not->toContain('9.9');
    }
    $this->svc->update($a, $this->ann, ['status' => 'archived']);
    expect(fn () => $this->svc->resolve($this->project, '1.0', usable: true))->toThrow(ValidationException::class, 'archived');
});

test('resolveIds maps names and ids, refuses unknown and archived, keeps archived already on the issue or on undo', function () {
    $v1 = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $v2 = $this->svc->create($this->project, $this->ann, ['name' => '1.1']);
    $old = $this->svc->create($this->project, $this->ann, ['name' => '0.9']);
    $this->svc->create($this->ops, $this->ann, ['name' => '9.9']);
    $this->svc->update($old, $this->ann, ['status' => 'archived']);

    expect($this->svc->resolveIds($this->project, ['1.0', (string) $v2->id, '1.0'], null, false))->toBe([$v1->id, $v2->id])
        ->and($this->svc->resolveIds($this->project, [], null, false))->toBe([]);
    expect(fn () => $this->svc->resolveIds($this->project, ['9.9'], null, false))->toThrow(ValidationException::class, 'Unknown versions: 9.9; versions in WEB: ')
        ->and(fn () => $this->svc->resolveIds($this->project, ['0.9'], null, false))->toThrow(ValidationException::class, '0.9 is archived. Versions you can use: 1.0, 1.1.');
    expect($this->svc->resolveIds($this->project, ['0.9'], null, true))->toBe([$old->id]);

    $issue = makeIssue($this->project, $this->ann);
    $issue->fixVersions()->attach($old->id);
    expect($this->svc->resolveIds($this->project, ['0.9', '1.0'], $issue, false))->toBe([$old->id, $v1->id]);
});

test('usable puts unreleased first and leaves archived out', function () {
    $a = $this->svc->create($this->project, $this->ann, ['name' => 'a']);
    $b = $this->svc->create($this->project, $this->ann, ['name' => 'b']);
    $c = $this->svc->create($this->project, $this->ann, ['name' => 'c']);
    $a->forceFill(['status' => VersionStatus::Released, 'released_at' => now()])->save();
    $this->svc->update($c, $this->ann, ['status' => 'archived']);

    expect($this->project->versions()->usable()->pluck('name')->all())->toBe(['b', 'a']);
});

test('the audit row shows before and after of a changed field for the audit log page', function () {
    $v = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $this->svc->update($v, $this->ann, ['name' => '1.1']);

    expect(AuditLog::where('action', 'version.updated')->sole()->metadata)->toMatchArray(['before' => ['name' => '1.0'], 'after' => ['name' => '1.1']]);
});

test('the audit row keeps a flag for a changed description, never the text', function () {
    $v = $this->svc->create($this->project, $this->ann, ['name' => '1.0', 'description' => 'old text']);
    $this->svc->update($v, $this->ann, ['description' => 'new text', 'name' => '1.1']);

    $meta = AuditLog::where('action', 'version.updated')->sole()->metadata;
    expect($meta)->toMatchArray(['before' => ['name' => '1.0'], 'after' => ['name' => '1.1'], 'description_changed' => true])
        ->and(json_encode($meta))->not->toContain('old text')->not->toContain('new text');
});
