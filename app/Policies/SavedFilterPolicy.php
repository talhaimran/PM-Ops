<?php

namespace App\Policies;

use App\Models\SavedFilter;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** 4-R11: the owner, and for a shared filter that project's Admins, change or delete it. Callers find it through SavedFilter::visibleTo first. */
class SavedFilterPolicy
{
    public function update(User $user, SavedFilter $filter): Response
    {
        $own = $filter->user_id === $user->id;

        return $own || $filter->project?->roleFor($user)?->canManage()
            ? Response::allow()
            : Response::deny($filter->project ? "Only its owner or an admin of {$filter->project->key} can change this filter." : 'Only its owner can change this filter.');
    }

    public function delete(User $user, SavedFilter $filter): Response
    {
        return $this->update($user, $filter);
    }
}
