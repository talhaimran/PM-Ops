<?php

namespace App\Services;

use App\Models\AiRequest;
use App\Models\CustomField;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiProviderError;
use App\Services\Ai\AiReply;
use App\Services\Ai\FilterPrompt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.12, 4-R20, 4-R21, 4-D3, 4-D4: plain-English search. One AiClient call with the text and the person's field
 * options; the reply (a set_filter call or JSON text) is fitted to those options and normalized. Whatever doesn't fit is
 * dropped with a reason. The result is only a proposal: the page applies it when the person says so.
 */
class PlainSearchService
{
    public const UNUSABLE = 'Couldn’t build a filter from that. Try different words.';

    private const TIMEOUT = 20;

    /** Longest reply read (a filter is a few hundred bytes); most dropped items listed. */
    private const MAX_REPLY = 10_000;

    private const MAX_DROPPED = 20;

    private const PEOPLE = ['assignee', 'reporter', 'watcher', 'mentioned'];

    public function __construct(private AiClient $ai, private AiSettingsService $settings, private FilterService $filters) {}

    /**
     * @return array{filter: array, dropped: list<array{field: string, value: string, reason: string}>}
     *
     * @throws ValidationException no provider (404), the month's cap reached, a provider error or a reply with nothing usable
     */
    public function build(User $user, Workspace $workspace, string $text): array
    {
        if ($user->viaToken()) {
            throw new AuthorizationException('Plain-English search is for people in PmOps, not tokens.');
        }
        $this->settings->for($workspace) ?? throw ValidationException::withMessages(['text' => 'Set up an AI provider in Settings → AI first.'])->status(404);
        // shortcut: the cap is checked without a lock, so concurrent searches can pass it by their in-flight tokens (as runs do,
        // bounded by the throttle); lock the workspace row if the overshoot starts to matter.
        if ($stop = $this->settings->capReached($workspace)) {
            throw ValidationException::withMessages(['text' => $stop]);
        }

        $options = $this->filters->options($user);
        try {
            $reply = $this->ai->chat($workspace, FilterPrompt::system(), [['role' => 'user', 'content' => FilterPrompt::user($text, $options)]], [FilterPrompt::tool()], self::TIMEOUT);
        } catch (AiProviderError $e) {
            // F1: a call that may still have been billed (timed out, or answered unreadably) counts toward the cap too.
            if ($e->tokensIn + $e->tokensOut > 0) {
                $this->record($workspace, $user, $e->tokensIn, $e->tokensOut);
            }
            throw ValidationException::withMessages(['text' => $e->getMessage()]);
        }
        $this->record($workspace, $user, $reply->tokensIn ?? 0, $reply->tokensOut ?? 0);

        [$filter, $dropped] = $this->fit(self::args($reply) ?? [], $options, $user);
        if (! $filter && ! $dropped) {
            throw ValidationException::withMessages(['text' => self::UNUSABLE]);
        }

        return ['filter' => $filter, 'dropped' => array_slice($dropped, 0, self::MAX_DROPPED)];
    }

