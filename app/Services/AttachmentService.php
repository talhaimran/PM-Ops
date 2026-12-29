<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Exceptions\PlanLimitReached;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\Workspace;
use App\Policies\ProjectPolicy;
use App\Support\ImageCleaner;
use finfo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Spec 7.8: the one writer of attachments and the one way their bytes leave the app. Files sit on a private disk under
 * {workspace_id}/{project_id}/{uuid} (no user input in the path); the type is sniffed from the stored bytes; images are
 * cleaned (ImageCleaner) before anything is counted. Authorization is the caller's (AttachmentPolicy); store() re-checks
 * what can change meanwhile under the project and workspace row locks.
 */
class AttachmentService
{
    private const MB = 1_048_576;

    public function __construct(private Entitlements $entitlements, private WorkspaceUsage $usage, private ActivityLogger $activity, private ImageCleaner $cleaner, private CurrentWorkspace $current) {}

    /**
     * 6-R8: copy to a temp file, sniff, clean, move to the disk, then (holding the project row, then the workspace row) check
     * the limits and insert. Any failure deletes the stored files. $file is an upload or a temp file's path (MCP); the
     * caller keeps theirs. $comment: uploaded inline in that comment of $issue.
     */
    public function store(Issue $issue, User $actor, UploadedFile|string $file, string $name, ?Comment $comment = null): Attachment
    {
        $issue->loadMissing('project');
        $name = self::cleanName($name);
        if ($comment && $comment->issue_id !== $issue->id) {
            throw ValidationException::withMessages(['comment_id' => "Comment {$comment->id} is not on {$issue->key}. Get the issue to see its comment ids."])->status(404);
        }

        // Over max_file_mb by its raw size: refused before anything is copied or decoded. The locked check on the cleaned
        // bytes below stays the final guard (so an image just over the limit is refused even if cleaning would shrink it).
        $raw = $file instanceof UploadedFile ? (int) $file->getSize() : (int) @filesize($file);
        $workspace = Workspace::findOrFail($issue->project->workspace_id);
        $this->entitlements->ensureCount($workspace, Entitlement::MaxFileMb, (int) ceil($raw / self::MB), 0);

        $tmp = tempnam(sys_get_temp_dir(), 'pm-upload');
        $thumb = null;
        $stored = [];
        try {
            copy($file instanceof UploadedFile ? $file->getRealPath() : $file, $tmp) || throw new RuntimeException('Could not read the upload.');
            try {
                ['mime' => $mime, 'thumb' => $thumb] = $this->cleaner->clean($tmp, (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: 'application/octet-stream');
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['file' => "{$issue->key}: {$name} ".$e->getMessage()]);
            }
            clearstatcache(true, $tmp);
            $size = filesize($tmp);
            $dir = "{$issue->project->workspace_id}/{$issue->project_id}";
            // A disk with 'throw' => false (s3) returns false instead of throwing: without this, a row with no file.
            $put = fn (string $from, string $as) => $this->disk()->putFileAs($dir, new File($from), $as) ?: throw new RuntimeException('Could not store the upload.');
            $path = $stored[] = $put($tmp, (string) Str::uuid());
            $thumbPath = $thumb ? ($stored[] = $put($thumb, Str::uuid().'-thumb')) : null;

            return $this->entitlements->lockedAfter(
                $workspace,
                fn () => Project::whereKey($issue->project_id)->lockForUpdate()->firstOrFail(),
                function (Project $project) use ($issue, $actor, $comment, $workspace, $name, $mime, $size, $path, $thumbPath) {
                    // Changed since the caller's checks: archived, the workspace suspended, the issue or comment deleted.
                    ProjectPolicy::ensureWritable($project);
                    // Held FOR UPDATE by lockedAfter already; read under that lock (a plain read could be an older snapshot).
                    EnsureWorkspaceWritable::lockShared($workspace->id);
                    Issue::whereKey($issue->id)->sharedLock()->exists()
                        || throw ValidationException::withMessages(['issue' => "{$issue->key} was deleted."])->status(404);
                    if ($comment && ! Comment::whereKey($comment->id)->sharedLock()->exists()) {
                        throw ValidationException::withMessages(['comment_id' => "Comment {$comment->id} was deleted."])->status(404);
                    }
                    $this->ensureFileSize($workspace, $issue, $name, $size);
                    $this->ensureRoom($workspace, $size);

                    $attachment = Attachment::create([
                        'workspace_id' => $workspace->id, 'issue_id' => $issue->id, 'comment_id' => $comment?->id,
                        ...collect(ActivityLogger::attribution($actor))->only(['user_id', 'agent_id', 'via'])->all(),
                        'name' => $name, 'mime' => $mime, 'size' => $size, 'path' => $path, 'thumb_path' => $thumbPath,
                    ]);
                    // 6-R11: a notify trigger; the issue's version doesn't move (like reactions).
                    $this->activity->log($issue, $actor, 'attached', [
                        'attachment' => ['from' => null, 'to' => $name, 'id' => $attachment->id, 'size' => $size],
                        ...($comment ? ['comment_id' => $comment->id] : []),
                    ]);

                    return $attachment;
                },
            );
        } catch (Throwable $e) {
            // shortcut: a crash between the move and the insert leaves an orphan file; add a sweep if it shows up.
            $stored && $this->deleteOrWarn(fn () => $this->disk()->delete($stored), 'Files of a failed upload were not deleted.', ['paths' => $stored]);

            throw $e;
        } finally {
            @unlink($tmp);
            $thumb && @unlink($thumb);
        }
    }

