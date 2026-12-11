<?php

namespace Studio\Totem;

/**
 * One allowlisted Artisan command run once from the "Run once" page, with what it printed and
 * how it ended.
 *
 * `user_email` is the runner's email at run time, so the record reads the same after the user
 * changes or is deleted. Both user columns are null when Totem's gate admitted a request with
 * nobody signed in.
 *
 * The row is written before the command starts, and `finished_at` and `duration_ms` are set
 * together once the command returns or throws. A row with both null never finished: it is still
 * running, or its process died, and `exit_code` and `output` are null too. A row with
 * `duration_ms` set and `finished_at` null finished too: v13.5.0 code, which does not know
 * `finished_at`, wrote it after the migration ran (a rolling deploy). On a finished row a null
 * `exit_code` means the command threw; `error` then holds the exception.
 *
 * `started_at` is stored like every other Totem timestamp: the app timezone's wall-clock time.
 */
class OneOffCommandRun extends TotemModel
{
    protected $table = 'one_off_command_runs';

    protected $fillable = [
        'command',
        'arguments',
        'user_id',
        'user_email',
        'started_at',
        'duration_ms',
        'exit_code',
        'output',
        'error',
        'finished_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'duration_ms' => 'integer',
        'exit_code' => 'integer',
        'user_id' => 'integer',
    ];

    /** Set by v13.6.0 on completion, or by v13.5.0 code, which always wrote `duration_ms`. */
    public function finished(): bool
    {
        return $this->finished_at !== null || $this->duration_ms !== null;
    }

    public function succeeded(): bool
    {
        return $this->exit_code === 0;
    }

    public function commandLine(): string
    {
        return trim($this->command.' '.$this->arguments);
    }
}
