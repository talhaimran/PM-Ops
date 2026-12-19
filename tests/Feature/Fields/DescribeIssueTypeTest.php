<?php

use App\Enums\AgentLevel;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;

// Step 11 PR 2 (11-R18): describe_issue_type and GET /api/v1/issue-types/{type}: the type and its live fields as JSON Schema.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [
        ['field' => 'severity', 'required' => true, 'default' => 'S3'],
        ['field' => 'browser_device', 'default' => ['Chrome']],
        ['field' => 'reviewer'],
        ['field' => 'approved', 'default' => true],
        ['field' => 'business_value'],
        ['field' => 'target_launch_date'],
        ['field' => 'design_link'],
        ['field' => 'root_cause'],
        ['field' => 'customer', 'required' => true],
        ['field' => 'environment'],
    ]);
    app(CustomFieldService::class)->archive(field($this->ws, 'environment'), $this->ann);
    [, $this->token] = makeAgent($this->ann, AgentLevel::Read);
    $this->expected = [
        'name' => 'Bug', 'key' => 'bug', 'level' => 0, 'icon' => 'Bug', 'color' => 'coral', 'description_template' => IssueTypeService::BUG_TEMPLATE,
        'schema' => [
            'type' => 'object',
            'properties' => [
                'severity' => ['title' => 'Severity', 'description' => field($this->ws, 'severity')->help, 'type' => 'string', 'enum' => ['S1', 'S2', 'S3', 'S4'], 'default' => 'S3'],
                'browser_device' => ['title' => 'Browser / device', 'description' => field($this->ws, 'browser_device')->help, 'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => ['Chrome', 'Firefox', 'Safari', 'Edge', 'iOS', 'Android']], 'maxItems' => 20, 'uniqueItems' => true, 'default' => ['Chrome']],
                'reviewer' => ['title' => 'Reviewer', 'description' => field($this->ws, 'reviewer')->help, 'type' => 'string', 'format' => 'email'],
                'approved' => ['title' => 'Approved', 'description' => field($this->ws, 'approved')->help, 'type' => 'boolean', 'default' => true],
                'business_value' => ['title' => 'Business value', 'description' => field($this->ws, 'business_value')->help, 'type' => 'number',
                    'minimum' => -999999999999999, 'maximum' => 999999999999999, 'multipleOf' => 0.0001, '$comment' => 'At most 15 digits, up to 4 after the point.'],
                'target_launch_date' => ['title' => 'Target launch date', 'description' => field($this->ws, 'target_launch_date')->help, 'type' => 'string', 'format' => 'date'],
                'design_link' => ['title' => 'Design link', 'description' => field($this->ws, 'design_link')->help, 'type' => 'string', 'format' => 'uri', 'maxLength' => 2048],
                'root_cause' => ['title' => 'Root cause', 'description' => field($this->ws, 'root_cause')->help, 'type' => 'string', 'maxLength' => 20000],
                'customer' => ['title' => 'Customer', 'description' => field($this->ws, 'customer')->help, 'type' => 'string', 'maxLength' => 255],
            ],
            'required' => ['severity', 'customer'],
            'additionalProperties' => false,
        ],
    ];
});

test('MCP describe_issue_type returns the type and its live fields in order as JSON Schema', function () {
    expect(mcpJson($this->token, 'describe_issue_type', ['type' => 'BUG']))->toBe($this->expected)
        ->and(mcpJson($this->token, 'describe_issue_type', ['type' => 'Task'])['schema'])->toBe(['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false]);
});

test('REST GET /api/v1/issue-types/{type} answers the same; an unknown type is a 404 listing the names', function () {
    asToken($this->token)->getJson('/api/v1/issue-types/bug')->assertOk()->assertExactJson(['data' => $this->expected]);
    asToken($this->token)->getJson('/api/v1/issue-types/Nope')->assertNotFound()
        ->assertJsonPath('errors.type.0', 'Unknown type "Nope". Types in this workspace: Initiative, Epic, Story, Task, Bug, Sub-task.');

    $text = asToken($this->token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'describe_issue_type', 'arguments' => ['type' => 'Nope']]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    expect($text)->toContain('Unknown type "Nope". Types in this workspace: Initiative, Epic, Story, Task, Bug, Sub-task.');
});
