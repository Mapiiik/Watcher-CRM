<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class SledovaniTvServiceTypesAreCore extends BaseMigration
{
    /**
     * Where the list of service types was set under the blocking of debtors.
     */
    private const FORMER_PATH = '{blocking,services,sledovani_tv,service_type_ids}';

    /**
     * Up Method.
     *
     * Which service types are for SledovaniTV television is asked by more than the blocking of
     * debtors now, so the list moves to core.sledovani_tv.service_type_ids, kept as it was set.
     *
     * @return void
     */
    public function up(): void
    {
        // The table is the Settings plugin's, and a database built from nothing - the test one -
        // runs the application's migrations before the plugin has made it. Nothing is set there.
        if (!$this->hasTable('settings')) {
            return;
        }

        $this->execute(sprintf(
            "INSERT INTO settings (plugin, key, value, created, modified)
             SELECT 'core', 'sledovani_tv', jsonb_build_object('service_type_ids', value #> '%1\$s'), now(), now()
               FROM settings
              WHERE plugin = 'bookkeeping' AND key = 'debtors' AND value #> '%1\$s' IS NOT NULL
             ON CONFLICT (plugin, key) DO UPDATE SET value = settings.value || EXCLUDED.value, modified = now()",
            self::FORMER_PATH,
        ));
        $this->execute(sprintf(
            "UPDATE settings SET value = value #- '%1\$s', modified = now()
              WHERE plugin = 'bookkeeping' AND key = 'debtors' AND value #> '%1\$s' IS NOT NULL",
            self::FORMER_PATH,
        ));
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        if (!$this->hasTable('settings')) {
            return;
        }

        // the block of the blocking is there whenever anything of it was set; made where it is not
        $this->execute(
            "INSERT INTO settings (plugin, key, value, created, modified)
             SELECT 'bookkeeping', 'debtors', '{}'::jsonb, now(), now()
               FROM settings
              WHERE plugin = 'core' AND key = 'sledovani_tv' AND value -> 'service_type_ids' IS NOT NULL
             ON CONFLICT (plugin, key) DO NOTHING",
        );
        $this->execute(
            "UPDATE settings AS b
                SET value = jsonb_set(
                        b.value || jsonb_build_object('blocking', coalesce(b.value -> 'blocking', '{}'::jsonb)
                            || jsonb_build_object('services', coalesce(b.value #> '{blocking,services}', '{}'::jsonb)
                                || jsonb_build_object('sledovani_tv',
                                    coalesce(b.value #> '{blocking,services,sledovani_tv}', '{}'::jsonb)))),
                        '{blocking,services,sledovani_tv,service_type_ids}',
                        c.value -> 'service_type_ids'),
                    modified = now()
               FROM settings AS c
              WHERE b.plugin = 'bookkeeping' AND b.key = 'debtors'
                AND c.plugin = 'core' AND c.key = 'sledovani_tv' AND c.value -> 'service_type_ids' IS NOT NULL",
        );
        $this->execute(
            "DELETE FROM settings WHERE plugin = 'core' AND key = 'sledovani_tv'",
        );
    }
}
