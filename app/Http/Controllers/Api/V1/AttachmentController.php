<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attachments\StoreAttachmentRequest;
use App\Http\Resources\AttachmentResource;
use App\Models\Attachment;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\IssueService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Spec 7.8 (6-R15): agents upload and download files; the same service, limits and access check as the web. */
class AttachmentController extends Controller
{
    public function __construct(private AttachmentService $attachments, private IssueService $issues, private CommentService $comments) {}

    /**
     * Attach a file to an issue: multipart/form-data with `file`, and `comment_id` to attach it inline in one of the issue's
     * comments. Write level. Reference it in Markdown as `![name](attachment:ID)` (images) or `[name](attachment:ID)`.
     * Over the plan's file size or storage is 403 `plan_limit`. Images lose their metadata (EXIF, location).
     */
    public function store(StoreAttachmentRequest $request, string $key): AttachmentResource
    {
        $issue = $this->issues->resolve($request->user(), $key);
        Gate::authorize('create', [Attachment::class, $issue]);
        $comment = $request->validated('comment_id') ? $this->comments->resolve($request->user(), (int) $request->validated('comment_id')) : null;
        $file = $request->file('file');

        return new AttachmentResource($this->attachments->store($issue, $request->user(), $file, $file->getClientOriginalName(), $comment)->load(['user', 'agent.owner']));
    }

    /**
     * Download an attachment's bytes (ids come from the issue's `attachments`). Images, video and PDF come with their type,
     * everything else as `application/octet-stream`. 404 when you can't see its issue, or it or its issue was deleted.
     */
    public function show(Request $request, string $attachment): Response
    {
        return $this->attachments->response($this->attachments->resolve($request->user(), $attachment));
    }
}
