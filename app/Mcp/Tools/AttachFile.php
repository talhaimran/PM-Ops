<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Attachments\StoreAttachmentRequest;
use App\Http\Resources\AttachmentResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Models\Attachment;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\IssueService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('attach_file')]
#[Description('Attach a file to an issue (or inline in one of its comments, comment_id), sent base64-encoded. Write level. The plan\'s file size and storage limits apply (an error says which); images lose their metadata (EXIF, location). Returns the attachment id: reference it in a description or comment as ![name](attachment:ID) for an image or [name](attachment:ID) for a file. Large files: REST POST /api/v1/issues/{key}/attachments (multipart) avoids base64.')]
class AttachFile extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, IssueService $issues, CommentService $comments, AttachmentService $attachments): Response
    {
        $data = $request->validate([
            'issue' => 'required|string',
            'name' => 'required|string|max:255',
            'content_base64' => 'required|string',
            'comment_id' => (new StoreAttachmentRequest)->rules()['comment_id'],
        ]);
        $issue = $issues->resolve($request->user(), $data['issue']);
        Gate::authorize('create', [Attachment::class, $issue]);
        $comment = ($data['comment_id'] ?? null) ? $comments->resolve($request->user(), (int) $data['comment_id']) : null;
        $attachment = $attachments->storeBase64($issue, $request->user(), $data['content_base64'], $data['name'], $comment);

        return $this->result(
            "Attached {$attachment->name} to {$issue->key} (attachment id {$attachment->id}). Reference it as attachment:{$attachment->id}.",
            new AttachmentResource($attachment->load(['user', 'agent.owner'])),
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description('Issue key, e.g. WEB-12.')->required(),
            'name' => $schema->string()->description('File name with its extension, e.g. screenshot.png.')->required(),
            'content_base64' => $schema->string()->description('The file\'s bytes, base64-encoded (standard alphabet, no "data:" prefix).')->required(),
            'comment_id' => $schema->integer()->description('Attach inline in this comment of the issue (ids from get_issue).'),
        ];
    }
}
