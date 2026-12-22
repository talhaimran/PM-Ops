<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 3-R16: a write found its workspace suspended or archived under the workspace row lock (EnsureWorkspaceWritable::lockShared),
 * after the request-time check let it in. The same answer as the middleware: REST gets its {error, message} 403, the web
 * goes back with the notice. An AuthorizationException, so MCP tools return the message as a tool error.
 *
 * @param  array{error: string, message: string}  $refusal
 */
class WorkspaceNotWritable extends AuthorizationException
{
    public function __construct(public readonly array $refusal)
    {
        parent::__construct($refusal['message']);
    }

    public function render(Request $request): Response
    {
        return $request->is('api/*') || $request->expectsJson()
            ? response()->json($this->refusal, 403)
            : back()->with('warning', $this->getMessage());
    }
}
