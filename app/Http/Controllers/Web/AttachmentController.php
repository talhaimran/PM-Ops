<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attachments\StoreAttachmentRequest;
use App\Models\Attachment;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\IssueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Spec 7.8 on the web. Upload answers JSON (the editor inserts the reference without a visit); download is a signed link. */
class AttachmentController extends Controller
{
    public function __construct(private AttachmentService $attachments, private IssueService $issues, private CommentService $comments) {}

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
}
