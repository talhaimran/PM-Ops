<?php

namespace App\Support;

use App\Enums\StatusCategory as C;

/** 5-R7: the built-in starter setups for "New project" (code only; 5-D6 has no saved library). */
class ProjectTemplates
{
    /** @return array<string, array{name: string, columns: array<string, C>, labels: list<string>}> column name => status category */
    public static function all(): array
    {
        return [
            'scrum' => ['name' => 'Scrum software', 'columns' => ['To Do' => C::ToDo, 'In Progress' => C::InProgress, 'In Review' => C::InProgress, 'Done' => C::Done], 'labels' => ['bug', 'feature', 'tech-debt']],
            'kanban' => ['name' => 'Kanban', 'columns' => ['Backlog' => C::ToDo, 'Ready' => C::ToDo, 'In Progress' => C::InProgress, 'Done' => C::Done], 'labels' => ['bug', 'feature']],
            'bugs' => ['name' => 'Bug tracking', 'columns' => ['Open' => C::ToDo, 'Triaged' => C::ToDo, 'In Progress' => C::InProgress, 'Fixed' => C::Done, 'Closed' => C::Done], 'labels' => ['regression', 'crash', 'ui']],
        ];
    }
}