    /**
     * 6-R15 (MCP attach_file): the decoded size is worked out from the length and checked against the limits before
     * anything is decoded (so an oversized payload never doubles in memory); then a strict decode into a private temp
     * file, which store() takes and which is always removed.
     */
    public function storeBase64(Issue $issue, User $actor, string $base64, string $name, ?Comment $comment = null): Attachment
    {
        $issue->loadMissing('project');
        // Line-wrapped base64 (\r\n, \t, spaces) is counted without its whitespace and padding, with no copy of the string
        // until it passes. store() checks the real bytes again.
        $space = ["\r", "\n", "\t", ' '];
        $chars = strlen($base64) - array_sum(array_map(fn ($c) => substr_count($base64, $c), $space));
        $bytes = intdiv($chars * 3, 4) - substr_count(substr(rtrim(substr($base64, -8), "\r\n\t "), -2), '=');
        $workspace = Workspace::findOrFail($issue->project->workspace_id);
        $this->entitlements->ensureCount($workspace, Entitlement::MaxFileMb, (int) ceil($bytes / self::MB), 0);
        $this->ensureFileSize($workspace, $issue, self::cleanName($name), $bytes, 'content_base64');

        $data = base64_decode(str_replace($space, '', $base64), true);
        if ($data === false) {
            throw ValidationException::withMessages(['content_base64' => 'content_base64 is not valid base64. Send the file\'s bytes base64-encoded (standard alphabet), without a "data:" prefix.']);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'pm-b64');
        try {
            file_put_contents($tmp, $data) === strlen($data) || throw new RuntimeException('Could not write the upload.');
            unset($data);

            return $this->store($issue, $actor, $tmp, $name, $comment);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * 6-R16, step one of a clone: copies each file (and thumbnail) to a new uuid path beside the original, outside every lock.
     * Returns old attachment id => new paths; a failure deletes what was copied. The clone's transaction then calls copy().
     * shortcut: a crash after this and before the commit leaves orphan files (as store()).
     *
     * @param  iterable<Attachment>  $attachments
     * @return array<int, array{path: string, thumb_path: ?string}>
     */
    public function copyFiles(iterable $attachments): array
    {
        $copied = [];
        try {
            foreach ($attachments as $a) {
                $copy = fn (string $from, string $suffix = '') => tap(dirname($from).'/'.Str::uuid().$suffix, fn ($to) => $this->disk()->copy($from, $to) || throw new RuntimeException("Could not copy {$from}."));
                $copied[$a->id] = ['path' => $copy($a->path), 'thumb_path' => null];
                $a->thumb_path && $copied[$a->id]['thumb_path'] = $copy($a->thumb_path, '-thumb');
            }
        } catch (Throwable $e) {
            $this->discard($copied);

            throw $e;
        }

        return $copied;
    }

    /** Deletes files made by copyFiles() that no row took. */
    public function discard(array $copied): void
    {
        $paths = collect($copied)->flatMap(fn ($c) => [$c['path'], $c['thumb_path']])->filter()->values()->all();
        $paths && $this->deleteOrWarn(fn () => $this->disk()->delete($paths), 'Copied attachment files were not deleted.', ['paths' => $paths]);
    }

    /**
     * 6-R16, inside the clone's transaction (the caller holds the workspace row and checked ensureRoom): a row per file of
     * $from's live $attachments for its copy $to, on the paths copyFiles() made, uploaded by $actor; then `attachment:OLD`
     * in $to's description becomes `attachment:NEW` (only for these files). No `attached` activity (the clone's `created` one
     * carries the count). Returns old id => new id.
     *
     * @param  iterable<Attachment>  $attachments
     * @param  array<int, array{path: string, thumb_path: ?string}>  $files
     * @return array<int, int>
     */
    public function copy(iterable $attachments, Issue $to, User $actor, array $files): array
    {
        $ids = [];
        foreach ($attachments as $a) {
            $ids[$a->id] = Attachment::create([
                'workspace_id' => $a->workspace_id, 'issue_id' => $to->id,
                ...collect(ActivityLogger::attribution($actor))->only(['user_id', 'agent_id', 'via'])->all(),
                'name' => $a->name, 'mime' => $a->mime, 'size' => $a->size, ...$files[$a->id],
            ])->id;
        }
        if ($ids && $to->description !== null) {
            $text = preg_replace_callback('/\battachment:(\d+)/i', fn ($m) => isset($ids[(int) $m[1]]) ? "attachment:{$ids[(int) $m[1]]}" : $m[0], $to->description);
            if ($text !== $to->description) {
                Issue::whereKey($to->id)->update(['description' => $text]);
                $to->description = $text;
            }
        }

        return $ids;
    }

    /**
     * The file's path on the disk, for the project export's zip.
     * shortcut: local disk only (Storage::path); copy S3 files to a temp file when Cloud deploys (6-D1).
     */
    public function path(Attachment $attachment): string
    {
        return $this->disk()->path($attachment->path);
    }

    /** The stored bytes, or its thumbnail's (MCP get_attachment's images); the caller checked access (resolve()) and that a thumbnail exists. */
    public function contents(Attachment $attachment, bool $thumb = false): string
    {
        return $this->disk()->get($thumb ? $attachment->thumb_path : $attachment->path);
    }

    /** 6-R4: over max_file_mb is the plan limit; with no entitlement row, the server's ceiling (a 422). Cleaned bytes count. */
    private function ensureFileSize(Workspace $workspace, Issue $issue, string $name, int $bytes, string $field = 'file'): void
    {
        $allowed = $this->entitlements->get($workspace, Entitlement::MaxFileMb);
        if ($allowed !== null && $bytes > $allowed * self::MB) {
            throw new PlanLimitReached(Entitlement::MaxFileMb, $allowed, (int) ceil($bytes / self::MB));
        }
        $ceiling = (int) config('pm.attachment_max_mb');
        if ($allowed === null && $bytes > $ceiling * self::MB) {
            throw ValidationException::withMessages([$field => "{$issue->key}: {$name} is ".ceil($bytes / self::MB)." MB; files can be at most {$ceiling} MB."]);
        }
    }

    /**
     * 6-R4: refuses $bytes more when they'd take the workspace past storage_mb (bytes compared, MB reported, used rounded up).
     * Call inside the workspace row lock (Entitlements::locked/lockedAfter), which logs the refusal.
     */
    public function ensureRoom(Workspace $workspace, int $bytes): void
    {
        $allowed = $this->entitlements->get($workspace, Entitlement::StorageMb);
        if ($allowed === null) {
            return;
        }
        $used = $this->usage->storageBytes($workspace, lock: true);
        if ($used + $bytes > $allowed * self::MB) {
            throw new PlanLimitReached(Entitlement::StorageMb, $allowed, (int) ceil($used / self::MB));
        }
    }

    /**
     * $id among the attachments of issues $viewer can see now (not deleted, nor their issue), or the 404 any other id gets.
     * Archived projects stay readable (5-R3). $deleted: only a deleted one (for its restore).
     */
    public function resolve(User $viewer, int|string $id, bool $deleted = false): Attachment
    {
        $attachment = ctype_digit((string) $id) ? Attachment::whereKey($id)->when($deleted, fn ($q) => $q->onlyTrashed())->whereHas('issue', fn ($q) => $q->visibleTo($viewer))->first() : null;
        if (! $attachment) {
            throw ValidationException::withMessages(['attachment' => "Attachment {$id} was not found. Get the issue to see its attachments."])->status(404);
        }

        return $attachment;
    }

    /** 6-R12: soft, so it still counts toward storage until the purge; the caller authorized it (AttachmentPolicy::delete). */
    public function delete(Attachment $attachment, User $actor): void
    {
        $this->lifecycle($attachment, $actor, delete: true);
    }

    /** Undo of delete(): the row never stopped counting, so no storage check. Refused if its issue was deleted meanwhile. */
    public function restore(Attachment $attachment, User $actor): void
    {
        $this->lifecycle($attachment, $actor, delete: false);
    }

    /**
     * Holding the project row (so an archive in between can't slip past the check), then the attachment's; a second click
     * that finds it already deleted (or restored) changes nothing. 6-R11: no notification, no version bump.
     */
    private function lifecycle(Attachment $attachment, User $actor, bool $delete): void
    {
        $issue = $attachment->issue;
        DB::transaction(function () use ($attachment, $actor, $delete, $issue) {
            ProjectPolicy::lockWritable($issue->project_id, forUpdate: true);
            Issue::whereKey($issue->id)->sharedLock()->exists()
                || throw ValidationException::withMessages(['attachment' => "{$issue->key} was deleted. Restore it first."])->status(404);
            $row = Attachment::withTrashed()->whereKey($attachment->id)->lockForUpdate()->firstOrFail();
            if ($row->trashed() === $delete) {
                return;
            }
            $delete ? $row->delete() : $row->restore();
            $attachment->setRawAttributes($row->getAttributes(), true);
            $this->activity->log($issue, $actor, $delete ? 'attachment_deleted' : 'attachment_restored', [
                'attachment' => ['from' => $delete ? $row->name : null, 'to' => $delete ? null : $row->name, 'id' => $row->id],
            ]);
        });
    }

    /**
     * Purges $attachments for good: rows now, files once the transaction commits (a rollback keeps them). Call it before
     * anything that would delete the rows by cascade (an issue's force delete).
     *
     * @param  iterable<Attachment>  $attachments
     */
    public function forget(iterable $attachments): void
    {
        $attachments = collect($attachments);
        if ($attachments->isEmpty()) {
            return;
        }
        $ids = $attachments->pluck('id')->all();
        $paths = $attachments->flatMap(fn (Attachment $a) => [$a->path, $a->thumb_path])->filter()->values()->all();
        Attachment::withTrashed()->whereKey($ids)->forceDelete();
        // shortcut: a failed delete leaves the file and storage undercounts; add a sweep/retry if the warning shows up.
        DB::afterCommit(fn () => $this->deleteOrWarn(fn () => $this->disk()->delete($paths), 'Attachment files were not deleted.', ['attachments' => $ids, 'paths' => $paths]));
    }

    /** A deleted project's or workspace's folder (rows go by cascade), once the transaction commits; orphan files go with it. */
    public function forgetFolder(Project|Workspace $of): void
    {
        $folder = $of instanceof Project ? "{$of->workspace_id}/{$of->id}" : (string) $of->id;
        // shortcut: a failed delete leaves the files (the rows are gone); add a sweep/retry if the warning shows up.
        DB::afterCommit(fn () => $this->deleteOrWarn(fn () => $this->disk()->deleteDirectory($folder), 'Attachment folder was not deleted.', ['folder' => $folder]));
    }

    /**
     * Runs after commit, when the rows are already gone, or while another error is on its way out: a false return and a throw
     * (the disk has 'throw' => true) log the same warning and never reach the caller (a web delete that happened, the rest of
     * issues:purge) or replace that error.
     */
    private function deleteOrWarn(callable $delete, string $message, array $context): void
    {
        try {
            $delete() || Log::warning($message, $context);
        } catch (Throwable $e) {
            Log::warning($message, [...$context, 'exception' => $e::class.': '.$e->getMessage()]);
        }
    }

    /** 6-R9: the web link, signed for pm.attachment_link_minutes and relative to this host. Access is checked again on use. */
    public function url(Attachment $attachment, bool $thumb = false): string
    {
        return URL::temporarySignedRoute('attachments.show', now()->addMinutes((int) config('pm.attachment_link_minutes')),
            ['workspace' => $this->current->id() === $attachment->workspace_id ? $this->current->get()->slug : Workspace::whereKey($attachment->workspace_id)->value('slug'),
                'attachment' => $attachment->id, ...($thumb ? ['thumb' => 1] : [])], absolute: false);
    }

    /**
     * 6-R6: the file (or its thumbnail). Allowlisted types inline with their sniffed type, everything else an octet-stream
     * download; never sniffable, cached privately, sandboxed (PDF without sandbox, which breaks browser PDF viewers).
     */
    public function response(Attachment $attachment, bool $thumb = false): Response
    {
        $path = $thumb ? $attachment->thumb_path : $attachment->path;
        if ($path === null) {
            throw ValidationException::withMessages(['attachment' => "Attachment {$attachment->id} has no thumbnail."])->status(404);
        }
        $mime = $thumb ? 'image/webp' : $attachment->mime;
        $inline = in_array($mime, Attachment::INLINE, true);
        $name = $thumb ? pathinfo($attachment->name, PATHINFO_FILENAME).'.webp' : $attachment->name;
        // Symfony refuses non-ASCII, "%", "/" and "\" in the fallback; a name with no ASCII spelling (照片, 📄.pdf) falls back to "file".
        $fallback = preg_replace('/[^\x20-\x7e]|[%\/\\\\]/', '_', Str::ascii($name));
        $fallback = $fallback === '' || str_starts_with($fallback, '.') ? 'file'.$fallback : $fallback;
        $headers = [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name, $fallback),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=600',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => $mime === 'application/pdf' ? "default-src 'none'" : "default-src 'none'; sandbox",
        ];
        $disk = $this->disk();

        // Local: a BinaryFileResponse, which answers Range requests (206) so videos can seek. Elsewhere a stream (6-D1 shortcut).
        return config('filesystems.disks.'.config('pm.attachment_disk').'.driver') === 'local'
            ? new BinaryFileResponse($disk->path($path), 200, $headers, false)
            : $disk->response($path, $name, $headers);
    }

    /**
     * 6-R5: no control or bidi-override characters, no "/" or "\", no leading dots, whitespace collapsed, at most 200
     * characters with the extension kept; empty is "file".
     */
    public static function cleanName(string $name): string
    {
        $name = preg_replace('/[\p{Cc}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{061C}\/\\\\]/u', '', mb_scrub($name, 'UTF-8'));
        $name = trim(preg_replace('/^[\s.]+/u', '', preg_replace('/\s+/u', ' ', $name)));
        if (mb_strlen($name) > 200) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $ext = $ext !== '' && mb_strlen($ext) <= 20 ? '.'.$ext : '';
            $name = rtrim(mb_substr($name, 0, 200 - mb_strlen($ext))).$ext;
        }

        return $name === '' ? 'file' : $name;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk(config('pm.attachment_disk'));
    }
}
