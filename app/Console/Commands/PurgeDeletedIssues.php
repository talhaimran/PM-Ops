<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Issue;
use App\Services\AttachmentService;
use App\Services\AuditLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('issues:purge')]
#[Description('Delete for good the issues, comments and attachments (with their files) that were soft-deleted more than 30 days ago')]
class PurgeDeletedIssues extends Command
{
    public const DAYS = 30;

    public function handle(AuditLogger $audit, AttachmentService $attachments): int
    {
        $before = now()->subDays(self::DAYS);
        $issues = 0;

        // eachById, not each: rows are deleted while paging, and offset paging would skip every other page.
        // Level −1 children go with their parent (9-R9), so a row may already be gone when its turn comes.
        Issue::onlyTrashed()->where('deleted_at', '<', $before)->with('project')->eachById(function (Issue $issue) use (&$issues, $audit, $attachments) {
            DB::transaction(function () use (&$issues, $audit, $attachments, $issue) {
                // Audit row first: its workspace FK takes the workspace row, which comes before child rows (an upload's order).
                // E8: the audit log by key only; the title goes with the issue.
                $audit->system('issue.purged', $issue, $issue->project->workspace()->first(), ['deleted_at' => $issue->deleted_at->toIso8601String()]);
                $subtasks = Issue::withTrashed()->where('parent_id', $issue->id)->subtaskLevel()->pluck('id');
                // 6-R12: its and its level −1 children's attachments, which the cascade would drop without their files.
                $attachments->forget(Attachment::withTrashed()->whereIn('issue_id', [$issue->id, ...$subtasks])->get());
                // Other children stay, with no parent. Cleared here rather than by the keys' SET NULL, which MySQL refuses
                // for some multi-row cascades on issues (error 6575, too many tables).
                Issue::withTrashed()->where('parent_id', $issue->id)->whereKeyNot($subtasks)->toBase()->update(['parent_id' => null]);
                Issue::withTrashed()->where('epic_id', $issue->id)->toBase()->update(['epic_id' => null]);
                Issue::withTrashed()->whereKey($subtasks)->forceDelete();
                $issues += (int) $issue->forceDelete();
            });
        });
        $comments = Comment::onlyTrashed()->where('deleted_at', '<', $before)->forceDelete();
        // 6-R12: attachments deleted on their own; forget() takes each page's files after its rows.
        $files = 0;
        Attachment::onlyTrashed()->where('deleted_at', '<', $before)->chunkById(200, function ($rows) use (&$files, $attachments) {
            $attachments->forget($rows);
            $files += $rows->count();
        });

        $this->info("Purged {$issues} issues, {$comments} comments and {$files} attachments deleted before {$before->toDateString()}.");

        return self::SUCCESS;
    }
}
