<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attachments\StoreAttachmentRequest;
use App\Models\Attachment;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\IssueService;
use App\Services\UndoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Spec 7.8 on the web. Upload answers JSON (the editor inserts the reference without a visit); download is a signed link. */
class AttachmentController extends Controller
{
    public function __construct(private AttachmentService $attachments, private IssueService $issues, private CommentService $comments, private UndoService $undo) {}

    public function store(StoreAttachmentRequest $request, string $key): JsonResponse
    {
        $issue = $this->issues->resolve($request->user(), $key);
        Gate::authorize('create', [Attachment::class, $issue]);
        $comment = $request->validated('comment_id') ? $this->comments->resolve($request->user(), (int) $request->validated('comment_id')) : null;
        $file = $request->file('file');
        $attachment = $this->attachments->store($issue, $request->user(), $file, $file->getClientOriginalName(), $comment);

        return response()->json([
            ...$attachment->only(['id', 'name', 'mime', 'size', 'comment_id']),
            'url' => $this->attachments->url($attachment),
            'thumb_url' => $attachment->thumb_path ? $this->attachments->url($attachment, true) : null,
        ], 201);
    }

    /** 6-R9: the signature (route middleware) and, now, a session that can see the issue. Everything else is a plain 404. */
    public function show(Request $request, int $attachment): Response
    {
        try {
            $file = $this->attachments->resolve($request->user(), $attachment);

            return $this->attachments->response($file, $request->boolean('thumb'));
        } catch (ValidationException) {
            abort(404);
        }
    }

    /** 6-R12: soft, with the Undo toast; the uploader or a project Admin, people only (AttachmentPolicy::delete). */
    public function destroy(Request $request, int $attachment): RedirectResponse
    {
        $file = $this->attachments->resolve($request->user(), $attachment);
        Gate::authorize('delete', $file);
        $this->attachments->delete($file, $request->user());

        return back()->with('undo', [
            'message' => "{$file->name} deleted from {$file->issue->key}",
            'method' => 'post',
            'url' => route('attachments.restore', $file->id),
            'data' => ['undo_sig' => $this->undo->attachmentSignature($file, $request->user())],
        ]);
    }

    /** Only the toast's own Undo: its signature binds this attachment, this person and that delete. */
    public function restore(Request $request, int $attachment): RedirectResponse
    {
        $file = $this->attachments->resolve($request->user(), $attachment, deleted: true);
        Gate::authorize('delete', $file);
        $signature = $request->validate(['undo_sig' => ['nullable', 'string', 'max:128']])['undo_sig'] ?? '';
        if (! hash_equals($this->undo->attachmentSignature($file, $request->user()), (string) $signature)) {
            throw ValidationException::withMessages(['undo' => 'This undo is no longer valid. Delete it again and pick Undo.']);
        }
        $this->attachments->restore($file, $request->user());

        return back();
    }
}
