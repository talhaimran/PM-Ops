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
#[Description('Get an image attachment (JPEG, PNG, GIF, WebP) by id to look at it; ids come from get_issue\'s attachments. Images over 5 MB come back as a 480 px preview (download the full image over REST). Other files (PDF, video, text…) download over REST: GET /api/v1/attachments/{id} with your token.')]
#[IsReadOnly]
class GetAttachment extends Tool
{
    use RespondsWithJson;

    /** Larger images come back as their 480 px thumbnail: many model APIs refuse a bigger image input. */
    private const INLINE_MAX = 5 * 1024 * 1024;

    public function handle(Request $request, AttachmentService $attachments): Response|ResponseFactory
    {
        $id = $request->validate(['id' => 'required|integer'])['id'];
        $attachment = $attachments->resolve($request->user(), $id)->load(['issue.project', 'user', 'agent.owner']);
        if (! in_array($attachment->mime, Attachment::IMAGES, true)) {
            return Response::error("{$attachment->name} ({$attachment->mime}) is not an image. Download it over REST: GET /api/v1/attachments/{$attachment->id} with your token.");
        }

        $rest = "GET /api/v1/attachments/{$attachment->id} with your token.";
        // Decided from the row's size, before any bytes are read.
        $preview = $attachment->size > self::INLINE_MAX;
        if ($preview && ! $attachment->thumb_path) {
            return Response::error("{$attachment->name} is too large to send here. Download it over REST: {$rest}");
        }
        $note = $preview ? " {$attachment->name} is ".number_format(ceil($attachment->size / 1_048_576))." MB; this is a 480 px preview. Download the full image over REST: {$rest}" : '';

        return Response::make([
            $this->result("{$attachment->name} on {$attachment->issue->key}.{$note}", new AttachmentResource($attachment)),
            Response::image($attachments->contents($attachment, $preview), $preview ? 'image/webp' : $attachment->mime),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Attachment id, from get_issue\'s attachments.')->required(),
        ];
    }
}
