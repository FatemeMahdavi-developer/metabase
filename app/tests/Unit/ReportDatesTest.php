<?php

namespace Tests\Unit;

use App\Domain\Analytics\ReportDates;
use Ariaieboy\Jalali\Jalali;
use Carbon\Carbon;
use PDO;
use Tests\TestCase;

class ReportDatesTest extends TestCase
{
    public function test_sql_calendar_matches_the_installed_engine_across_gregorian_leap_and_century_boundaries(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $boundaries = null;
        $expression = ReportDates::monthExpression(':day', 'sqlite', function ($value) use (&$boundaries) {
            $boundaries = $value;

            return ':calendar';
        });
        $statement = $pdo->prepare('SELECT '.$expression);
        foreach ([1900, 2000, 2024, 2025, 2100, 2400] as $year) {
            $start = Carbon::create($year, 1, 1);
            for ($offset = 0; $offset < $start->daysInYear; $offset += 17) {
                $date = $start->copy()->addDays($offset);
                $statement->execute(['day' => $date->toDateString(), 'calendar' => $boundaries]);
                $this->assertSame(Jalali::fromCarbon($date)->getMonth(), (int) $statement->fetchColumn(), $date->toDateString());
            }
        }
        $this->assertLessThan(7000, strlen($boundaries));
    }

    public function test_date_sort_keys_compare_instants_and_preserve_raw_values(): void
    {
        config(['app.timezone' => 'UTC']);
        $rows = [
            ['date' => '2025-03-21T00:30:00+03:30'],
            ['date' => '2025-03-20T21:15:00Z'],
            ['date' => '2025-03-20 20:59:59'],
        ];
        $result = ReportDates::decorate(['columns' => [['key' => 'date', 'type' => 'date']], 'rows' => $rows, 'meta' => []]);
        $keys = $result['columns'][0]['sort_values'];
        $this->assertSame($rows, $result['rows']);
        $this->assertLessThan($keys[$rows[0]['date']], $keys[$rows[2]['date']]);
        $this->assertLessThan($keys[$rows[1]['date']], $keys[$rows[0]['date']]);
        $this->assertSame(hash('sha256', json_encode([$result['columns'], $rows])), $result['meta']['result_signature']);
    }

    public function test_date_list_labels_and_partial_jalali_search_bounds_use_one_calendar(): void
    {
        config(['app.timezone' => 'UTC']);
        $this->assertSame(['2025-03-20' => '1403/12/30', '2025-03-21' => '1404/01/01'], ReportDates::labels(['value' => '2025-03-20, 2025-03-21']));
        $this->assertSame(['2025-03-21', '2026-03-21'], ReportDates::searchRange('1404'));
        $this->assertSame(['2025-02-19', '2025-03-21'], ReportDates::searchRange('1403/12'));
        $this->assertNull(ReportDates::searchRange('1404/12/30'));
    }
}
