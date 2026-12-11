<?php

namespace Studio\Totem\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Studio\Totem\Database\TotemMigration;
use Studio\Totem\Tests\TestCase;

/**
 * ORC-2968: the migration that lets a run row be written before the command starts. It adds a
 * nullable `finished_at`, relaxes `duration_ms` and `output` to nullable, and backfills
 * `finished_at` on rows v13.5.0 wrote; `down()` restores the v13.5.0 schema.
 *
 * The migration is found by its generator name, since the timestamp is stamped when it is
 * created. setUp has already run it; each test rolls it back to reach the v13.5.0 schema.
 */
class AddFinishedAtToOneOffCommandRunsMigrationTest extends TestCase
{
    private const V13_5_NULLABILITY = [
        'arguments' => true,
        'command' => false,
        'created_at' => true,
        'duration_ms' => false,
        'error' => true,
        'exit_code' => true,
        'id' => false,
        'output' => false,
        'started_at' => false,
        'updated_at' => true,
        'user_email' => true,
        'user_id' => true,
    ];

    private function migration(): TotemMigration
    {
        $paths = glob(__DIR__.'/../../database/migrations/*_add_finished_at_to_one_off_command_runs_table.php');
        $this->assertCount(1, $paths, 'Expected exactly one database/migrations/*_add_finished_at_to_one_off_command_runs_table.php.');

        $class = Str::studly(preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($paths[0], '.php')));
        if (class_exists($class, false)) {
            $migration = new $class;
        } else {
            $migration = require $paths[0];
            $migration = is_object($migration) ? $migration : new $class;
        }

        $this->assertInstanceOf(TotemMigration::class, $migration);

