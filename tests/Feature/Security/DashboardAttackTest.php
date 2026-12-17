<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\DashboardService;
use Illuminate\Support\Facades\DB;

// 10-R13, 10-R15, Review Focus 2: a dashboard is found only through Dashboard::visibleTo (another project's or another
// workspace's id answers like a missing one), only its owner or the project's Admins change it, and an agent reads only
// its owner's dashboards and those shared in its projects, with widget data limited to them.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Ops');
    $this->bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    makeIssue($this->ops, $this->ann, ['title' => 'OPS-SECRET issue', 'assignee' => $this->ann->email]);
    makeIssue($this->web, $this->ann, ['title' => 'Web issue', 'assignee' => $this->ann->email]);
    $this->dashboards = app(DashboardService::class);
    $this->opsShared = $this->dashboards->create($this->ann, ['name' => 'OPS-SECRET board', 'visibility' => 'project', 'project' => 'OPS']);
    $this->webShared = $this->dashboards->create($this->bob, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
});

test('a dashboard shared in a project the viewer can\'t access answers like a missing one, on the web and REST', function () {
    $missing = $this->opsShared->id + 1000;
    foreach ([$this->opsShared->id, $missing] as $id) {
        foreach ([['patch', "/dashboards/{$id}", ['name' => 'x']], ['post', "/dashboards/{$id}/copy", []], ['delete', "/dashboards/{$id}", []], ['post', "/dashboards/{$id}/widgets", ['type' => 'watching']]] as [$method, $path, $data]) {
            // Web: the 404 ValidationException comes back as the form error, the same for both ids.
            $this->actingAs($this->bob)->from(w('/dashboard'))->{$method}(w($path), $data)->assertRedirect(w('/dashboard'))->assertSessionHasErrors('dashboard');
        }
    }
    apiAs($this->bob);
    $hidden = $this->getJson("/api/v1/dashboards/{$this->opsShared->id}")->assertNotFound()->json('message');
    expect(str_replace((string) $this->opsShared->id, '§', $hidden))->toBe(str_replace((string) $missing, '§', $this->getJson("/api/v1/dashboards/{$missing}")->assertNotFound()->json('message')))
        ->and($hidden)->not->toContain('OPS-SECRET');
    expect($this->getJson('/api/v1/dashboards')->assertOk()->json('data.*.name'))->toBe(['Team']);
    expect($this->opsShared->fresh()->name)->toBe('OPS-SECRET board');
});

test('a Viewer of the project sees a shared dashboard but can\'t change it, share into it or add to it', function () {
    $this->actingAs($this->vic)->patch(w("/dashboards/{$this->webShared->id}"), ['name' => 'Mine'])->assertForbidden();
    $this->actingAs($this->vic)->post(w("/dashboards/{$this->webShared->id}/widgets"), ['type' => 'watching'])->assertForbidden();
    $this->actingAs($this->vic)->delete(w("/dashboards/{$this->webShared->id}"))->assertForbidden();
    $this->actingAs($this->vic)->post(w('/dashboards'), ['name' => 'X', 'visibility' => 'project', 'project' => 'WEB'])->assertForbidden();
    expect($this->webShared->fresh()->name)->toBe('Team')->and(Dashboard::where('user_id', $this->vic->id)->count())->toBe(0);
});

test('a widget can\'t be moved, changed or removed through another dashboard', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => 'Mine']);
    $foreign = $this->dashboards->addWidget($this->opsShared, $this->ann, 'watching', []);
    $this->actingAs($this->bob)->patch(w("/dashboards/{$mine->id}/widgets/{$foreign->id}"), ['settings' => []])->assertSessionHasErrors('widget');
    $this->actingAs($this->bob)->delete(w("/dashboards/{$mine->id}/widgets/{$foreign->id}"))->assertSessionHasErrors('widget');
    $this->actingAs($this->bob)->put(w("/dashboards/{$mine->id}/layout"), ['widgets' => [['id' => $foreign->id, 'x' => 2, 'y' => 9, 'w' => 1, 'h' => 1]]])->assertSessionHasErrors('widgets.0.id');
    expect([$foreign->fresh()->x, $foreign->fresh()->y])->toBe([0, 0]);
});

