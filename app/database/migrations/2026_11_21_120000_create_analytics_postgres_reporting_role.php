<?php

use App\Domain\Analytics\PostgresReportingAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(PostgresReportingAccess::class)->provision(
            DB::connection($this->getConnection()),
            (string) config('analytics.reporting.role'),
            (string) config('analytics.reporting.password'),
            config('analytics.reporting.excluded_tables', []),
        );
    }

    public function down(): void
    {
        app(PostgresReportingAccess::class)->rollback(DB::connection($this->getConnection()));
    }
};
