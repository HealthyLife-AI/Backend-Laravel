<?php

namespace App\Support;

use App\Models\NotificationPreference;
use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Throwable;

/**
 * "Days" as the clinic and its patients live them: in SCHEDULE_TIMEZONE
 * (scheduling.timezone), not UTC. A meal at 01:30 Gaza time belongs to that
 * local day, although its UTC date is still the day before. Timestamps stay
 * stored in UTC (app.timezone); only the day boundaries move.
 *
 * X-01: every helper takes an optional zone. A call that concerns one patient
 * passes zoneFor($subscriber), so a Gaza and a Yemen patient each get their own
 * day; a call without one keeps the SCHEDULE_TIMEZONE behaviour.
 */
final class ClinicDay
{
    /**
     * Places whose zone was renamed, by the name browsers and phones still send. Whether a server knows an old name
     * depends on its time zone files, so a zone is only ever saved by its name of today.
     */
    public const RENAMED_ZONES = [
        'Africa/Asmera' => 'Africa/Asmara',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
        'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Coral_Harbour' => 'America/Atikokan',
        'America/Cordoba' => 'America/Argentina/Cordoba',
        'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis',
        'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Louisville' => 'America/Kentucky/Louisville',
        'America/Mendoza' => 'America/Argentina/Mendoza',
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Asia/Katmandu' => 'Asia/Kathmandu',
        'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'Atlantic/Faeroe' => 'Atlantic/Faroe',
        'Europe/Kiev' => 'Europe/Kyiv',
        'Pacific/Enderbury' => 'Pacific/Kanton',
        'Pacific/Ponape' => 'Pacific/Pohnpei',
        'Pacific/Truk' => 'Pacific/Chuuk',
    ];

    public static function timezone(): string
    {
        return (string) config('scheduling.timezone');
    }

    /**
     * The zone a patient's day is cut in: the nutritionist's override for this patient,
     * else the patient's phone zone (sent with the notification preferences), else the
     * clinic zone of the nutritionist, else SCHEDULE_TIMEZONE. A name PHP doesn't know
     * is skipped.
     */
    public static function zoneFor(Subscriber $subscriber): string
    {
        $candidates = [
            $subscriber->timezone,
            NotificationPreference::query()->where('user_id', $subscriber->user_id)->value('timezone'),
            User::query()->whereKey($subscriber->nutritionist_id)->value('timezone'),
        ];

        foreach ($candidates as $zone) {
            if (self::isZone($zone)) {
                return $zone;
            }
        }

        return self::timezone();
    }

    /**
     * The nutritionist's clinic zone (X-01): availability, slots and appointment times are in
     * it. Her saved zone, else SCHEDULE_TIMEZONE.
     */
    public static function clinicZone(User|int|null $nutritionist): string
    {
        $zone = $nutritionist instanceof User
            ? $nutritionist->timezone
            : ($nutritionist === null ? null : User::query()->whereKey($nutritionist)->value('timezone'));

        return self::isZone($zone) ? $zone : self::timezone();
    }

    public static function isZone(?string $zone): bool
    {
        if ($zone === null || $zone === '') {
            return false;
        }

        try {
            new DateTimeZone($zone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The zone a browser sent, when it says where the person is ("Europe/London"); null for anything else. One that
     * hides its clock says "UTC", and a clinic's hours must not be taken from that.
     */
    public static function ofPlace(mixed $zone): ?string
    {
        $zone = self::nameOfToday($zone);

        return $zone !== 'UTC' && in_array($zone, timezone_identifiers_list(), true) ? $zone : null;
    }

    /** "Europe/Kiev" → "Europe/Kyiv"; anything else as it is, for the caller to check. */
    public static function nameOfToday(mixed $zone): mixed
    {
        return is_string($zone) ? self::RENAMED_ZONES[$zone] ?? $zone : $zone;
    }

    /**
     * X-01 jobs: the local date whose slot ("20:00") the zone's clock has passed less than
     * $windowMinutes ago, or null outside that window. A job running every 15 minutes sends
     * to a patient when this returns a date it hasn't sent for yet.
     */
    public static function slotDate(string $zone, string $time, int $windowMinutes, ?CarbonImmutable $now = null): ?string
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone($zone);
        [$hour, $minute] = array_map('intval', explode(':', $time));
        $slot = $local->setTime($hour, $minute);

        if ($slot->greaterThan($local)) {
            $slot = $slot->subDay();
        }

        return $local->lessThan($slot->addMinutes($windowMinutes)) ? $slot->toDateString() : null;
    }

    /** Start of today in the given zone (default: the clinic's). */
    public static function today(?string $zone = null): CarbonImmutable
    {
        return CarbonImmutable::now($zone ?? self::timezone())->startOfDay();
    }

    /** A Y-m-d read as that local day (start of day, in the given zone). */
    public static function date(string $ymd, ?string $zone = null): CarbonImmutable
    {
        return CarbonImmutable::parse($ymd, $zone ?? self::timezone())->startOfDay();
    }

    /** The local Y-m-d of a stored timestamp. */
    public static function ymdOf(CarbonInterface|string $at, ?string $zone = null): string
    {
        return CarbonImmutable::parse($at, config('app.timezone'))->setTimezone($zone ?? self::timezone())->toDateString();
    }

    /** Start of the local day $ymd, as a UTC (app timezone) string for queries on stored timestamps. */
    public static function startUtc(string $ymd, ?string $zone = null): string
    {
        return self::date($ymd, $zone)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /** Last second of the local day $ymd, as a UTC (app timezone) string. */
    public static function endUtc(string $ymd, ?string $zone = null): string
    {
        return self::date($ymd, $zone)->addDay()->subSecond()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
