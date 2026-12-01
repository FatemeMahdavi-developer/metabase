<?php

namespace App\Domain\Analytics;

use Ariaieboy\Jalali\CalendarUtils;
use Ariaieboy\Jalali\Jalali;
use Carbon\Carbon;
use Illuminate\Contracts\Support\Arrayable;

/** Jalali input and labels share the installed calendar engine; query values stay ISO. */
final class ReportDates
{
    public static function digits(string $value): string
    {
        return strtr(trim($value), array_combine(
            preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
            str_split('01234567890123456789'),
        ));
    }

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $value = self::digits($value);
        // ISO dates remain Gregorian, including historical years. Slash input is
        // the Jalali picker's display format; modern Gregorian slash input works too.
        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/D', $value, $parts)) {
            return $value;
        }
        [$year, $month, $day] = array_map('intval', array_slice($parts, 1));
        try {
            if ($year < 1700 && CalendarUtils::checkDate($year, $month, $day)) {
                return (new Jalali($year, $month, $day))->toCarbon()->format('Y-m-d');
            }
            if ($year >= 1700 && checkdate($month, $day, $year)) {
                return sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        } catch (\Throwable) {
            // Keep invalid input for the field's existing validation message.
        }

        return $value;
    }

    private static function instant(string $value): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,9})?)?(?: ?(?:Z|[+-]\d{2}(?::?\d{2})?))?)?$/D', $value)) {
            return null;
        }
        $parsed = date_parse($value);
        if ($parsed['warning_count'] || $parsed['error_count']) {
            return null;
        }
        try {
            $timezone = config('app.timezone');

            return Carbon::parse($value, $timezone)->setTimezone($timezone);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function format(string $value, string $format = 'Y/m/d H:i'): ?string
    {
        $date = self::instant($value);
        try {
            return $date ? Jalali::fromCarbon($date)->format($format) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Display labels for existing API/form responses; dates in text fields stay text in the UI. */
    public static function labels(mixed $data): array
    {
        if ($data instanceof Arrayable) {
            $data = $data->toArray();
        }
        $labels = [];
        if (is_array($data)) {
            foreach ($data as $value) {
                $labels += self::labels($value);
            }
        } elseif (is_string($data)) {
            foreach (explode(',', $data) as $value) {
                $value = trim($value);
                $label = self::format($value, strlen($value) === 10 ? 'Y/m/d' : 'Y/m/d H:i');
                if ($label !== null) {
                    $labels[$value] = $label;
                }
            }
        }

        return $labels;
    }

    /** Query rows retain original values for filtering, chronological sorting and CSV. */
    public static function decorate(array $result): array
    {
        foreach ($result['columns'] as &$column) {
            if (($column['type'] ?? null) !== 'date') {
                continue;
            }
            $column['display_values'] = [];
            $column['sort_values'] = [];
            foreach ($result['rows'] as $row) {
                $value = $row[$column['key']] ?? null;
                if (! is_string($value) || array_key_exists($value, $column['display_values'])) {
                    continue;
                }
                $date = self::instant($value);
                if ($date !== null) {
                    $column['sort_values'][$value] = (float) $date->format('U.u');
                    try {
                        $column['display_values'][$value] = Jalali::fromCarbon($date)->format('Y/m/d H:i');
                    } catch (\Throwable) {
                        // Dates outside the installed calendar's range still sort chronologically.
                    }
                }
            }
        }
        unset($column);
        $result['meta']['result_signature'] = hash('sha256', json_encode([$result['columns'], $result['rows']]));

        return $result;
    }

    /** Inclusive/exclusive ISO bounds let paged tables search the displayed Jalali date. */
    public static function searchRange(string $query, ?string $format = null, bool $dateOnly = false): ?array
    {
        $query = self::digits($query);
        if (! preg_match('/^(\d{4})(?:\/(\d{1,2})(?:\/(\d{1,2})(?:[ T](\d{1,2})(?::(\d{1,2}))?)?)?)?$/D', $query, $parts)) {
            return null;
        }
        $year = (int) $parts[1];
        $month = (int) ($parts[2] ?? 1);
        $day = (int) ($parts[3] ?? 1);
        $hour = (int) ($parts[4] ?? 0);
        $minute = (int) ($parts[5] ?? 0);
        if ($year >= 1700 || $hour > 23 || $minute > 59) {
            return null;
        }
        try {
            if (! CalendarUtils::checkDate($year, $month, $day)) {
                return null;
            }
            $jalali = new Jalali($year, $month, $day, $hour, $minute, 0, new \DateTimeZone(config('app.timezone')));
            $from = $jalali->toCarbon();
            $to = match (true) {
                isset($parts[5]) => $from->copy()->addMinute(),
                isset($parts[4]) => $from->copy()->addHour(),
                isset($parts[3]) => $from->copy()->addDay(),
                isset($parts[2]) => $jalali->addMonths()->toCarbon(),
                default => $jalali->addYears()->toCarbon(),
            };
            if ($dateOnly) {
                // A DATE is a local calendar midnight, not a timezone-bearing instant.
                $from = $from->isStartOfDay() ? $from : $from->copy()->addDay()->startOfDay();
                $to = $to->isStartOfDay() ? $to : $to->copy()->addDay()->startOfDay();
            }
            $format ??= $dateOnly ? 'Y-m-d' : (isset($parts[4]) ? 'Y-m-d H:i:s' : 'Y-m-d');

            return [$from->format($format), $to->format($format)];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Annual boundaries come from Ariaieboy, so SQL uses the same calendar as the picker. */
    public static function monthExpression(string $field, string $driver, ?callable $bind = null): string
    {
        static $boundaries;
        if ($boundaries === null) {
            $boundaries = '';
            $previousStart = null;
            // Supported year bounds of the installed Jalali calendar engine.
            for ($year = 560; $year <= 3798; $year++) {
                [$gregorianYear, $gregorianMonth, $gregorianDay] = CalendarUtils::toGregorian($year - 621, 1, 1);
                $start = Carbon::create($gregorianYear, $gregorianMonth, $gregorianDay)->dayOfYear;
                $offset = $previousStart === null ? 280 : Carbon::create($year - 1, 12, 31)->dayOfYear - $previousStart;
                // Two ASCII bytes per year keep native drill queries within their size limit.
                $boundaries .= chr($start).chr($offset - 200);
                $previousStart = $start;
            }
        }
        $lookup = $bind ? $bind($boundaries) : "'".$boundaries."'";
        $year = match ($driver) {
            'pgsql' => "CAST(EXTRACT(YEAR FROM $field) AS INTEGER)",
            'clickhouse' => "toYear($field)",
            default => "CAST(strftime('%Y', $field) AS INTEGER)",
        };
        $day = match ($driver) {
            'pgsql' => "CAST(EXTRACT(DOY FROM $field) AS INTEGER)",
            'clickhouse' => "toDayOfYear($field)",
            default => "CAST(strftime('%j', $field) AS INTEGER)",
        };
        $ascii = match ($driver) {
            'sqlite' => 'unicode', 'clickhouse' => 'ascii', default => 'ASCII'
        };
        $part = fn (int $offset): string => "$ascii(SUBSTR($lookup, (($year - 560) * 2 + $offset), 1))";
        $start = $part(1);
        $previous = '('.$part(2).' + 200)';
        $ordinal = "(CASE WHEN $day >= $start THEN $day - $start + 1 ELSE $day + $previous + 1 END)";
        $month = "CASE WHEN $ordinal <= 186 THEN CAST(($ordinal - 1) / 31 AS INTEGER) + 1 ELSE CAST(($ordinal - 187) / 30 AS INTEGER) + 7 END";

        return "(CASE WHEN $year BETWEEN 560 AND 3798 AND ($year > 560 OR $day >= $start) THEN $month ELSE NULL END)";
    }
}