test('get_dashboard: an agent limited to WEB sees its owner\'s dashboards and WEB\'s shared ones, and only WEB\'s data', function () {
    $own = $this->dashboards->create($this->ann, ['name' => 'Ann private']);
    $this->dashboards->addWidget($own, $this->ann, 'assigned_to_me', []);
    $this->dashboards->addWidget($own, $this->ann, 'breakdown', ['project' => 'OPS']);
    [, $token] = makeAgent($this->ann, AgentLevel::Read, ['WEB']);

    $data = mcpJson($token, 'get_dashboard', ['id' => $own->id]);
    expect($data['name'])->toBe('Ann private')
        ->and($data['widgets'][0]['data']['open'])->toBe(1)
        ->and($data['widgets'][1])->toMatchArray(['data' => null, 'unavailable' => "You can't see this widget's project."])
        ->and(json_encode($data))->not->toContain('OPS-SECRET')->not->toContain('"OPS"');
    expect(mcpJson($token, 'get_dashboard', ['id' => $this->webShared->id])['name'])->toBe('Team');

    $refused = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_dashboard', 'arguments' => ['id' => $this->opsShared->id]]])
        ->json('result');
    expect($refused['isError'])->toBeTrue()->and(json_encode($refused))->not->toContain('OPS-SECRET');

    asToken($token)->getJson('/api/v1/dashboards')->assertOk()->assertJsonPath('data.*.name', ['Ann private', 'Team']);
    asToken($token)->getJson("/api/v1/dashboards/{$this->opsShared->id}")->assertNotFound();

    // No id: the owner's default, here their only own dashboard; nothing is written for a read-only agent.
    $count = Dashboard::count();
    expect(mcpJson($token, 'get_dashboard')['name'])->toBe('Ann private')->and(Dashboard::count())->toBe($count);
});

test('get_dashboard with no id for someone with no dashboard returns the default layout for the agent\'s projects only, and writes nothing', function () {
    $carl = User::factory()->create();
    addMember($this->web, $carl, ProjectRole::Member);
    addMember($this->ops, $carl, ProjectRole::Member);
    [, $token] = makeAgent(asWorkspaceMember($carl), AgentLevel::Read, ['WEB']);

    $data = mcpJson($token, 'get_dashboard');
    expect($data)->toMatchArray(['id' => null, 'name' => 'My dashboard'])
        ->and(collect($data['widgets'])->pluck('project')->filter()->values()->all())->toBe(['WEB'])
        ->and(Dashboard::where('user_id', $carl->id)->count())->toBe(0);
});

test('an owner who lost the shared project can still make the dashboard private, and its widgets stay hidden', function () {
    $widget = $this->dashboards->addWidget($this->webShared, $this->bob, 'breakdown', ['project' => 'WEB']);
    DB::table('project_user')->where('project_id', $this->web->id)->where('user_id', $this->bob->id)->delete();

    // Sharing into a project the owner can't see is still refused; making it private works.
    $this->actingAs($this->bob)->from(w('/dashboard'))->patch(w("/dashboards/{$this->webShared->id}"), ['visibility' => 'project', 'project' => 'OPS'])->assertSessionHasErrors();
    expect($this->webShared->fresh()->project_id)->toBe($this->web->id);
    $this->actingAs($this->bob)->from(w('/dashboard'))->patch(w("/dashboards/{$this->webShared->id}"), ['visibility' => 'private'])->assertSessionHasNoErrors();

    $d = $this->webShared->fresh();
    expect($d->visibility->value)->toBe('private')->and($d->project_id)->toBeNull()
        ->and($this->dashboards->widgetData($widget->refresh(), $this->bob->fresh()))->toHaveKey('unavailable');
});
