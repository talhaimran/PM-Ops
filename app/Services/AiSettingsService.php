<?php

namespace App\Services;

use App\Enums\AiProviderType;
use App\Models\AgentRun;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\Project;
use App\Models\ProjectAgentSettings;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 8 (A5): the workspace's AI connection, from the server's environment (PM_AI_*) or Settings → AI. key() is the
 * only place the key is read; nothing here returns it, logs it or puts it in an audit row.
 */
class AiSettingsService
{
    public function __construct(private AuditLogger $audit) {}

    /** The usable connection, or null. A connection is usable when it has what its provider needs (see problems()). No key in the result. @return array{provider: AiProviderType, model: string, endpoint: ?string, source: 'env'|'workspace'}|null */
    public function for(Workspace $workspace): ?array
    {
        if ($env = $this->env()) {
            return $env;
        }
        $stored = $this->stored($workspace);

        return $stored && ! $this->problems($stored, $this->hasKey($workspace)) ? $stored : null;
    }

    /** The only way to read the key (for the provider calls of Mode C, search and release notes). */
    public function key(Workspace $workspace): ?string
    {
        return $this->env() ? (config('pm.ai.key') ?: null) : $this->row($workspace)?->key;
    }

    public function hasKey(Workspace $workspace): bool
    {
        return $this->env()
            ? filled(config('pm.ai.key'))
            : AiProvider::where('workspace_id', $workspace->id)->whereNotNull('key')->exists();
    }

    /** @return array{cap: ?int, used: int} The cap is kept in the workspace's row whether the provider is the server's or its own. */
    public function usage(Workspace $workspace): array
    {
        // B-R9, 4-D3: this month's usage is the workspace's runs plus its other AI requests (plain-English search).
        return ['cap' => $this->row($workspace)?->monthly_token_cap, 'used' => AgentRun::monthTokens($workspace) + AiRequest::monthTokens($workspace)];
    }

    /** B-D10: why nothing more may be sent to the provider this month (usage reached the cap), or null. No cap set: no limit. */
    public function capReached(Workspace $workspace): ?string
    {
        ['cap' => $cap, 'used' => $used] = $this->usage($workspace);

        return $cap !== null && $used >= $cap
            ? 'Your workspace used its '.number_format($cap).' AI tokens for '.now()->utc()->format('F').'. An Owner or Admin can raise the cap in Settings → AI.'
            : null;
    }

    /** Step B: what one in-app run may do before it stops (B-R2), from the workspace's settings. @return array{max_steps: int, token_budget: int, timeout_seconds: int} */
    public function runLimits(Workspace $workspace): array
    {
        return ['max_steps' => (int) $workspace->setting('run_max_steps'), 'token_budget' => (int) $workspace->setting('run_token_budget'), 'timeout_seconds' => (int) $workspace->setting('run_timeout_seconds')];
    }

    /** Steps and budget apply from each run's next step; the time limit applies to runs queued after saving. Ranges are checked by the controller. @param array{max_steps: int, token_budget: int, timeout_seconds: int} $limits */
    public function setRunLimits(Workspace $workspace, User $actor, array $limits): void
    {
        DB::transaction(function () use ($workspace, $actor, $limits) {
            Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $workspace->refresh();
            $before = $this->runLimits($workspace);
            $limits = array_map('intval', array_intersect_key($limits, $before));
            if ($limits === $before) {
                return;
            }
            $workspace->forceFill(['settings' => [...($workspace->settings ?? []), 'run_max_steps' => $limits['max_steps'], 'run_token_budget' => $limits['token_budget'], 'run_timeout_seconds' => $limits['timeout_seconds']]])->save();
            $this->audit->log('agent_run_limits.changed', $workspace, ['before' => $before, 'after' => $limits], $workspace, $actor);
        });
    }

