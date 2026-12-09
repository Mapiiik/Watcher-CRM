<?php
declare(strict_types=1);

namespace App\SledovaniTV\Provider;

use App\SledovaniTV\Dto\TvUser;
use Cake\Collection\Collection;
use Cake\Collection\CollectionInterface;
use Cake\I18n\Date;
use Cake\I18n\DateTime;
use Throwable;

/**
 * What the television service answers with, turned into viewers.
 *
 * A viewer with no number of its own cannot be suspended or put back, so it is passed over rather
 * than kept half-read. Everything else is forgiving: the service is not ours and writes its flags
 * as whichever of nought, one, true or false it feels like.
 */
final class TvUserPayloadNormalizer
{
    /**
     * The viewers of a listing.
     *
     * @param array<mixed> $entries The listing as it arrived.
     * @return \Cake\Collection\CollectionInterface<int, \App\SledovaniTV\Dto\TvUser>
     */
    public static function users(array $entries): CollectionInterface
    {
        /** @var array<int, \App\SledovaniTV\Dto\TvUser> $users */
        $users = [];

        foreach ($entries as $entry) {
            $user = is_array($entry) ? self::user($entry) : null;

            if ($user !== null) {
                $users[] = $user;
            }
        }

        return new Collection($users);
    }

    /**
     * One viewer.
     *
     * @param array<mixed> $entry The viewer as they arrived.
     * @return \App\SledovaniTV\Dto\TvUser|null
     */
    public static function user(array $entry): ?TvUser
    {
        $id = self::stringOrNull($entry['id'] ?? null);

        if ($id === null) {
            return null;
        }

        /** @var array<string, mixed> $entry */
        return new TvUser(
            id: $id,
            partnerNumber: self::stringOrNull($entry['partnerid'] ?? null),
            active: self::flag($entry['active'] ?? null),
            suspended: self::flag($entry['suspended'] ?? null),
            raw: $entry,
            basicServiceSince: self::earliestStart($entry['basicServices'] ?? null),
        );
    }

    /**
     * The day the earliest of the services began. The listing carries every basic service the
     * partner ever assigned, not only the one running, so a change of package does not move it.
     *
     * @param mixed $services The services as they arrived.
     * @return \Cake\I18n\Date|null
     */
    private static function earliestStart(mixed $services): ?Date
    {
        $earliest = null;

        foreach (is_array($services) ? $services : [] as $service) {
            $from = is_array($service) ? self::day($service['from'] ?? null) : null;

            if ($from !== null && ($earliest === null || $from->lessThan($earliest))) {
                $earliest = $from;
            }
        }

        return $earliest;
    }

    /**
     * A day as the service writes it: a date alone, or a moment with its zone, which is a day only
     * once it is turned into the time of this installation.
     *
     * @param mixed $value Value to read.
     * @return \Cake\I18n\Date|null
     */
    private static function day(mixed $value): ?Date
    {
        $value = self::stringOrNull($value);

        if ($value === null) {
            return null;
        }

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
                return Date::parse($value);
            }

            return new Date(DateTime::parse($value)->setTimezone(date_default_timezone_get()));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A flag as the service writes it, which is any of nought, one, true or false.
     *
     * @param mixed $value Value to read.
     * @return bool
     */
    private static function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param mixed $value Value to read.
     * @return string|null
     */
    private static function stringOrNull(mixed $value): ?string
    {
        return is_scalar($value) && trim((string)$value) !== '' ? trim((string)$value) : null;
    }
}