        return $migration;
    }

    /** @return array<string, bool> */
    private function nullability(): array
    {
        return collect(Schema::getColumns('one_off_command_runs'))
            ->mapWithKeys(fn (array $column) => [$column['name'] => $column['nullable']])
            ->sortKeys()
            ->all();
    }

    /**
     * The v13.5.0 column types, accepting the type names SQLite, MySQL and Postgres report (as
     * OneOffCommandRunsSchemaTest does), no `finished_at`, and exactly one index on `started_at`.
     */
    private function assertV135TypesAndIndex(): void
    {
        $types = collect(Schema::getColumns('one_off_command_runs'))
            ->mapWithKeys(fn (array $column) => [$column['name'] => $column['type_name']]);

        $this->assertArrayNotHasKey('finished_at', $types->all());
        $this->assertContains($types['duration_ms'], ['integer', 'int', 'int4']);
        $this->assertContains($types['exit_code'], ['integer', 'int', 'int4']);
        $this->assertContains($types['output'], ['text']);
        $this->assertContains($types['arguments'], ['text']);
        $this->assertContains($types['error'], ['text']);
        $this->assertContains($types['started_at'], ['datetime', 'timestamp']);

        $startedAtIndexes = collect(Schema::getIndexes('one_off_command_runs'))
            ->filter(fn (array $index) => $index['columns'] === ['started_at']);
        $this->assertCount(1, $startedAtIndexes, 'Expected exactly one index on started_at after rollback.');
    }

    private function showPath(int $id): string
    {
        return '/'.config('totem.web.route_prefix').'/one-off-runs/'.$id;
    }

    /** A row with exactly the columns v13.5.0 wrote, every one of them set by the runner. */
    private function insertV135Row(array $overrides): int
    {
        return DB::table('one_off_command_runs')->insertGetId(array_merge([
            'command' => 'legacy:command',
            'arguments' => null,
            'user_id' => null,
            'user_email' => 'legacy@example.com',
            'duration_ms' => 1234,
            'output' => "legacy output\n",
            'error' => null,
        ], $overrides));
    }

    /**
     * AC5 and the AC6 backfill: every v13.5.0 row gets `finished_at` =
     * COALESCE(updated_at, created_at, started_at), each fixture timestamp distinct so a wrong
     * operand shows, and keeps rendering Succeeded or Failed, never "Running / did not finish".
     */
    public function test_backfills_finished_at_on_v13_5_rows_so_they_keep_showing_succeeded_or_failed(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('one_off_command_runs', 'finished_at'));

        $succeeded = $this->insertV135Row([
            'arguments' => 'legacy-succeeded',
            'exit_code' => 0,
            'started_at' => '2026-11-20 09:59:58',
            'created_at' => '2026-11-20 10:00:00',
            'updated_at' => '2026-11-20 10:00:07',
        ]);
        $threw = $this->insertV135Row([
            'arguments' => 'legacy-threw',
            'exit_code' => null,
            'error' => 'RuntimeException: legacy boom',
            'started_at' => '2026-11-21 08:00:00',
            'created_at' => '2026-11-21 08:00:03',
            'updated_at' => '2026-11-21 08:00:05',
        ]);
        $noTimestamps = $this->insertV135Row([
            'arguments' => 'legacy-no-timestamps',
            'exit_code' => 3,
            'started_at' => '2026-11-22 07:30:00',
            'created_at' => null,
            'updated_at' => null,
        ]);
        $createdOnly = $this->insertV135Row([
            'arguments' => 'legacy-created-only',
            'exit_code' => 0,
            'started_at' => '2026-11-23 06:00:00',
            'created_at' => '2026-11-23 06:00:04',
            'updated_at' => null,
        ]);

        $migration->up();

        $finishedAt = DB::table('one_off_command_runs')->orderBy('id')->get()
            ->mapWithKeys(fn ($row) => [$row->id => $row->finished_at === null ? null : Carbon::parse($row->finished_at)->format('Y-m-d H:i:s')])
            ->all();

        $this->assertSame([
            $succeeded => '2026-11-20 10:00:07',
            $threw => '2026-11-21 08:00:05',
            $noTimestamps => '2026-11-22 07:30:00',
            $createdOnly => '2026-11-23 06:00:04',
        ], $finishedAt);

        // The backfill touches nothing else.
        $kept = DB::table('one_off_command_runs')->orderBy('id')->get(['id', 'exit_code', 'duration_ms', 'output'])
            ->map(fn ($row) => [(int) $row->id, $row->exit_code === null ? null : (int) $row->exit_code, (int) $row->duration_ms, $row->output])
            ->all();
        $this->assertSame([
            [$succeeded, 0, 1234, "legacy output\n"],
            [$threw, null, 1234, "legacy output\n"],
            [$noTimestamps, 3, 1234, "legacy output\n"],
            [$createdOnly, 0, 1234, "legacy output\n"],
        ], $kept);

        $this->signIn();

        foreach ([$succeeded, $createdOnly] as $id) {
            $this->get($this->showPath($id))
                ->assertOk()
                ->assertSee('totem-run-status-succeeded', false)
                ->assertSee('Succeeded')
                ->assertDontSee('Failed')
                ->assertDontSee('Running / did not finish');
        }

        foreach ([$threw, $noTimestamps] as $id) {
            $this->get($this->showPath($id))
                ->assertOk()
                ->assertSee('totem-run-status-failed', false)
                ->assertSee('Failed')
                ->assertDontSee('Succeeded')
                ->assertDontSee('Running / did not finish');
        }

        $history = $this->get('/'.config('totem.web.route_prefix').'/one-off-runs')->assertOk();
        $history->assertSee('legacy-succeeded')->assertSee('<td>1234 ms</td>', false);
        $this->assertSame(0, substr_count($history->getContent(), 'Running / did not finish'));
    }

    /**
     * AC6 rollback: down() restores the v13.5.0 schema exactly, writing 0 and '' into an
     * unfinished row so NOT NULL can return, and leaves a finished row's values alone; up()
     * then applies again cleanly.
     */
    public function test_rolls_back_to_the_v13_5_schema_filling_unfinished_rows_and_reapplies(): void
    {
        $migration = $this->migration();

        $finished = DB::table('one_off_command_runs')->insertGetId([
            'command' => 'totem:finished',
            'started_at' => '2026-12-01 10:00:00',
            'duration_ms' => 41,
            'exit_code' => 0,
            'output' => "kept output\n",
            'finished_at' => '2026-12-01 10:00:01',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:01',
        ]);
        $unfinished = DB::table('one_off_command_runs')->insertGetId([
            'command' => 'totem:unfinished',
            'started_at' => '2026-12-01 11:00:00',
            'duration_ms' => null,
            'exit_code' => null,
            'output' => null,
            'finished_at' => null,
            'created_at' => '2026-12-01 11:00:00',
            'updated_at' => '2026-12-01 11:00:00',
        ]);

        $migration->down();

        $this->assertSame(self::V13_5_NULLABILITY, $this->nullability());
        $this->assertV135TypesAndIndex();

        $rows = DB::table('one_off_command_runs')->orderBy('id')->get(['id', 'duration_ms', 'output'])
            ->map(fn ($row) => [(int) $row->id, $row->duration_ms === null ? null : (int) $row->duration_ms, $row->output])
            ->all();
        $this->assertSame([
            [$finished, 41, "kept output\n"],
            [$unfinished, 0, ''],
        ], $rows);

        $migration->up();

        $expected = array_merge(self::V13_5_NULLABILITY, ['duration_ms' => true, 'finished_at' => true, 'output' => true]);
        ksort($expected);
        $this->assertSame($expected, $this->nullability());
    }
}
