<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;

/** Loads the archive of one job (see Fetch). Started by the job itself; nothing to run by hand. */
final class FetchCommand extends Command
{
    protected $signature = 'worlds:fetch {job}';

    protected $description = 'Worlds: loads the archive of a world from its address (started by the panel itself)';

    protected $hidden = true;

    public function handle(): int
    {
        set_time_limit(0);
        $job = Job::query()->find((int) $this->argument('job'));
        $server = $job?->server();
        if ($job === null || $server === null || $job->status !== 'running' || $job->step !== 'fetch' || ! isset($job->data['link'])) {
            return self::SUCCESS;
        }
        (new Fetch($job, $server))->run(Crypt::decryptString($job->data['link']));

        return self::SUCCESS;
    }
}
