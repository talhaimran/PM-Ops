<?php

use App\Models\Issue;
use App\Models\User;
use App\Services\VersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;

// 8-R5, 8-R16: the CSV import maps "Fix versions" / "Affects versions" to existing versions only; nothing is created.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $svc = app(VersionService::class);
    $svc->create($this->web, $this->ann, ['name' => '1.0']);
    $svc->create($this->web, $this->ann, ['name' => '1.1']);
    $this->gone = $svc->create($this->web, $this->ann, ['name' => '0.9']);
    $svc->create($this->ops, $this->ann, ['name' => '9.9']);
});

function importCsv($t, string $csv, array $mapping)
{
    $t->actingAs($t->ann)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)]);
    $t->actingAs($t->ann)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => $mapping]);
    $preview = session('import_preview');

    return [$t->actingAs($t->ann)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import'), ['mapping' => $mapping, 'upload' => $preview['upload']]), $preview];
}

const VMAP = ['title' => 0, 'fix_versions' => 1, 'affects_versions' => 2];

test('the headers suggest the mapping and rows import with their versions', function () {
    $csv = "Title,Fix Versions,Affects Version\nOne,\"1.0, 1.1\",1.0\nTwo,1.1,\nThree,,\n";
    $this->actingAs($this->ann)->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', $csv)]);
    $this->actingAs($this->ann)->get(w('/projects/WEB/import'))->assertInertia(fn ($p) => $p->where('upload.mapping.fix_versions', 1)->where('upload.mapping.affects_versions', 2));

    [$response] = importCsv($this, $csv, VMAP);

    $response->assertSessionHasNoErrors();
    $issues = Issue::with(['fixVersions', 'affectsVersions'])->orderBy('number')->get();
    expect($issues->map(fn ($i) => $i->fixVersions->pluck('name')->all())->all())->toBe([['1.0', '1.1'], ['1.1'], []])
        ->and($issues[0]->affectsVersions->pluck('name')->all())->toBe(['1.0']);
});

test('an unknown, archived or other project\'s name is a row error with the list; nothing is imported or created', function () {
    app(VersionService::class)->update($this->gone, $this->ann, ['status' => 'archived']);
    $csv = "Title,Fix,Affects\nOk,1.0,\nBad,9.9,\nOld,0.9,\nNew,,3.0\n";

    [$response, $preview] = importCsv($this, $csv, VMAP);

    expect($preview['errors'])->toBe([
        ['row' => 3, 'message' => 'Unknown versions: 9.9; versions in WEB: 1.0, 1.1.'],
        ['row' => 4, 'message' => '0.9 is archived. Versions you can use: 1.0, 1.1.'],
        ['row' => 5, 'message' => 'Unknown versions: 3.0; versions in WEB: 1.0, 1.1.'],
    ]);
    $response->assertSessionHasErrors('rows');
    expect(Issue::count())->toBe(0)->and($this->web->versions()->count())->toBe(3)->and($this->ops->versions()->count())->toBe(1);
});

test('a version name with a semicolon imports whole; a comma still separates names', function () {
    app(VersionService::class)->create($this->web, $this->ann, ['name' => 'v1;beta']);

    [$response] = importCsv($this, "Title,Fix,Affects\nOne,\"v1;beta, 1.0\",\n", VMAP);

    $response->assertSessionHasNoErrors();
    expect(Issue::with('fixVersions')->sole()->fixVersions->pluck('name')->all())->toBe(['1.0', 'v1;beta']);
});
