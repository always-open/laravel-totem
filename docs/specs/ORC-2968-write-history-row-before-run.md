---
schema-version: 1
status: active
superseded-by:
feature-area: run-once
created: 2026-12-11
implemented:
ticket: ORC-2968
jira-labels: []
requirements:
  registry-version:
  doc-version:
  in-scope: []
  out-of-scope: []
---

# ORC-2968 – Run once: write the history row before the command starts
> Spec file: `docs/specs/ORC-2968-write-history-row-before-run.md`

## Operational Summary
The Run once page now records a run in the history before the command starts.
A run that a timeout, a fatal error or a restart stops still leaves a history entry.
That entry names the command, the arguments, the user and the start time.
The history and the run page show such an entry as "Running / did not finish".
When the command ends or throws, Totem completes the same entry.
Runs recorded before this release still show Succeeded or Failed.
Totem still refuses a command outside the allowed list before it records anything.

## 1) Summary
`OneOffCommandRunner::run()` inserts the `one_off_command_runs` row before `Kernel::call()` and updates that row when the call returns or throws. A new nullable `finished_at` marks completion; `duration_ms` and `output` become nullable so a running row fits the schema, and the history and show pages render a row without `finished_at` as **Running / did not finish**.

## 2) Goals
- G1: A run interrupted before the command returns still leaves a history row.
- G2: One row per run, completed in place.
- G3: Existing (v13.5.0) rows keep their Succeeded/Failed rendering.

## 3) Non-goals
- NG1: Tagging v13.6.0. The PR adds the changelog entry under a v13.6.0 heading; the maintainer tags the release after merge (the run ends at a draft PR). Departure D1.
- NG2: Reporting failures to Nightwatch, retention for `one_off_command_runs`, light-mode warning contrast — `not planned` here; the card lists each as a separate change.
- NG3: The PeC dependency bump — ORC-2411.
- NG4: Distinguishing "still running" from "died" — Totem cannot tell them apart, so both read "Running / did not finish" as the card states.

## 4) Current Behavior (MEDIUM/HIGH)
- `src/OneOffCommandRunner.php` `run()` checks the allowlist, runs `Kernel::call()` inside `try/catch (Throwable)`, then calls `OneOffCommandRun::query()->create([...])` with every column. A process killed mid-command (max_execution_time, OOM, SIGKILL on rollout) never reaches `create()`.
- `database/migrations/2026_11_05_000000_create_one_off_command_runs_table.php` declares `duration_ms` and `output` NOT NULL.
- `src/OneOffCommandRun.php`: a null `exit_code` means the command threw; `succeeded()` is `exit_code === 0`.
- `resources/views/one-off-runs/index.blade.php` renders Duration as `{{ $run->duration_ms }} ms` and Exit code as `{{ $run->exit_code ?? 'None' }}`; `show.blade.php` renders a Succeeded/Failed label from `succeeded()`.

## 5) Proposed Behavior (MEDIUM/HIGH)
- After the allowlist check, `run()` creates the row with `command`, `arguments` (scrubbed as today), `user_id`, `user_email`, `started_at`; `duration_ms`, `exit_code`, `output`, `error`, `finished_at` null.
- After `Kernel::call()` returns or throws, `run()` updates that same model with `duration_ms`, `exit_code`, `output`, `error`, `finished_at = now` and returns it.
- `OneOffCommandRun` gains `finished_at` (fillable, `datetime` cast) and `finished(): bool`.
- Index page, unfinished row: Duration cell reads `Unknown`, Exit code cell reads `Running / did not finish`. Finished rows render exactly as today.
- Show page, unfinished row: the status label reads `Running / did not finish` (`uk-label uk-label-warning totem-run-status-unfinished`: `css/dark.css` tints it amber in both themes like the Succeeded and Failed labels, since UIkit's warning label puts white text on orange at about 2:1; without the re-published stylesheet it falls back to UIkit's warning label); Duration and Exit code read `Unknown`; Output reads `(None)`.
- User-visible: the new label for interrupted runs. Ops: upgraders run `php artisan migrate` and `php artisan totem:assets`.

### Confirmed departures from the card
- D1 (Fix 4, accepted): the card says "Add a changelog entry and tag v13.6.0". The PR adds the v13.6.0 changelog entry; the maintainer tags v13.6.0 on the merged commit after merge.

## 6) Acceptance Criteria (Contract)
- **AC1:** A run interrupted before the command returns leaves a row naming the command, arguments, user and start time, and it shows as not finished (`finished_at` null; history and show pages read "Running / did not finish").
- **AC2:** A run that completes or throws updates that same row: one row per run, no duplicate.
- **AC3:** A successful run shows Succeeded with exit code 0. A throwing run shows Failed with exit code None and the error text.
- **AC4:** A command outside the allowlist is refused before any row is written.
- **AC5:** Rows written by v13.5.0 keep showing Succeeded or Failed after the migration.
- **AC6:** The migration adds a nullable `finished_at` to `one_off_command_runs`, makes `duration_ms` and `output` nullable, and backfills existing rows' `finished_at`; rolling it back restores the v13.5.0 schema.
- **AC7:** `CHANGELOG.md` carries a v13.6.0 entry describing the change and the `php artisan migrate` upgrade step.

