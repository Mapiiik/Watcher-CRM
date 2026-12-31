<?php
declare(strict_types=1);

namespace WorkReports\Test\TestCase\Model\Enum;

use App\Service\WorkingCalendar;
use Cake\I18n\Date;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use WorkReports\Model\Enum\DayKind;

/**
 * WorkReports\Model\Enum\DayKind Test Case
 */
#[CoversClass(DayKind::class)]
class DayKindTest extends TestCase
{
    /**
     * A public holiday on a Saturday is a holiday rather than a weekend.
     *
     * @param string $day Day asked about.
     * @param \WorkReports\Model\Enum\DayKind $kind Its kind.
     * @return void
     * @link \WorkReports\Model\Enum\DayKind::of()
     */
    #[TestWith(['2026-06-08', DayKind::WorkingDay])]
    #[TestWith(['2026-06-13', DayKind::Weekend])]
    #[TestWith(['2026-12-24', DayKind::Holiday])]
    #[TestWith(['2027-05-08', DayKind::Holiday])]
    public function testOf(string $day, DayKind $kind): void
    {
        $this->assertSame($kind, DayKind::of(new Date($day), new WorkingCalendar('CzechRepublic')));
    }
}
