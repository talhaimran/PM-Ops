<?php

namespace App\Policies;

use App\Models\Dashboard;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** 10-R13 (the 4-R11 rule): the owner, and for a shared dashboard that project's Admins, change or delete it. Callers find it through Dashboard::visibleTo first. */
class DashboardPolicy
{
    public function update(User $user, Dashboard $dashboard): Response
    {
        return $dashboard->user_id === $user->id || $dashboard->project?->roleFor($user)?->canManage()
            ? Response::allow()
            : Response::deny($dashboard->project ? "Only its owner or an admin of {$dashboard->project->key} can change this dashboard." : 'Only its owner can change this dashboard.');
    }

    public function delete(User $user, Dashboard $dashboard): Response
    {
        return $this->update($user, $dashboard);
    }
}
