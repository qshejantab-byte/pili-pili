<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/**
 * While an offline operation is replayed (OfflineReplay):
 * - the clock reads the moment it really happened, so every timestamp and business date written by the existing
 *   services is the original one, never the sync time;
 * - the audit log records the person who did it offline (not the agent that delivered it) and the operation id;
 * - print jobs for printers the agent already printed on are recorded as printed, so nothing prints twice.
 */
final class ReplayContext
{
    private static ?User $actor = null;

    private static ?string $opId = null;

    /** @var list<int>|null */
    private static ?array $printedOn = null;

    /**
     * @template T
     *
     * @param  list<int>  $printedOn  printer ids the agent printed this operation's tickets on
     * @param  callable(): T  $fn
     * @return T
     */
    public static function run(CarbonImmutable $at, User $actor, string $opId, array $printedOn, callable $fn): mixed
    {
        $previous = Carbon::getTestNow(); // restored afterwards (tests freeze the clock too)
        Date::setTestNow(Carbon::instance($at->toMutable()));
        [self::$actor, self::$opId, self::$printedOn] = [$actor, $opId, $printedOn];
        try {
            return $fn();
        } finally {
            Date::setTestNow($previous);
            [self::$actor, self::$opId, self::$printedOn] = [null, null, null];
        }
    }

    public static function actor(): ?User
    {
        return self::$actor;
    }

    public static function opId(): ?string
    {
        return self::$opId;
    }

    public static function printedOffline(int $printerId): bool
    {
        return self::$printedOn !== null && in_array($printerId, self::$printedOn, true);
    }
}
