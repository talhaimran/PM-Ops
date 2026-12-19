<?php

namespace App\Support;

/**
 * Spec 7.6 (11-R3): the predefined catalog, seeded into every workspace off until enabled on a type. Team is left out
 * (11-D3): the built-in Team (`group`) is it. Help doubles as agent guidance.
 */
class FieldCatalog
{
    public const FIELDS = [
        ['group' => 'Bugs', 'key' => 'severity', 'name' => 'Severity', 'type' => 'select', 'options' => ['S1', 'S2', 'S3', 'S4'],
            'help' => 'How bad the bug is. S1: an outage or data loss with no workaround. S2: a major feature is broken. S3: a minor problem with a workaround. S4: cosmetic.'],
        ['group' => 'Bugs', 'key' => 'environment', 'name' => 'Environment', 'type' => 'select', 'options' => ['Production', 'Staging', 'Development'],
            'help' => 'Where the bug was seen.'],
        ['group' => 'Bugs', 'key' => 'browser_device', 'name' => 'Browser / device', 'type' => 'multi_select', 'options' => ['Chrome', 'Firefox', 'Safari', 'Edge', 'iOS', 'Android'],
            'help' => 'Every browser and device the bug happens on.'],
        ['group' => 'Bugs', 'key' => 'root_cause', 'name' => 'Root cause', 'type' => 'long_text',
            'help' => 'Why the bug happened, once it is known. Markdown.'],
        ['group' => 'Bugs', 'key' => 'customer_impact', 'name' => 'Customer impact', 'type' => 'select', 'options' => ['None', 'Some', 'Many', 'All'],
            'help' => 'How many customers this affects.'],
        ['group' => 'Planning', 'key' => 'effort', 'name' => 'Effort', 'type' => 'select', 'options' => ['XS', 'S', 'M', 'L', 'XL'],
            'help' => 'A rough size of the work, from XS (hours) to XL (weeks).'],
        ['group' => 'Planning', 'key' => 'business_value', 'name' => 'Business value', 'type' => 'number',
            'help' => 'How much this is worth to the business; higher is more valuable. Use one scale across the workspace.'],
        ['group' => 'Planning', 'key' => 'risk', 'name' => 'Risk', 'type' => 'select', 'options' => ['Low', 'Medium', 'High'],
            'help' => 'How likely this work is to go wrong or cause problems.'],
        ['group' => 'Planning', 'key' => 'target_launch_date', 'name' => 'Target launch date', 'type' => 'date',
            'help' => 'When this should be live for customers (YYYY-MM-DD).'],
        ['group' => 'Requirements', 'key' => 'acceptance_criteria', 'name' => 'Acceptance criteria', 'type' => 'long_text',
            'help' => 'What must be true for this to count as done, one condition per line. Markdown.'],
        ['group' => 'Requirements', 'key' => 'customer', 'name' => 'Customer', 'type' => 'short_text',
            'help' => 'The customer or account that asked for this.'],
        ['group' => 'Requirements', 'key' => 'requested_by', 'name' => 'Requested by', 'type' => 'user',
            'help' => 'The person who asked for this, by email.'],
        ['group' => 'People', 'key' => 'reviewer', 'name' => 'Reviewer', 'type' => 'user',
            'help' => 'The person who reviews the work, by email.'],
        ['group' => 'People', 'key' => 'qa_owner', 'name' => 'QA owner', 'type' => 'user',
            'help' => 'The person who tests the work, by email.'],
        ['group' => 'Links', 'key' => 'design_link', 'name' => 'Design link', 'type' => 'url',
            'help' => 'A link to the design, starting with https://.'],
        ['group' => 'Links', 'key' => 'spec_document', 'name' => 'Spec / document', 'type' => 'url',
            'help' => 'A link to the spec or another document, starting with https://.'],
        ['group' => 'Status', 'key' => 'approved', 'name' => 'Approved', 'type' => 'checkbox',
            'help' => 'Checked once the work is approved.'],
        ['group' => 'Status', 'key' => 'blocked_reason', 'name' => 'Blocked reason', 'type' => 'short_text',
            'help' => 'Why the work is stuck, while it is.'],
    ];

    /** 11-R3: catalog fields on built-in types at seed (type key => field keys, in order); none required. */
    public const DEFAULTS = ['bug' => ['severity', 'environment'], 'story' => ['acceptance_criteria']];

    /** The catalog group of a catalog field's key ("Bugs"), or null. */
    public static function group(string $key): ?string
    {
        return collect(self::FIELDS)->firstWhere('key', $key)['group'] ?? null;
    }

    /** The custom_fields rows for $workspaceId, options numbered from 1. Shared by the seed and the migration. */
    public static function rows(int $workspaceId, mixed $now): array
    {
        return array_map(fn (array $f) => [
            'workspace_id' => $workspaceId, 'key' => $f['key'], 'name' => $f['name'], 'type' => $f['type'], 'help' => $f['help'], 'catalog' => true,
            'options' => isset($f['options']) ? json_encode(array_map(fn ($name, $i) => ['id' => $i + 1, 'name' => $name], $f['options'], array_keys($f['options']))) : null,
            'created_at' => $now, 'updated_at' => $now,
        ], self::FIELDS);
    }
}
