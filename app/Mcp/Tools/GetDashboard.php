<?php

namespace App\Mcp\Tools;

use App\Http\Resources\DashboardResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\CurrentWorkspace;
use App\Services\DashboardService;
use Illuminate\Contracts\JsonSchema\JsonSchema as Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_dashboard')]
#[Description('A dashboard with every widget\'s data, computed for you (only issues you can see): your owner\'s dashboards and those shared with a project you can access. Without id, your owner\'s first dashboard, or the default layout when they have none. Each widget has type, project, data and history_limited; one whose project or saved filter you can\'t see has data null and unavailable saying why.')]
#[IsReadOnly]
class GetDashboard extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, DashboardService $dashboards, CurrentWorkspace $current): Response
    {
        $data = $request->validate(['id' => ['nullable', 'integer', 'min:1']]);
        $user = $request->user();
        $dashboard = isset($data['id']) ? $dashboards->find($user, $data['id']) : $dashboards->defaultFor($user, $current->get());
        $widgets = $dashboards->widgets($dashboard, $user);

        return $this->result("Dashboard \"{$dashboard->name}\" with ".count($widgets).' widget'.(count($widgets) === 1 ? '' : 's').'.', [...DashboardResource::make($dashboard)->resolve(), 'widgets' => $widgets]);
    }

    public function schema(Schema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->description('A dashboard id (REST GET /api/v1/dashboards lists them). Default: your owner\'s first dashboard, or the default layout when they have none.'),
        ];
    }
}
