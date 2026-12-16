<?php

namespace App\Support;

use App\Enums\Entitlement;
use App\Models\Workspace;
use App\Services\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;

/**
 * 10-R7, spec 4: the one `history_days` rule. Reports, widgets, report CSV, get_report and every activity list clip to
 * start() and say `history_limited`; project export and the audit log don't.
 * shortcut: UTC days, switch to the viewer's timezone when users get one.
 */
class HistoryWindow
{
    /** The start of the UTC day history_days − 1 days ago (today counts), or null when unlimited. */
    public static function start(Workspace $workspace): ?CarbonImmutable
    {
        $days = app(Entitlements::class)->get($workspace, Entitlement::HistoryDays);

        return $days === null ? null : CarbonImmutable::now('UTC')->startOfDay()->subDays(max(1, (int) $days) - 1);
    }

    /** @return array{0: CarbonImmutable, 1: bool} $from moved up to the window's start, and whether it moved */
    public static function clip(Workspace $workspace, CarbonImmutable $from): array
    {
        $start = self::start($workspace);

        return $start && $from->lt($start) ? [$start, true] : [$from, false];
    }

    /** Hides $query's activity rows before the window; true when it hid any (an extra exists query, only with a window). */
    public static function clipActivity(Builder $query, Workspace $workspace): bool
    {
        $start = self::start($workspace);
        if (! $start) {
            return false;
        }
        $hidden = (clone $query)->where('activities.created_at', '<', $start)->exists();
        $query->where('activities.created_at', '>=', $start);

        return $hidden;
    }
}