    private function record(Workspace $workspace, User $user, int $in, int $out): void
    {
        AiRequest::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'kind' => 'search', 'tokens_in' => $in, 'tokens_out' => $out]);
    }

    /** The set_filter call's arguments, or a JSON object in the text (``` fences allowed); null when neither. */
    private static function args(AiReply $reply): ?array
    {
        $call = collect($reply->toolCalls)->firstWhere('name', FilterPrompt::TOOL);
        $text = $call ? json_encode($call['args']) : preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $reply->text));
        if (! is_string($text) || strlen($text) > self::MAX_REPLY) {
            return null;
        }
        $json = json_decode($text, true, 8);

        return is_array($json) && ($json === [] || ! array_is_list($json)) ? $json : null;
    }

    /**
     * Keeps what fits: known fields, list values among the person's options (case-insensitive) or the enums, people by
     * name mapped to their email (4-D4), other values that FilterService accepts. @return array{0: array, 1: list<array>}
     */
    private function fit(array $args, array $options, User $user): array
    {
        $dropped = collect($args)->keys()->diff(FilterService::FIELDS)->map(fn ($f) => self::drop((string) $f, $args[$f], 'Not a filter field.'))->values()->all();
        $schema = FilterService::schema()['properties'];
        $choices = [
            'project' => $options['projects'], 'status' => $options['statuses'], 'label' => $options['labels'],
            'fix_version' => [...$options['versions'], 'none', 'unreleased'], 'affects_version' => [...$options['versions'], 'none', 'unreleased'],
            'sprint' => [...$options['sprints'], 'current', 'open', 'backlog', 'active'], 'group' => $options['groups'],
        ];
        $people = collect($options['members'])->groupBy(fn ($m) => mb_strtolower($m['name']));
        $kept = [];

        foreach (FilterService::FIELDS as $field) {
            if (! array_key_exists($field, $args)) {
                continue;
            }
            $value = $args[$field];
            if ($field === 'custom_fields') {
                ($value = $this->fitFields($value, $options['custom_fields'], $people, $user, $dropped)) && $kept[$field] = $value;

                continue;
            }
            if (isset($schema[$field]['anyOf'])) {
                $allowed = $choices[$field] ?? $schema[$field]['anyOf'][0]['enum'] ?? null;
                $value = collect(is_array($value) && array_is_list($value) ? $value : [$value])
                    ->map(function ($v) use ($field, $allowed, $people, &$dropped) {
                        [$fitted, $reason] = ! is_string($v) ? [null, 'Not a valid value.'] : match (true) {
                            in_array($field, self::PEOPLE, true) => self::person($field, trim($v), $people),
                            $allowed !== null => ($hit = collect($allowed)->first(fn ($a) => mb_strtolower($a) === mb_strtolower(trim($v)))) !== null
                                ? [$hit, null] : [null, 'Not found in your projects.'],
                            default => ($error = FilterService::error($field, $v)) ? [null, $error] : [$v, null],
                        };
                        if ($reason) {
                            $dropped[] = self::drop($field, $v, $reason);
                        }

                        return $fitted;
                    })->filter(fn ($v) => $v !== null)->unique()->values()->all();
                if ($value === []) {
                    continue;
                }
            }
            if ($error = FilterService::error($field, $value)) {
                $dropped[] = self::drop($field, $value, $error);

                continue;
            }
            $kept[$field] = $value;
        }

        try {
            return [$this->filters->normalize($kept, $user), $dropped];
        } catch (ValidationException) {
            // Every part passed FilterService::error above, so this is a safety net only.
            return [[], $dropped];
        }
    }

    /**
     * 11-R14: {field name or key: value} fitted to the person's field options: option names and people mapped like the
     * fields above, then each field checked by FilterService; a field that isn't one of the options (archived, unknown,
     * text) or a value it refuses is dropped with the reason.
     */
    private function fitFields(mixed $value, array $defs, $people, User $user, array &$dropped): array
    {
        if (! is_array($value) || array_is_list($value)) {
            $dropped[] = self::drop('custom_fields', $value, 'Not a valid value.');

            return [];
        }
        $out = [];
        // The fields the options list, matched in CustomFieldService's one order (key, then name, then key in any case).
        $models = CustomField::where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)->whereIn('key', array_column($defs, 'key'))->get();
        $found = app(CustomFieldService::class)->resolveMany($models, array_map('strval', array_keys($value)));
        foreach (array_keys($value) as $i => $ref) {
            $v = $value[$ref];
            $def = ($key = $found[$i]?->key) ? collect($defs)->firstWhere('key', $key) : null;
            if ($def && in_array($def['type'], ['select', 'multi_select', 'user'], true)) {
                $v = collect(is_array($v) && array_is_list($v) ? $v : [$v])->map(function ($one) use ($def, $people, &$dropped) {
                    $one = is_string($one) ? trim($one) : null;
                    [$fitted, $reason] = match (true) {
                        $one === null => [null, 'Not a valid value.'],
                        mb_strtolower($one) === 'none' => ['none', null],
                        $def['type'] === 'user' => self::person('reviewer', $one, $people),
                        default => ($hit = collect($def['options'])->first(fn ($o) => mb_strtolower($o) === mb_strtolower($one))) !== null ? [$hit, null] : [null, "Not an option of {$def['name']}."],
                    };
                    $reason && $dropped[] = self::drop("custom_fields.{$def['key']}", $one, $reason);

                    return $fitted;
                })->filter()->unique()->values()->all();
                if ($v === []) {
                    continue;
                }
            }
            try {
                $one = $this->filters->normalize(['custom_fields' => [$def['key'] ?? $ref => $v]], $user)['custom_fields'] ?? [];
            } catch (ValidationException $e) {
                $dropped[] = self::drop('custom_fields.'.$ref, $v, collect($e->errors())->flatten()->first());

                continue;
            }
            $def ? $out += $one : $dropped[] = self::drop('custom_fields.'.$ref, $v, 'Not a field in your workspace.');
        }

        return $out;
    }

    /** "me", "unassigned" (assignee) or one person's display name → their email. @return array{0: ?string, 1: ?string} */
    private static function person(string $field, string $name, $people): array
    {
        $lower = mb_strtolower($name);
        if ($lower === 'me' || ($lower === 'unassigned' && $field === 'assignee')) {
            return [$lower, null];
        }
        $matches = $people->get($lower, collect());

        return match ($matches->count()) {
            1 => [$matches->first()['email'], null],
            0 => [null, 'No one by that name in your projects.'],
            default => [null, 'More than one person has that name. Pick them in the filter bar.'],
        };
    }

    private static function drop(string $field, mixed $value, string $reason): array
    {
        $shown = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return ['field' => mb_strimwidth($field, 0, 40, '…'), 'value' => mb_strimwidth((string) $shown, 0, 100, '…'), 'reason' => $reason];
    }
}
