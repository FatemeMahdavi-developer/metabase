<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The host SOAR panel may already own its shared key/value settings.
        if (Schema::hasTable('settings')) {
            if (! Schema::hasColumns('settings', ['key', 'value'])) {
                throw new RuntimeException('The existing settings table must contain key and value columns.');
            }

            return;
        }

        Schema::create('settings', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
    }

    public function down(): void
    {
        // Shared application settings are retained on rollback, including on
        // hosts where this migration reused a table created by another module.
    }
};
