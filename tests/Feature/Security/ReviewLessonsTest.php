<?php

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Services\AiSettingsService;
use App\Services\ProjectCategoryService;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\Finder\Finder;

// Mistakes found in review more than once (CLAUDE.md, "Before every PR"), each caught here if it comes back.

/** @return array<string, string> path under app/ => source */
function appSources(string $dir): array
{
    return collect(Finder::create()->files()->in(app_path($dir))->name('*.php')->sortByName())
        ->mapWithKeys(fn ($f) => [trim($dir.'/'.$f->getRelativePathname(), '/') => $f->getContents()])->all();
}

test('a request that looks something up while validating checks permission first', function () {
    // Validation runs before the controller, so its messages would answer someone who may not ask (PR 66).
    $fine = [
        'Http/Requests/ProfileUpdateRequest.php', // the signed-in person's own profile
        'Http/Requests/Auth/LoginRequest.php', // signing in: the account is looked up only for the limit on tries
        'Http/Requests/Lists/IssueListRequest.php', // reads the sort field names, no data
    ];
    $looks = "/Rule::(unique|exists)\\(|new (Unique|Exists)\\(|['\"|](unique|exists):|::where\\(|DB::|app\\(\\w+Service::class\\)/";
    $asks = function (string $path) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $path);
        if (! method_exists($class, 'authorize')) {
            return false;
        }
        $m = new ReflectionMethod($class, 'authorize'); // inherited counts; "return true" doesn't
        $body = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));

        return ! str_contains($body, 'return true;');
    };
    $open = collect(appSources('Http/Requests'))->filter(fn ($source, $path) => preg_match($looks, $source) && ! $asks($path))->keys()->diff($fine)->values()->all();
    expect($open)->toBe([]);

    // Rules written in a controller: the check has to come before them, so each file is looked at by a person.
    $inline = collect([...appSources('Http/Controllers'), ...appSources('Mcp')])->filter(fn ($source) => preg_match("/Rule::(unique|exists)\\(|new (Unique|Exists)\\(|['\"|](unique|exists):/", $source))->keys()->all();
    expect($inline)->toBe(['Http/Controllers/Auth/RegisteredUserController.php']); // asks last, below
});

test('someone without permission gets the same refusal whether or not the thing exists', function () {
    $owner = User::factory()->create();
    $ws = makeWorkspace($owner, 'acme');
    $ws->forceFill(['settings' => [...$ws->settings ?? [], 'members_can_create_projects' => false]])->save();
    $this->actingAs($owner);
    $category = app(ProjectCategoryService::class)->create('Secret plan', $owner);
    makeProject($owner, 'HID');
    app(AiSettingsService::class)->update($ws, $owner, ['provider' => 'anthropic', 'model' => 'claude-x', 'api_key' => 'sk-test']);
    $member = User::factory()->create();
    $ws->addMember($member, WorkspaceRole::Member);
    useWorkspace($ws, $member);
    $this->actingAs($member);

    foreach ([
        ['post', '/acme/settings/categories', ['name' => 'Secret plan'], ['name' => 'Free']],
        ['patch', "/acme/settings/categories/{$category->id}", ['name' => ''], ['name' => 'Free']],
        ['patch', '/acme/settings/projects/HID/category', ['category_id' => $category->id], ['category_id' => 999999]],
        ['post', '/acme/projects', ['key' => 'HID', 'name' => 'x'], ['key' => 'FREE', 'name' => 'x']],
        // Asks for a key only when none is saved for that provider.
        ['patch', '/acme/settings/ai', ['provider' => 'anthropic', 'model' => 'm'], ['provider' => 'openai', 'model' => 'm']],
    ] as [$method, $path, $taken, $free]) {
        foreach ([$taken, $free] as $data) {
            $this->{$method.'Json'}($path, $data)->assertForbidden();
        }
    }
    apiAs($member);
    $this->postJson('/api/v1/projects', ['key' => 'HID', 'name' => 'x'])->assertForbidden();
    $this->postJson('/api/v1/projects', ['key' => 'FREE', 'name' => 'x'])->assertForbidden();
});

test('a closed sign-up answers the same for a known and an unknown email', function (array $extra, string $field) {
    makeWorkspace(User::factory()->create(['email' => 'known@example.com']), 'acme');
    $form = ['name' => 'X', 'password' => 'long-enough-Passw0rd', 'password_confirmation' => 'long-enough-Passw0rd', ...$extra];

    $messages = collect(['known@example.com', 'unknown@example.com'])->map(function ($email) use ($form, $field) {
        $this->post('/register', [...$form, 'email' => $email])->assertSessionHasErrors($field);

        return session('errors')->getBag('default')->toArray();
    });
    expect($messages[0])->toBe($messages[1])->and(User::count())->toBe(1);
})->with(['no invitation' => [[], 'email'], 'a made-up invitation' => [['invitation' => 'nope'], 'invitation']]);

test('no secret a form takes is kept in the session after a refusal', function () {
    $handler = app(ExceptionHandler::class);
    $hidden = (new ReflectionProperty($handler, 'dontFlash'))->getValue($handler);
    $fine = [
        'monthly_token_cap', 'token_budget', 'tokenLimits', // numbers of AI tokens
        'auth_token', // Passport's one-time consent marker, in the session already
    ];
    $sources = [...appSources('Http'), file_get_contents(base_path('vendor/laravel/fortify/src/Http/Requests/TwoFactorLoginRequest.php'))];
    $keys = collect($sources)->flatMap(function ($source) {
        // Rule arrays only: 'key' => [...] or 'key' => 'required|...'.
        preg_match_all("/['\"](\\w*(?:token|secret|password|api_key|private_key|code|otp)\\w*)['\"]\\s*=>\\s*(?:\\[|['\"](?:required|nullable|sometimes|string))/", $source, $m);

        return $m[1];
    })->unique();

    expect($keys)->toContain('api_key', 'code', 'recovery_code') // the search still finds them
        ->and($keys->diff($hidden)->diff($fine)->values()->all())->toBe([]);
});

test('a refused two-factor code is not kept in the session', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->from('/profile')->post('/profile/two-factor/confirm', ['code' => 'far too long to be one', 'note' => 'kept'])->assertSessionHasErrors('code');

    expect(session()->getOldInput())->toHaveKey('note')->not->toHaveKey('code');
});

test('every file write is checked', function () {
    // A full disk makes these return false or a short count without an exception (PR 76), and so does a storage disk with 'throw' => false (PR 119). Not here: fputcsv, which streams a download.
    $write = '/(?<![\\w$>:]|function )(fwrite|file_put_contents|copy|rename|imagewebp|imagepng|imagejpeg)\\(|disk\\(.*->(put|putFile|putFileAs|writeStream|append|prepend|copy|move)\\(/';
    $checked = '/\\|\\||\\?: throw|if \\(! |^\\s*(\\*|\\/\\/)|=> image/'; // `|| throw`, `?: throw`, `if (! …)`, a comment, or an arm of ImageCleaner's checked match
    $loose = collect(appSources(''))->map(fn ($source) => array_values(array_map(trim(...), preg_grep($checked, preg_grep($write, explode("\n", $source)), PREG_GREP_INVERT))))->filter()->all();

    expect($loose)->toBe([]);
});
