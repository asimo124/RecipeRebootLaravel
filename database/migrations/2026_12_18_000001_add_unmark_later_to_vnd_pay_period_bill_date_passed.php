<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * unmark_later: the bill is marked paid (is_enabled = 0) for a pay period, but the
 * user intends to mark it unpaid again later, so it shouldn't be deleted yet.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $connections = ['asimo124_bills', 'asimo124_bills_test'];

    private string $tableName = 'vnd_pay_period_bill_date_passed';

    public function up(): void
    {
        foreach ($this->connections as $connection) {
            if (! Schema::connection($connection)->hasTable($this->tableName)) {
                continue;
            }

            if (Schema::connection($connection)->hasColumn($this->tableName, 'unmark_later')) {
                continue;
            }

            Schema::connection($connection)->table($this->tableName, function (Blueprint $table) {
                $table->boolean('unmark_later')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->connections as $connection) {
            if (! Schema::connection($connection)->hasTable($this->tableName)) {
                continue;
            }

            if (! Schema::connection($connection)->hasColumn($this->tableName, 'unmark_later')) {
                continue;
            }

            Schema::connection($connection)->table($this->tableName, function (Blueprint $table) {
                $table->dropColumn('unmark_later');
            });
        }
    }
};
