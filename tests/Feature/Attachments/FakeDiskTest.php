<?php

use Illuminate\Support\Facades\Storage;

// Feature tests delete folders by workspace and project id (1, 2…), the ids a dev install uses too: the disk must be a fake.
test('Feature tests run against a faked attachments disk, never storage/app/attachments', function () {
    expect(Storage::disk('attachments')->path(''))->toContain('framework/testing/disks')
        ->and(Storage::disk('attachments')->path(''))->not->toBe(storage_path('app/attachments').DIRECTORY_SEPARATOR);
});
