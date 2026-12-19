<?php

namespace App\Mcp\Tools\Concerns;

use App\Enums\IssuePriority;
use App\Enums\Resolution;
use Illuminate\Contracts\JsonSchema\JsonSchema;

trait IssueFields
{
    /** Writable issue fields shared by create_issue and update_issue. */
    protected function issueFields(JsonSchema $schema): array
    {
        return [
            'description' => $schema->string()->description('Markdown description. @ plus a project member\'s email mentions and notifies them; @ plus a group\'s handle (e.g. @qa) notifies each of its people who can see the issue. The response may carry `warnings` (`mention_not_member`, `mention_group_hidden`, `mention_rate_limited`).'),
            'type' => $schema->string()->description('A type name or built-in key (task, story, bug, epic, subtask, initiative), any case; an unknown one lists the workspace\'s types. Default Task, or the first type one level below the parent (Sub-task under a Story, Task under an Epic).'),
            'priority' => $schema->string()->enum(IssuePriority::class)->description('Default medium.'),
            'status' => $schema->string()->description('Status name, e.g. "To Do", "In Progress" (a column name works when the column has one status). Case-insensitive.'),
            'resolution' => $schema->string()->enum(Resolution::class)->description('How a Done-category issue ended; only with a Done status (or on an issue already Done). Default done when moving into one. duplicate needs duplicate_of.'),
            'duplicate_of' => $schema->string()->description('Key of the original issue, required with resolution duplicate, e.g. WEB-3.'),
            'assignee' => $schema->string()->nullable()->description('Assignee email (must be a project member); null to unassign.'),
            'group' => $schema->string()->nullable()->description('Team: the name (or handle) of a group on the project (get_project lists them); null to clear. Changing it notifies nobody.'),
            'labels' => $schema->array()->items($schema->string())->description('Label names; replaces the current labels. Labels must exist.'),
            'fix_versions' => $schema->array()->items($schema->string())->description('Names (or ids) of this project\'s versions the fix ships in; replaces the current list, [] clears. Archived versions can\'t be added. list_versions shows them.'),
            'affects_versions' => $schema->array()->items($schema->string())->description('Names (or ids) of this project\'s versions the issue was found in; replaces the current list, [] clears.'),
            'estimate' => $schema->number()->min(0)->max(1000)->nullable()->description('Estimate in the project\'s unit (get_project estimate_unit): story points are whole numbers, hours take halves (2 or 2.5). Not together with that unit\'s own key.'),
            'story_points' => $schema->integer()->min(0)->max(1000)->nullable()->description('Story points, whatever the project\'s unit; prefer estimate.'),
            'estimate_hours' => $schema->number()->min(0)->max(999.5)->nullable()->description('Hours (halves), whatever the project\'s unit; prefer estimate.'),
            'due_date' => $schema->string()->format('date')->nullable()->description('YYYY-MM-DD.'),
            'start_date' => $schema->string()->format('date')->nullable()->description('YYYY-MM-DD; not after due_date.'),
            'parent' => $schema->string()->nullable()->description('Key of the parent issue, exactly one level up (Initiative 2 > Epic 1 > Story/Task/Bug 0 > Sub-task -1), e.g. WEB-3; null to detach. Same project, except an Initiative, which may be in another project. Sub-tasks need one.'),
            'epic' => $schema->string()->nullable()->description('Deprecated: use parent. An epic\'s key, read as parent; not together with parent.'),
            'sprint' => $schema->string()->nullable()->description('Name (or id) of a planned or active sprint; null for the backlog.'),
            'custom_fields' => $schema->object()->description('The issue type\'s custom fields by key, e.g. {"severity": "S1", "browser_device": ["Chrome"], "reviewer": "sam@example.com", "approved": true}. describe_issue_type lists a type\'s fields as JSON Schema (options, formats, required on create). Only the keys sent change; null, [] or false clears one. Changing type drops values of fields the new type lacks: the call is refused with the list until you send confirm: true.'),
        ];
    }
}
