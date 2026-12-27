<?php

namespace App\Support;

use Carbon\CarbonInterface;

final class Format
{
    public static function interval(int $minutes): string
    {
        return match (true) {
            $minutes < 60 => sprintf('Every %d minutes', $minutes),
            $minutes === 60 => 'Every hour',
            $minutes % 1440 === 0 => sprintf('Every %d day%s', intdiv($minutes, 1440), intdiv($minutes, 1440) === 1 ? '' : 's'),
            $minutes % 60 === 0 => sprintf('Every %d hours', intdiv($minutes, 60)),
            default => sprintf('Every %d minutes', $minutes),
        };
    }

    public static function utc(?CarbonInterface $value, string $format = 'Y-m-d H:i'): string
    {
        return $value === null ? 'Not available' : $value->utc()->format($format).' UTC';
    }

    public static function days(int $days): string
    {
        return $days === 1 ? '1 day' : $days.' days';
    }
}
