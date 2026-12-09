<?php
declare(strict_types=1);

namespace App\Test\TestCase\SledovaniTV;

use App\SledovaniTV\TelevisionServiceTypes;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Settings\Utility\Settings;

/**
 * App\SledovaniTV\TelevisionServiceTypes Test Case
 *
 * The list moved from the blocking of debtors to core in 5.17. The migration moves what was set,
 * and the former key is read while the new one is empty, so an installation is not left without
 * its television in between.
 */
#[CoversClass(TelevisionServiceTypes::class)]
class TelevisionServiceTypesTest extends TestCase
{
    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'plugin.Settings.Settings',
    ];

    /**
     * The list is read where it is set now, and blanks are no service type.
     *
     * @return void
     * @link \App\SledovaniTV\TelevisionServiceTypes::ids()
     */
    public function testTheListIsReadWhereItIsSet(): void
    {
        Settings::set(TelevisionServiceTypes::SETTING, [' 68291027-f4d5-4709-9fd2-b806a67ed011 ', '']);

        $this->assertSame(['68291027-f4d5-4709-9fd2-b806a67ed011'], TelevisionServiceTypes::ids());
        $this->assertTrue(TelevisionServiceTypes::includes('68291027-f4d5-4709-9fd2-b806a67ed011'));
        $this->assertFalse(TelevisionServiceTypes::includes('293ac783-3277-4fd7-b431-79b0d5cdcaf1'));
        $this->assertFalse(TelevisionServiceTypes::includes(null));
    }

    /**
     * Where nothing is set under core yet, the list under the blocking of debtors still counts.
     *
     * @return void
     * @link \App\SledovaniTV\TelevisionServiceTypes::ids()
     */
    public function testTheFormerPlaceCountsWhileTheNewOneIsEmpty(): void
    {
        Settings::set(TelevisionServiceTypes::SETTING, []);
        Settings::set(TelevisionServiceTypes::FORMER_SETTING, ['68291027-f4d5-4709-9fd2-b806a67ed011']);

        $this->assertSame(['68291027-f4d5-4709-9fd2-b806a67ed011'], TelevisionServiceTypes::ids());

        Settings::set(TelevisionServiceTypes::SETTING, ['293ac783-3277-4fd7-b431-79b0d5cdcaf1']);

        $this->assertSame(['293ac783-3277-4fd7-b431-79b0d5cdcaf1'], TelevisionServiceTypes::ids());
    }
}
