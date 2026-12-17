<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $connections = ['asimo124_bills', 'asimo124_bills_test'];

    public function up(): void
    {
        foreach ($this->connections as $connection) {
            if (! Schema::connection($connection)->hasTable('cu_loan')) {
                continue;
            }

            if (Schema::connection($connection)->hasColumn('cu_loan', 'exclude_from_total_debt')) {
                continue;
            }

            Schema::connection($connection)->table('cu_loan', function (Blueprint $table) {
                $table->boolean('exclude_from_total_debt')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->connections as $connection) {
            if (! Schema::connection($connection)->hasTable('cu_loan')) {
                continue;
            }

            if (! Schema::connection($connection)->hasColumn('cu_loan', 'exclude_from_total_debt')) {
                continue;
            }

            Schema::connection($connection)->table('cu_loan', function (Blueprint $table) {
                $table->dropColumn('exclude_from_total_debt');
            });
        }
    }
};
