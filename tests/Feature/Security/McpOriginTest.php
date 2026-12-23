<?php

// PR 114 review: laravel/mcp refuses a request to /mcp whose Origin isn't ours. PM_MCP_ALLOWED_ORIGINS adds others, by name only.

/** The Origin list config/mcp.php builds when PM_MCP_ALLOWED_ORIGINS is $value (null: not set). */
function mcpOrigins(?string $value): array
{
    $old = [getenv('PM_MCP_ALLOWED_ORIGINS'), $_ENV['PM_MCP_ALLOWED_ORIGINS'] ?? null, $_SERVER['PM_MCP_ALLOWED_ORIGINS'] ?? null];
    unset($_ENV['PM_MCP_ALLOWED_ORIGINS'], $_SERVER['PM_MCP_ALLOWED_ORIGINS']);
    putenv($value === null ? 'PM_MCP_ALLOWED_ORIGINS' : "PM_MCP_ALLOWED_ORIGINS={$value}");
    try {
        return (require config_path('mcp.php'))['allowed_origins'];
    } finally {
        putenv($old[0] === false ? 'PM_MCP_ALLOWED_ORIGINS' : "PM_MCP_ALLOWED_ORIGINS={$old[0]}");
        $old[1] === null ? null : $_ENV['PM_MCP_ALLOWED_ORIGINS'] = $old[1];
        $old[2] === null ? null : $_SERVER['PM_MCP_ALLOWED_ORIGINS'] = $old[2];
    }
}

/** 403 means the Origin was refused; 401 means it passed and the request, which has no token, stopped at the login check. */
function mcpStatusFrom(?string $origin): int
{
    return test()->postJson('/mcp', [], $origin === null ? [] : ['Origin' => $origin])->status();
}

beforeEach(fn () => config(['app.url' => 'https://pm.example.com']));

test('by default only our own origin, localhost and requests with no Origin reach /mcp', function (?string $value) {
    config(['mcp.allowed_origins' => mcpOrigins($value)]);

    expect(mcpStatusFrom(null))->toBe(401)
        ->and(mcpStatusFrom('https://pm.example.com'))->toBe(401)
        ->and(mcpStatusFrom('http://localhost:6274'))->toBe(401)
        ->and(mcpStatusFrom('https://claude.ai'))->toBe(403)
        ->and(mcpStatusFrom('null'))->toBe(403);
})->with(['not set' => [null], 'empty' => ['']]);

test('PM_MCP_ALLOWED_ORIGINS allows exactly the origins it names', function () {
    config(['mcp.allowed_origins' => mcpOrigins('claude.ai, https://tools.example.org:8443')]);

    expect(mcpStatusFrom('https://claude.ai'))->toBe(401)
        ->and(mcpStatusFrom('https://tools.example.org:8443'))->toBe(401)
        ->and(mcpStatusFrom('http://claude.ai'))->toBe(403)
        ->and(mcpStatusFrom('https://tools.example.org'))->toBe(403)
        ->and(mcpStatusFrom('https://claude.ai.evil.test'))->toBe(403)
        ->and(mcpStatusFrom('https://evil.claude.ai'))->toBe(403);
});

test('a * in PM_MCP_ALLOWED_ORIGINS never opens /mcp to every site', function (string $value) {
    config(['mcp.allowed_origins' => mcpOrigins($value)]);

    expect(mcpStatusFrom('https://evil.test'))->toBe(403);
})->with(['*', 'claude.ai, *', 'https://*', '*.test', 'https://*.test']);
