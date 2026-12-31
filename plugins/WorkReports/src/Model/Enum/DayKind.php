<?php
declare(strict_types=1);

namespace WorkReports\Model\Enum;

use App\Service\WorkingCalendar;
use Cake\Database\Type\EnumLabelInterface;
use Cake\I18n\Date;
use Override;
use Settings\Utility\Settings;

/**
 * What kind of day a day is, which is what an on-call day is worth by.
 */
enum DayKind: string implements EnumLabelInterface
{
    case WorkingDay = 'working_day';
    case Weekend = 'weekend';
    case Holiday = 'holiday';

    /**
     * The kind of the day. A public holiday on a weekend is a holiday.
     *
     * @param \Cake\I18n\Date $day Day asked about.
     * @param \App\Service\WorkingCalendar $calendar Calendar to go by.
     * @return self
     */
    public static function of(Date $day, WorkingCalendar $calendar): self
    {
        return match (true) {
            $calendar->isHoliday($day) => self::Holiday,
            $calendar->isWeekend($day) => self::Weekend,
            default => self::WorkingDay,
        };
    }

    /**
     * What an on-call day of the kind is worth, as the settings say.
     *
     * @return float
     */
    public function onCallHours(): float
    {
        return (float)Settings::get('work_reports.on_call_hours.' . $this->value, 0);
    }

    /**
     * @return string
     */
    #[Override]
    public function label(): string
    {
        return match ($this) {
            self::WorkingDay => __d('work_reports', 'Working Day'),
            self::Weekend => __d('work_reports', 'Weekend'),
            self::Holiday => __d('work_reports', 'Public Holiday'),
        };
    }
}
