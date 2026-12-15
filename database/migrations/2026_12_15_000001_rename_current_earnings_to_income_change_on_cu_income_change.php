<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $connections = ['asimo124_bills', 'asimo124_bills_test'];

    public function up(): void
    {
        $this->renameColumn('current_earnings', 'income_change');
    }

    public function down(): void
    {
        $this->renameColumn('income_change', 'current_earnings');
    }

    private function renameColumn(string $from, string $to): void
    {
        foreach ($this->connections as $connection) {
            // The test database may not have this table.
            if (! Schema::connection($connection)->hasTable('cu_income_change')) {
                continue;
            }

            if (! Schema::connection($connection)->hasColumn('cu_income_change', $from)) {
                continue;
            }

            // CHANGE works on every MySQL/MariaDB version without doctrine/dbal.
            DB::connection($connection)->statement(
                "ALTER TABLE `cu_income_change` CHANGE `{$from}` `{$to}` DECIMAL(10,2) NOT NULL"
            );
        }
    }
};
