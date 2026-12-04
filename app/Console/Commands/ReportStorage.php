<?php

namespace App\Console\Commands;

use App\Models\SystemEvent;
use App\Models\Workspace;
use App\Services\SystemEventService;
use App\Services\WorkspaceUsage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('storage:report')]
#[Description('Send storage.changed for each workspace whose storage MB differs from the last one sent (spec 9, hourly)')]
class ReportStorage extends Command
{
    /**
     * 6-R14: "the last one sent" is the newest storage.changed row's usage snapshot; none sent counts as 0.
     * shortcut: one query per workspace that has attachments or was sent one; batch it when there are thousands.
     */
    public function handle(SystemEventService $events, WorkspaceUsage $usage): int
    {
        if (! SystemEventService::enabled()) {
            return self::SUCCESS;
        }
        $ids = DB::table('attachments')->distinct()->pluck('workspace_id')
            ->merge(SystemEvent::where('type', 'storage.changed')->distinct()->pluck('workspace_id'))->unique();
        $sent = 0;

        foreach (Workspace::whereIn('id', $ids)->orderBy('id')->get() as $workspace) {
            $before = (int) SystemEvent::where('workspace_id', $workspace->id)->where('type', 'storage.changed')
                ->latest()->latest('id')->toBase()->value('payload->usage->storage_mb');
            $after = $usage->storageMb($workspace);
            if ($after !== $before) {
                $sent += (int) (bool) $events->record('storage.changed', $workspace, ['changes' => ['before' => ['storage_mb' => $before], 'after' => ['storage_mb' => $after]]]);
            }
        }
        $this->info("Sent {$sent} storage.changed events.");

        return self::SUCCESS;
    }
}