### Readings taken
- Card: "Backfill existing rows with `finished_at = updated_at`." The spec backfills `COALESCE(updated_at, created_at, started_at)`: the model always sets `updated_at`, but a row inserted outside Eloquent can carry null timestamps, and leaving it null would make it read as not finished, breaking AC5. Rows with `updated_at` set get exactly the card's value.
- Card: "a row with a null `finished_at` reads Running / did not finish" on the history page. The history table has no status column; the Exit code cell carries the text (the cell that otherwise reads `None` for a failure) and Duration reads `Unknown`.
- AC6 and AC7 restate the card's Fix steps 1 and 4 (minus the tag) as testable criteria.

## 7) Risk Classification
- **Risk:** MEDIUM
- **Why:** Limited schema change (column added, two columns relaxed to nullable, backfill) on a small audit table in a package consumed by PeC; no tenancy or auth surface; write path changes from one insert to insert+update.
- **Required Gates:** plan review of the migration inline (below); migration approval at Phase 6.

## 8) Design & Architecture (MEDIUM/HIGH)
### Data flow / control flow
- Request → `OneOffCommandRunsController::store` → `OneOffCommandRunner::run()` → allowlist check → `create()` row → `Kernel::call()` → `update()` row → redirect to show.

### Tenancy + Authorization
- Unchanged: Totem's `Totem::auth` gate fronts the routes; the package has no tenancy.

### Key components
- Models: `src/OneOffCommandRun.php`
- Services: `src/OneOffCommandRunner.php`
- Other: `resources/views/one-off-runs/index.blade.php`, `resources/views/one-off-runs/show.blade.php`, a new migration, `CHANGELOG.md`.

### Caching / Queues / Concurrency (if applicable)
- None. The run stays in-request. The runner opens no transaction of its own, so the row commits before the command starts and survives a killed process (unless a caller already holds a transaction).
- A row counts as finished when `finished_at` or `duration_ms` is set: v13.5.0 code still serving during a rolling deploy writes complete rows without `finished_at` after the backfill has run, and those must keep reading Succeeded/Failed (AC5).

## 9) Database Changes (if applicable)
### Schema
- Tables/columns: `one_off_command_runs.finished_at` timestamp nullable (plain `timestamp`, like `started_at`); `duration_ms` → nullable; `output` → nullable.
- Constraints: none added.
- Indexes: none. History orders by `started_at`, already indexed.

### Migrations & Safety
- New migration: `add_finished_at_to_one_off_command_runs_table` (extends `TotemMigration`, honours the connection and table prefix, uses `->change()` for the two columns).
- Expand/contract required? No: widening NOT NULL to NULL and adding a nullable column are additive; v13.5.0 code keeps writing every column.
- Lock/timeout considerations: the table holds one row per manual run (hundreds at most); the ALTERs and backfill are instant.
- Large table strategy: not applicable (small table).
- Rollback strategy: `down()` fills null `duration_ms` with 0 and null `output` with `''`, restores NOT NULL on both, and drops `finished_at`.

### Backfill / Data Repair (if applicable)
- One `UPDATE … SET finished_at = COALESCE(updated_at, created_at, started_at) WHERE finished_at IS NULL` inside `up()`; idempotent.

## 10) UI / API Changes (if applicable)
### UI Implementation Mode
- Backend-only: server-rendered Blade views in the package (`resources/views/one-off-runs/*`); no Filament, no Vue component, no CSS or compiled asset change.

## 12) Rollout & Rollback (when DB, config, or a staged deploy is involved)
- Feature flag? No.
- Deployment steps: release v13.6.0; consumers run `php artisan migrate`.
- Rollback steps: `php artisan migrate:rollback` for this migration, then downgrade the package.
- Data rollback notes: rollback writes 0 / `''` into unfinished rows' `duration_ms` / `output` so NOT NULL can return.

## 13) Test Plan (AC Mapping)
PHPUnit feature tests (this package uses PHPUnit + orchestra/testbench on SQLite).
- **AC1 →** `tests/Feature/OneOffCommandRunTest.php`: a fixture command whose `handle()` reads `one_off_command_runs` during its own run and finds one row with its command, arguments, user and `started_at`, and null `finished_at`; a row inserted with null `finished_at` renders "Running / did not finish" on the history page and the show page.
- **AC2 →** same file: after a succeeding and a throwing run, the table holds exactly one row, with the id the command saw during the run, and `finished_at` set.
- **AC3 →** existing tests `test_shows_a_zero_exit_code_as_succeeded`, `test_records_a_throwing_run_as_failed_with_a_null_exit_code_the_exception_and_the_output_before_it` keep passing.
- **AC4 →** existing `test_refuses_a_non_allowlisted_command_at_the_runner_running_and_recording_nothing` keeps passing.
- **AC5 →** a migration test: a v13.5.0-shaped row present before the new migration runs gets `finished_at` from `updated_at` (and from `started_at` when its timestamps are null) and renders Succeeded/Failed.
- **AC6 →** `tests/Feature/OneOffCommandRunsSchemaTest.php`: expected nullability map updated (`finished_at` true, `duration_ms` true, `output` true); `finished_at` type is `datetime`/`timestamp`; down() restores the v13.5.0 nullability and drops `finished_at`.
- **AC7 →** checked by the card audit (changelog text), no automated test.

## 14) Risks & Mitigations (MEDIUM/HIGH)
- Risk: `->change()` behaves differently across Laravel 12/13 and drivers.
    - Mitigation: Laravel ≥ 11 changes columns natively without doctrine/dbal; CI runs L12 and L13, prefer-lowest and prefer-stable.
- Risk: a consumer views an unfinished row in older views (`trim(null)`).
    - Mitigation: the show view reads `$run->output ?? ''`.

## 15) Open Questions (when any exist)
- None.
