<?php

namespace App\Mcp\Tools;

use App\Http\Resources\AttachmentResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Models\Attachment;
use App\Services\AttachmentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_attachment')]
#[Description('Get an image attachment (JPEG, PNG, GIF, WebP) by id to look at it; ids come from get_issue\'s attachments. Other files (PDF, video, text…) download over REST: GET /api/v1/attachments/{id} with your token.')]
#[IsReadOnly]
class GetAttachment extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, AttachmentService $attachments): Response|ResponseFactory
    {
        $id = $request->validate(['id' => 'required|integer'])['id'];
        $attachment = $attachments->resolve($request->user(), $id)->load(['issue.project', 'user', 'agent.owner']);
        if (! in_array($attachment->mime, Attachment::IMAGES, true)) {
            return Response::error("{$attachment->name} ({$attachment->mime}) is not an image. Download it over REST: GET /api/v1/attachments/{$attachment->id} with your token.");
        }

        // shortcut: the full image goes inline (~4/3 of max_file_mb as base64 JSON); send the thumbnail or cap the size if MCP clients choke.
        return Response::make([
            $this->result("{$attachment->name} on {$attachment->issue->key}.", new AttachmentResource($attachment)),
            Response::image($attachments->contents($attachment), $attachment->mime),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Attachment id, from get_issue\'s attachments.')->required(),
        ];
    }
}
