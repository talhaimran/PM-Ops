<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** 10-R11: one person's board view of one project; written only by BoardService::savePreferences. */
#[Fillable(['user_id', 'project_id', 'swimlanes', 'density'])]
class BoardPreference extends Model
{
    public const SWIMLANES = ['none', 'assignee', 'epic', 'priority'];

    public const DENSITIES = ['comfortable', 'compact'];

    protected $attributes = ['swimlanes' => 'none'];
}
