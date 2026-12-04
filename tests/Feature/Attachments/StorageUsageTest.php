<?php

use App\Enums\Entitlement;
use App\Enums\WorkspaceRole;
use App\Models\Attachment;
use App\Models\SystemEvent;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\Entitlements;
use App\Services\WorkspaceUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use JsonSchema\Validator;

// Spec 4 and 9 (6-R13, 6-R14): storage in the usage snapshot, the Usage page, the near-limit banner and storage.changed.

const ONE_MB = 1_048_576;

/** @return list<string> the errors of $data against docs/contract/$file */
function storageContractErrors(string $file, mixed $data): array
{
    $validator = new Validator;
    $value = json_decode(json_encode($data));
    $validator->validate($value, (object) ['$ref' => 'file://'.base_path("docs/contract/{$file}")]);

    return array_map(fn ($e) => "{$e['property']}: {$e['message']}", $validator->getErrors());
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->project = makeProject($this->owner, 'WEB');
    $this->issue = makeIssue($this->project, $this->owner);
    // Only the size counts; no file is needed for the sum.
    $this->rows = fn (int ...$sizes) => collect($sizes)->map(fn (int $size) => Attachment::create([
        'workspace_id' => $this->ws->id, 'issue_id' => $this->issue->id, 'user_id' => $this->owner->id, 'via' => 'web',
        'name' => 'f.bin', 'mime' => 'application/octet-stream', 'size' => $size, 'path' => 'x',
    ]));
    $this->usage = app(WorkspaceUsage::class);
});

test('storage_mb is the sum rounded up, in the snapshot, current() and overLimit(); the admin API usage matches the contract', function () {
    expect($this->usage->snapshot($this->ws)['storage_mb'])->toBe(0);
    ($this->rows)(ONE_MB, 1)->first()->delete();

    expect($this->usage->snapshot($this->ws)['storage_mb'])->toBe(2)
        ->and($this->usage->current($this->ws, Entitlement::StorageMb))->toBe(2)
        ->and($this->usage->overLimit($this->ws))->toBe([]);
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '1', 'override');
    expect($this->usage->overLimit($this->ws))->toBe(['storage_mb' => ['allowed' => 1, 'current' => 2]]);

    config(['pm.internal_api_token' => INTERNAL_TOKEN]);
    $usage = internalApi('GET', "workspaces/{$this->ws->id}/usage")->assertOk()->json();
    expect($usage['data']['storage_mb'])->toBe(2)
        ->and(storageContractErrors('admin-api/usage.json', $usage))->toBe([]);
});

test('the Usage page shows storage to Owners and Admins', function () {
    ($this->rows)(3 * ONE_MB);
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '1024', 'override');

    $this->actingAs($this->owner)->get(w('/settings/usage'))->assertInertia(fn (Assert $page) => $page
        ->where('workspaceLimits.3', ['key' => 'storage_mb', 'label' => 'Storage (MB)', 'current' => 3, 'allowed' => 1024]));
});

test('at 90% Owners and Admins see the storage banner, the Billing link for Owners on Cloud; Members never; under 90% nobody', function () {
    config(['pm.billing_url' => 'https://billing.example.test', 'pm.billing_link_secret' => 'billing-secret']);
    $admin = User::factory()->create();
    $this->ws->addMember($admin, WorkspaceRole::Admin);
    $member = User::factory()->create();
    $this->ws->addMember($member, WorkspaceRole::Member);
    $props = fn (User $user) => $this->actingAs($user)->get(w('/dashboard'))->assertOk()->viewData('page')['props'];

    // No storage limit: nothing to warn about.
    ($this->rows)(9 * ONE_MB);
    expect($props($this->owner)['storage'])->toBeNull();

    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '10', 'override');
    ($this->rows)(ONE_MB / 4);
    // 9.25 MB of 10: 92%; under 10 MB the banner shows one decimal, rounded down.
    expect($props($this->owner)['storage'])->toBe(['percent' => 92, 'used_mb' => 9.2, 'allowed_mb' => 10])
        ->and($props($this->owner)['billing']['link'])->not->toBeNull()
        ->and($props($admin)['storage'])->toBe(['percent' => 92, 'used_mb' => 9.2, 'allowed_mb' => 10])
        ->and($props($admin)['billing']['link'])->toBeNull()
        ->and($props($member)['storage'])->toBeNull();

    Attachment::query()->forceDelete();
    ($this->rows)(8 * ONE_MB);
    expect($props($this->owner)['storage'])->toBeNull();
});

