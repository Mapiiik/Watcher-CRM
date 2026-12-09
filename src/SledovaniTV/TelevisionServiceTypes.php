<?php
declare(strict_types=1);

namespace App\SledovaniTV;

use Settings\Utility\Settings;

/**
 * Which service types are the contracts for SledovaniTV television.
 *
 * Nothing on a service type says so: the list is a setting, and the blocking of debtors, the
 * dashboard and the contract form all go by it.
 */
final class TelevisionServiceTypes
{
    /**
     * Where the list is set.
     */
    public const SETTING = 'core.sledovani_tv.service_type_ids';

    /**
     * Where the list was set until 5.17, under the blocking of debtors.
     *
     * @deprecated 5.17.0 The migration `SledovaniTvServiceTypesAreCore` moves it to `SETTING`; it is
     *   read only where the new one is empty, and goes with the next major version.
     */
    public const FORMER_SETTING = 'bookkeeping.debtors.blocking.services.sledovani_tv.service_type_ids';

    /**
     * The service types, empty where the installation sells no television.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        $ids = (array)Settings::get(self::SETTING, []);

        if ($ids === []) {
            $ids = (array)Settings::get(self::FORMER_SETTING, []);
        }

        return array_values(array_filter(
            array_map(fn(mixed $id): string => is_scalar($id) ? trim((string)$id) : '', $ids),
            fn(string $id): bool => $id !== '',
        ));
    }

    /**
     * Whether the service type is one for television.
     *
     * @param string|null $serviceTypeId The service type, or none chosen yet.
     * @return bool
     */
    public static function includes(?string $serviceTypeId): bool
    {
        return $serviceTypeId !== null && in_array($serviceTypeId, self::ids(), true);
    }
}
