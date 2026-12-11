<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Studio\Totem\Database\TotemMigration;

class AddFinishedAtToOneOffCommandRunsTable extends TotemMigration
{
    /**
     * Lets a run row be written before the command starts: `finished_at` stays null until the
     * command returns or throws, and `duration_ms` and `output` stay null until then too. Rows
     * written before this migration all finished, so they get `finished_at` from their own
     * timestamps, falling back to `started_at` for a row inserted without them.
     *
     * @return void
     */
    public function up()
    {
        Schema::connection($this->getConnection())
            ->table($this->prefix().'one_off_command_runs', function (Blueprint $table) {
                $table->integer('duration_ms')->nullable()->change();
                $table->text('output')->nullable()->change();
                $table->timestamp('finished_at')->nullable();
            });

        $connection = DB::connection($this->getConnection());

        $connection->table($this->prefix().'one_off_command_runs')
            ->whereNull('finished_at')
            ->update(['finished_at' => $connection->raw('COALESCE(updated_at, created_at, started_at)')]);
    }

    /**
     * Reverse the migrations. A run that never finished gets a zero duration and empty output so
     * both columns can be NOT NULL again.
     *
     * @return void
     */
    public function down()
    {
        $connection = DB::connection($this->getConnection());

        $connection->table($this->prefix().'one_off_command_runs')
            ->whereNull('duration_ms')
            ->update(['duration_ms' => 0]);
        $connection->table($this->prefix().'one_off_command_runs')
            ->whereNull('output')
            ->update(['output' => '']);

        Schema::connection($this->getConnection())
            ->table($this->prefix().'one_off_command_runs', function (Blueprint $table) {
                $table->integer('duration_ms')->nullable(false)->change();
                $table->text('output')->nullable(false)->change();
                $table->dropColumn('finished_at');
            });
    }
}
