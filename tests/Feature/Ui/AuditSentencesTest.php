<?php

use Illuminate\Support\Facades\File;

// Every audit action app/ writes needs a sentence in AuditLog.tsx, or the log shows the raw key.
// Reads the literals at the call sites; an action held in a variable is only seen where it is also written literally there.

test('every audit action written in app/ has a sentence on the audit log page', function () {
    $written = collect(File::allFiles(app_path()))->flatMap(function ($file) {
        preg_match_all('/(?:audit->(?:log|system|staff)|forEveryWorkspaceOf|\$audit|\$this->log|auditMember)\([^;]*;/', $file->getContents(), $calls);
        preg_match_all("/'((?!pm\\.)[a-z0-9_]+\\.[a-z_]+)'/", implode("\n", $calls[0]), $actions);

        return preg_grep('/\.id$/', $actions[1], PREG_GREP_INVERT);
    })->unique()->sort()->values();

    preg_match('/const sentences: Record<string, string> = \{(.*?)\n\};/s', file_get_contents(resource_path('js/Pages/Workspaces/Settings/AuditLog.tsx')), $block);
    preg_match_all("/^\\s+'([^']+)':/m", $block[1], $keys);

    expect($written->count())->toBeGreaterThan(80)
        ->and($written->diff($keys[1])->values()->all())->toBe([]);
});
