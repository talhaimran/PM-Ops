<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Spec 7.8 (6-R3, 6-R9). */
class AttachmentPolicy
{
    public function __construct(private ProjectPolicy $projects) {}

    /** Readers of the issue, now: its project is one they can see (archived too, 5-R3), neither it nor the issue deleted. */
    public function view(User $user, Attachment $attachment): bool
    {
        return ! $attachment->trashed() && $attachment->issue()->visibleTo($user)->exists();
    }

    /** Members, Admins and agents at Write level or above, on a writable project (the caller resolved a live issue). */
    public function create(User $user, Issue $issue): Response
    {
        return $this->projects->contribute($user, $issue->project);
    }

    /** The uploader (a person) or a project Admin, on the web: agents have no delete in step 6. */
    public function delete(User $user, Attachment $attachment): Response
    {
        if ($user->viaToken()) {
            return Response::deny('Agents can\'t delete attachments. Do this in the web app.');
        }
        $project = $attachment->issue->project;
        $allowed = $this->projects->contribute($user, $project);
        if ($allowed->denied()) {
            return $allowed;
        }

        return ($attachment->user_id === $user->id && $attachment->agent_id === null) || $project->roleFor($user)?->canManage()
            ? Response::allow()
            : Response::deny('Only the uploader or a project admin can delete an attachment.');
    }
}