    /**
     * Owners and Admins (B-D6): this month's tokens by agent and by plain-English search (4-D3), and the workspace's last 20
     * runs: who, which agent, issue, role, status, tokens. No instruction, steps or changes: only a run's starter sees those.
     *
     * @return array{by_agent: list<array{agent: string, tokens: int}>, search_tokens: int, recent: list<array<string, mixed>>}
     */
    public function usageDetail(Workspace $workspace): array
    {
        $byAgent = AgentRun::where('agent_runs.workspace_id', $workspace->id)->where('agent_runs.created_at', '>=', now()->utc()->startOfMonth())
            ->leftJoin('agents', 'agents.id', '=', 'agent_runs.agent_id')->groupBy('agent_runs.agent_id', 'agents.name')
            ->selectRaw('agents.name as agent, sum(tokens_in + tokens_out) as tokens')->orderByDesc('tokens')->orderBy('agents.name')->get();
        $recent = AgentRun::where('workspace_id', $workspace->id)->with(['user:id,name', 'agent:id,name'])->latest('id')->limit(20)->get();

        return [
            'by_agent' => $byAgent->map(fn ($r) => ['agent' => $r->agent ?? 'Removed agent', 'tokens' => (int) $r->tokens])->all(),
            'search_tokens' => AiRequest::monthTokens($workspace),
            'recent' => $recent->map(fn (AgentRun $r) => [
                'id' => $r->id, 'who' => $r->user?->name ?? 'Removed user', 'agent' => $r->agent?->name ?? 'Removed agent', 'issue_key' => $r->issue_key,
                'role' => $r->role_name, 'status' => $r->status->value, 'tokens' => $r->tokens_in + $r->tokens_out, 'created_at' => $r->created_at,
            ])->all(),
        ];
    }

    /** The key belongs to one provider and endpoint: moving either means the old key must not go along. */
    public function keyMoves(Workspace $workspace, AiProviderType $provider, ?string $endpoint): bool
    {
        $current = $this->env() ?? $this->stored($workspace);

        return $current !== null && $this->hasKey($workspace) && ($current['provider'] !== $provider || $current['endpoint'] !== (filled($endpoint) ? $endpoint : null));
    }

