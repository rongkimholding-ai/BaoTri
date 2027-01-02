<?php

namespace App\Helpers;

use App\Models\HolidayCalendar;
use Carbon\Carbon;

class BusinessTimeHelper
{
    const WORK_START_HOUR = 8;
    const WORK_END_HOUR = 17;

    /**
     * Tính số giây làm việc thực tế
     */
    public static function diffInBusinessSeconds(
        Carbon|string $start,
        Carbon|string $end,
        bool $includeSaturday = true,
        bool $includeSunday = false,
        bool $includeHoliday = false,
        ?string $severity = null
    ): int {

        $start = $start instanceof Carbon
            ? $start->copy()
            : Carbon::parse($start);

        $end = $end instanceof Carbon
            ? $end->copy()
            : Carbon::parse($end);

        if ($start->gte($end)) {
            return 0;
        }

        /**
         * CASE OVERRIDE:
         * severity = 1A => tính full time, bỏ working hours
         */
        if ($severity === '1A') {
            return $start->diffInSeconds($end);
        }

        $seconds = 0;
        $current = $start->copy();

        while ($current->lt($end)) {

            $date = $current->toDateString();

            $calendar = HolidayCalendar::query()
                ->whereDate('start_date', '<=', $date)
                ->whereDate('end_date', '>=', $date)
                ->first();

            if ($calendar) {

                if (!$includeHoliday && !$calendar->is_working_day) {
                    $current->addDay()->startOfDay();
                    continue;
                }

            } else {

                if (!$includeSaturday && $current->isSaturday()) {
                    $current->addDay()->startOfDay();
                    continue;
                }

                if (!$includeSunday && $current->isSunday()) {
                    $current->addDay()->startOfDay();
                    continue;
                }
            }

            $dayStart = $current->copy()->setTime(self::WORK_START_HOUR, 0, 0);
            $dayEnd   = $current->copy()->setTime(self::WORK_END_HOUR, 0, 0);

            $from = $current->greaterThan($dayStart)
                ? $current
                : $dayStart;

            $to = $end->lessThan($dayEnd)
                ? $end
                : $dayEnd;

            if ($from->lt($to)) {
                $seconds += $from->diffInSeconds($to);
            }

            $current->addDay()->startOfDay();
        }

        return $seconds;
    }

    /**
     * Format giây -> HH:MM:SS
     */
    public static function formatDuration(int $seconds): string
    {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $remainingSeconds = $seconds % 60;

        return sprintf(
            '%02d:%02d:%02d',
            $hours,
            $minutes,
            $remainingSeconds
        );
    }

    /**
     * Kiểm tra xem thời điểm hiện tại (hoặc chỉ định) có nằm trong giờ hành chính không.
     *
     * @param Carbon|null $time
     * @return bool
     */
    public static function isBusinessTime(Carbon $time = null): bool
    {
        $time = $time ? $time->copy() : Carbon::now();

        // Nếu không trong t2-t6 thì không phải giờ hành chính
        if ($time->isSaturday() || $time->isSunday()) {
            return false;
        }

        $start = $time->copy()->setTime(self::WORK_START_HOUR, 0, 0);
        $end   = $time->copy()->setTime(self::WORK_END_HOUR, 0, 0);

        // Kiểm tra có trong khoảng giờ hành chính hay không
        return $time->between($start, $end, false);
    }

    /**
     * Tính tổng thời gian trong khung giờ 08:00 - 17:00.
     * Không áp dụng điều kiện thứ, ngày lễ hoặc severity.
     */
    public static function diffInWorkingHourSeconds(
        Carbon|string $start,
        Carbon|string $end
    ): int {
        $timezone = config('app.timezone', 'Asia/Ho_Chi_Minh');

        $startAt = ($start instanceof Carbon
            ? $start->copy()
            : Carbon::parse($start, $timezone)
        )->setTimezone($timezone);

        $endAt = ($end instanceof Carbon
            ? $end->copy()
            : Carbon::parse($end, $timezone)
        )->setTimezone($timezone);

        if ($startAt->gte($endAt)) {
            return 0;
        }

        $seconds = 0;
        $currentDate = $startAt->copy()->startOfDay();

        while ($currentDate->lte($endAt)) {
            $dayStart = $currentDate->copy()->setTime(
                self::WORK_START_HOUR,
                0,
                0
            );

            $dayEnd = $currentDate->copy()->setTime(
                self::WORK_END_HOUR,
                0,
                0
            );

            // Lấy thời điểm bắt đầu nằm trong khung giờ làm việc
            $from = $startAt->greaterThan($dayStart)
                ? $startAt->copy()
                : $dayStart;

            // Lấy thời điểm kết thúc nằm trong khung giờ làm việc
            $to = $endAt->lessThan($dayEnd)
                ? $endAt->copy()
                : $dayEnd;

            if ($from->lt($to)) {
                $seconds += $to->getTimestamp() - $from->getTimestamp();
            }

            $currentDate->addDay();
        }

        return $seconds;
    }
}