test('the banner starts at exactly 90% (bytes compared), not a byte under; used MB is rounded down, so it never reads as the limit while under it', function () {
    $warning = fn () => $this->usage->storageWarning($this->ws, $this->owner);
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '10', 'override');
    // 10 MB × 0.9 = 9 MB = 9,437,184 bytes exactly.
    $row = ($this->rows)(9_437_183)->sole();
    expect($warning())->toBeNull();

    $row->update(['size' => 9_437_184]);
    expect($warning())->toBe(['percent' => 90, 'used_mb' => 9.0, 'allowed_mb' => 10]);

    // The owner's example: 950,000 bytes of 1 MB reads 0.9 MB.
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '1', 'override');
    $row->update(['size' => 950_000]);
    expect($warning())->toBe(['percent' => 90, 'used_mb' => 0.9, 'allowed_mb' => 1]);
    // 96% of 1 MB still reads 0.9, not "1 MB of 1 MB".
    $row->update(['size' => 1_006_633]);
    expect($warning())->toBe(['percent' => 96, 'used_mb' => 0.9, 'allowed_mb' => 1]);

    // 9.99 MB of 10 reads 9.9; 10.5 MB of 11 reads 10 (whole MB from 10 up, also rounded down).
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '10', 'override');
    $row->update(['size' => 10_475_274]);
    expect($warning())->toBe(['percent' => 99, 'used_mb' => 9.9, 'allowed_mb' => 10]);
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '11', 'override');
    $row->update(['size' => 21 * ONE_MB / 2]);
    expect($warning())->toBe(['percent' => 95, 'used_mb' => 10, 'allowed_mb' => 11]);

    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '2000', 'override');
    $row->update(['size' => 1999 * ONE_MB + 1]);
    expect($warning())->toBe(['percent' => 99, 'used_mb' => 1999, 'allowed_mb' => 2000]);
});

test('display reads of the sum take no lock; only the upload\'s room check does', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '10', 'override');
    $locking = function (callable $read): bool {
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $read();

        return collect($sql)->filter(fn ($q) => str_contains($q, 'attachments'))->contains(fn ($q) => str_contains($q, 'lock in share mode') || str_contains($q, 'for share'));
    };

    expect($locking(fn () => $this->usage->snapshot($this->ws)))->toBeFalse()
        ->and($locking(fn () => $this->usage->storageWarning($this->ws, $this->owner)))->toBeFalse()
        ->and($locking(fn () => $this->usage->current($this->ws, Entitlement::StorageMb)))->toBeFalse()
        ->and($locking(fn () => app(AttachmentService::class)->ensureRoom($this->ws, 1)))->toBeTrue();
});

test('storage:report sends storage.changed once per change and nothing while it holds still; it matches storage.json', function () {
    Queue::fake();
    config(['pm.system_events_url' => 'https://platform.example.test/events', 'pm.system_events_secret' => 'events-secret']);
    $quiet = makeWorkspace(User::factory()->create(), 'quiet');
    $sent = fn () => SystemEvent::where('type', 'storage.changed')->orderBy('created_at')->get();

    $this->artisan('storage:report')->assertSuccessful();
    expect($sent())->toHaveCount(0);

    ($this->rows)(ONE_MB + 1);
    $this->artisan('storage:report')->assertSuccessful();
    $this->artisan('storage:report')->assertSuccessful();
    expect($sent())->toHaveCount(1)
        ->and($sent()->sole()->workspace_id)->toBe($this->ws->id)
        ->and($sent()->sole()->payload['usage']['storage_mb'])->toBe(2)
        ->and($sent()->sole()->payload['changes'])->toEqual(['before' => ['storage_mb' => 0], 'after' => ['storage_mb' => 2]])
        ->and(storageContractErrors('events/storage.json', $sent()->sole()->payload))->toBe([]);

    // Purged to nothing: Platform management hears the drop to 0, once.
    $this->travel(1)->hours();
    Attachment::query()->forceDelete();
    $this->artisan('storage:report')->assertSuccessful();
    $this->artisan('storage:report')->assertSuccessful();
    expect($sent())->toHaveCount(2)
        ->and($sent()->last()->payload['changes'])->toEqual(['before' => ['storage_mb' => 2], 'after' => ['storage_mb' => 0]])
        ->and(SystemEvent::where('workspace_id', $quiet->id)->where('type', 'storage.changed')->exists())->toBeFalse();
});