    /**
     * @param  array{provider: string, model: string, endpoint?: ?string, api_key?: ?string}  $data  A blank api_key keeps the stored one,
     *                                                                                               unless the provider or endpoint changed, which drops it.
     */
    public function update(Workspace $workspace, User $actor, #[\SensitiveParameter] array $data): void
    {
        $this->refuseWhenSetByServer('provider');
        $provider = AiProviderType::from($data['provider']);
        $endpoint = filled($data['endpoint'] ?? null) ? $data['endpoint'] : null;
        $newKey = filled($data['api_key'] ?? null) ? $data['api_key'] : null;

        // shortcut: two first saves in the same instant can hit the unique workspace_id and one gets a 500; add a lock if that shows up.
        DB::transaction(function () use ($workspace, $actor, $data, $provider, $endpoint, $newKey) {
            $row = AiProvider::where('workspace_id', $workspace->id)->lockForUpdate()->first() ?? new AiProvider(['workspace_id' => $workspace->id]);
            $dropKey = ! $newKey && $this->keyMoves($workspace, $provider, $endpoint);
            $cipher = $newKey ? $this->encrypted($newKey) : null;

            $row->fill(['provider' => $provider, 'model' => $data['model'], 'endpoint' => $endpoint]);
            $changed = $row->isDirty(['provider', 'model', 'endpoint']);
            $endpointChanged = $row->getRawOriginal('endpoint') !== $endpoint;
            if ($cipher) {
                // Already encrypted: setting the attribute would put the plaintext through the model's unmarked frames.
                $row->setRawAttributes([...$row->getAttributes(), 'key' => $cipher]);
            } elseif ($dropKey) {
                $row->key = null;
            }
            $row->save();

            if ($changed) {
                $this->audit->log('ai_provider.updated', $workspace, [
                    'provider' => $provider->value, 'model' => $data['model'],
                    'endpoint' => $endpoint ? $this->displayEndpoint($endpoint) : null, 'endpoint_changed' => $endpointChanged,
                ], $workspace, $actor);
            }
            if ($newKey || $dropKey) {
                $this->audit->log('ai_provider.key_changed', $workspace, [], $workspace, $actor);
            }
        });
    }

    public function remove(Workspace $workspace, User $actor): void
    {
        $this->refuseWhenSetByServer('provider');
        DB::transaction(function () use ($workspace, $actor) {
            $row = AiProvider::where('workspace_id', $workspace->id)->lockForUpdate()->first();
            if ($row?->provider) {
                $removed = ['provider' => $row->provider->value, 'model' => $row->model];
                // The row stays: the cap and this month's usage belong to the workspace, not to the connection.
                $row->forceFill(['provider' => null, 'model' => null, 'endpoint' => null, 'key' => null])->save();
                $this->audit->log('ai_provider.removed', $workspace, $removed, $workspace, $actor);
            }
        });
    }

    public function setCap(Workspace $workspace, User $actor, ?int $cap): void
    {
        // The cap is editable either way (A-L8), so a server-set provider gets a row that holds only the cap.
        $this->for($workspace) ?? throw ValidationException::withMessages(['monthly_token_cap' => 'Set up an AI provider first.']);
        $row = $this->row($workspace) ?? new AiProvider(['workspace_id' => $workspace->id]);
        if ($row->monthly_token_cap === $cap) {
            return;
        }
        $before = $row->monthly_token_cap;
        $row->fill(['monthly_token_cap' => $cap])->save();
        $this->audit->log('ai_provider.cap_changed', $workspace, ['before' => $before, 'after' => $cap], $workspace, $actor);
    }

    /** Mode C runs only with a provider, the workspace switch and the project switch all on. */
    public function modeCEnabled(Project $project): bool
    {
        $workspace = $project->workspace()->first();

        return $this->for($workspace) !== null
            && (bool) $workspace->setting('mode_c_enabled')
            && (bool) (ProjectAgentSettings::where('project_id', $project->id)->value('mode_c_enabled') ?? true);
    }

    /** For display and the audit log: only scheme://host[:port], since the path or query may hold a token; null when it can't be read. */
    public function displayEndpoint(string $endpoint): ?string
    {
        $url = parse_url($endpoint);
        if (empty($url['scheme']) || empty($url['host'])) {
            return null;
        }

        return strtolower($url['scheme']).'://'.$url['host'].(isset($url['port']) ? ":{$url['port']}" : '');
    }

    /** Why PM_AI_PROVIDER is being ignored, naming variables only and never their values; null when it is unset or in use. */
    public function envWarning(): ?string
    {
        if (blank(config('pm.ai.provider'))) {
            return null;
        }
        $connection = $this->envConnection();
        if (! $connection) {
            return 'PM_AI_PROVIDER is set on your server but isn’t used: it must be one of anthropic, openai, google, openai_compatible, with PM_AI_MODEL set.';
        }
        $problems = $this->problems($connection, filled(config('pm.ai.key')));
        $names = ['key_missing' => 'PM_AI_KEY is missing', 'endpoint_missing' => 'PM_AI_ENDPOINT is missing',
            'endpoint_not_allowed' => 'PM_AI_ENDPOINT is not allowed (it must be a public https:// address with no login or query)'];

        return $problems ? 'PM_AI_PROVIDER is set on your server but the connection '.(array_intersect($problems, ['key_missing', 'endpoint_missing']) ? 'is incomplete' : 'can’t be used').': '
            .implode('; ', array_map(fn ($p) => $names[$p], $problems)).'.' : null;
    }

    /** The plaintext key lives only in this marked frame on its way to ciphertext (stack traces print arguments). */
    private function encrypted(#[\SensitiveParameter] string $key): string
    {
        return Crypt::encryptString($key);
    }

    /** The server's own connection (PM_AI_*), when it is usable: no workspace overrides it. Otherwise ignored (see envWarning()). */
    private function env(): ?array
    {
        $connection = $this->envConnection();

        return $connection && ! $this->problems($connection, filled(config('pm.ai.key'))) ? $connection : null;
    }

    private function envConnection(): ?array
    {
        $provider = AiProviderType::tryFrom((string) config('pm.ai.provider'));

        return $provider && filled(config('pm.ai.model'))
            ? ['provider' => $provider, 'model' => config('pm.ai.model'), 'endpoint' => config('pm.ai.endpoint') ?: null, 'source' => 'env']
            : null;
    }

    private function stored(Workspace $workspace): ?array
    {
        $row = $this->row($workspace);

        // A row with no provider only holds the cap and usage.
        return $row?->provider ? ['provider' => $row->provider, 'model' => $row->model, 'endpoint' => $row->endpoint, 'source' => 'workspace'] : null;
    }

    /** What stops a connection being used: the key its provider needs, the endpoint openai_compatible needs, and an endpoint that fails AiEndpoint. @return list<string> */
    private function problems(array $connection, bool $hasKey): array
    {
        $endpoint = $connection['endpoint'];

        return array_values(array_filter([
            $connection['provider']->needsKey() && ! $hasKey ? 'key_missing' : null,
            $connection['provider'] === AiProviderType::OpenAiCompatible && blank($endpoint) ? 'endpoint_missing' : null,
            filled($endpoint) && AiEndpoint::problem($endpoint) !== null ? 'endpoint_not_allowed' : null,
        ]));
    }

    private function row(Workspace $workspace): ?AiProvider
    {
        return AiProvider::where('workspace_id', $workspace->id)->first();
    }

    private function refuseWhenSetByServer(string $field): void
    {
        if ($this->env()) {
            throw ValidationException::withMessages([$field => 'Your server sets the AI provider in its environment (PM_AI_PROVIDER). Change it there.']);
        }
    }
}
