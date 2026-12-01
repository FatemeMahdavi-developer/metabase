<?php

namespace Tests\Feature;

use App\Domain\Analytics\Drivers\ClickHouseDriver;
use App\Domain\Analytics\Drivers\ProvidesResultColumns;
use App\Domain\Analytics\Drivers\SqliteDriver;
use Illuminate\Support\Facades\Http;
use PDO;
use RuntimeException;
use Tests\TestCase;

class AnalyticsResultColumnMetadataTest extends TestCase
{
    public function test_clickhouse_uses_result_types_for_nullable_date_aliases_without_converting_text_or_compound_values(): void
    {
        Http::preventStrayRequests();
        $metadata = [
            ['name' => 'order_at', 'type' => 'Nullable(Date)'],
            ['name' => 'event_at', 'type' => "LowCardinality(Nullable(DateTime64(3, 'Asia/Tehran')))"],
            ['name' => 'text_at', 'type' => 'String'],
            ['name' => 'date_list', 'type' => 'Array(Date)'],
            ['name' => 'date_record', 'type' => 'Tuple(Date, UInt8)'],
            ['name' => 'quantity', 'type' => 'UInt64'],
            ['name' => 'enabled', 'type' => 'Bool'],
        ];
        $rows = [['order_at' => null, 'event_at' => null, 'text_at' => '2026-11-29', 'date_list' => ['2026-11-29'], 'date_record' => ['2026-11-29', 1], 'quantity' => '42', 'enabled' => true]];
        Http::fake(['http://metadata.test:8123/*' => Http::response(['meta' => $metadata, 'data' => $rows])]);
        $driver = $this->driver();

        $this->assertInstanceOf(ProvidesResultColumns::class, $driver);
        $this->assertSame($rows, $driver->select('SELECT * FROM orders'));
        $columns = $driver->resultColumns();
        $this->assertSame(['date', 'date', 'text', 'text', 'text', 'number', 'boolean'], array_column($columns, 'type'));
        $this->assertSame(array_column($metadata, 'name'), array_column($columns, 'key'));
        $this->assertSame(array_column($metadata, 'name'), array_column($columns, 'label'));
        $this->assertSame(array_column($metadata, 'type'), array_column($columns, 'raw_type'));
    }

    public function test_clickhouse_preserves_empty_result_columns_and_replaces_previous_query_metadata(): void
    {
        Http::preventStrayRequests();
        Http::fake(['http://metadata.test:8123/*' => Http::sequence()
            ->push(['meta' => [['name' => 'first_date', 'type' => 'DateTime']], 'data' => [['first_date' => null]]])
            ->push(['meta' => [['name' => 'empty_date', 'type' => 'Nullable(Date32)']], 'data' => []])
            ->push(['meta' => [['name' => 'name', 'type' => 'String']], 'data' => [['name' => '2026-11-29']]])]);
        $driver = $this->driver();
        $this->assertSame([], $driver->resultColumns());
        $driver->select('SELECT first_date FROM orders');
        $this->assertSame('first_date', $driver->resultColumns()[0]['key']);
        $this->assertSame([], $driver->select('SELECT empty_date FROM orders WHERE 0'));
        $this->assertSame([['key' => 'empty_date', 'label' => 'empty_date', 'type' => 'date', 'raw_type' => 'Nullable(Date32)']], $driver->resultColumns());
        $driver->select('SELECT name FROM orders');
        $this->assertSame([['key' => 'name', 'label' => 'name', 'type' => 'text', 'raw_type' => 'String']], $driver->resultColumns());
    }

    public function test_clickhouse_clears_metadata_when_binding_or_http_execution_fails(): void
    {
        Http::preventStrayRequests();
        $success = ['meta' => [['name' => 'date', 'type' => 'Date']], 'data' => [['date' => '2026-11-29']]];
        Http::fake(['http://metadata.test:8123/*' => Http::sequence()->push($success)->push($success)->push([], 500)]);
        $driver = $this->driver();
        $driver->select('SELECT date FROM orders');
        $this->assertNotEmpty($driver->resultColumns());
        try {
            $driver->select('SELECT :missing');
            $this->fail('Missing binding was accepted.');
        } catch (RuntimeException) {
            $this->assertSame([], $driver->resultColumns());
        }
        $driver->select('SELECT date FROM orders');
        $this->assertNotEmpty($driver->resultColumns());
        try {
            $driver->select('SELECT invalid FROM orders');
            $this->fail('Failed response was accepted.');
        } catch (RuntimeException) {
            $this->assertSame([], $driver->resultColumns());
        }
    }

    public function test_clickhouse_responses_without_metadata_remain_compatible_and_clear_stale_types(): void
    {
        Http::preventStrayRequests();
        Http::fake(['http://metadata.test:8123/*' => Http::sequence()
            ->push(['meta' => [['name' => 'date', 'type' => 'Date']], 'data' => [['date' => null]]])
            ->push(['data' => [['value' => 42]]])]);
        $driver = $this->driver();
        $driver->select('SELECT date FROM orders');
        $this->assertNotEmpty($driver->resultColumns());
        $this->assertSame([['value' => 42]], $driver->select('SELECT 42 AS value'));
        $this->assertSame([], $driver->resultColumns());
    }

    public function test_sqlite_captures_numeric_expression_types_before_cursor_exhaustion(): void
    {
        $path = storage_path('framework/column-metadata-'.bin2hex(random_bytes(6)).'.sqlite');
        $fixture = new PDO('sqlite:'.$path);
        $fixture->exec('CREATE TABLE metadata_fixture (id INTEGER)');
        unset($fixture);
        try {
            $driver = new SqliteDriver(['path' => $path]);
            $rows = $driver->select("SELECT 1 AS integer_value, 1.5 AS decimal_value, COUNT(*) AS total, CAST('2026-11-29' AS TEXT) AS iso_text");
            $this->assertSame([['integer_value' => 1, 'decimal_value' => 1.5, 'total' => 1, 'iso_text' => '2026-11-29']], $rows);
            $this->assertSame(['integer_value' => 'number', 'decimal_value' => 'number', 'total' => 'number', 'iso_text' => 'text'], array_column($driver->resultColumns(), 'type', 'key'));
        } finally {
            unset($driver);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function driver(): ClickHouseDriver
    {
        return new ClickHouseDriver(['host' => 'metadata.test', 'port' => 8123, 'database' => 'default']);
    }
}
