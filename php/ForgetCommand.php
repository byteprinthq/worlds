<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pterodactyl\Models\Server;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/** For the owner who removes the extension for good: takes away what it kept. The worlds in their places stay as they are. */
#[AsCommand('worlds:forget')]
final class ForgetCommand extends Command
{
    protected $signature = 'worlds:forget {--force : Do not ask} {--also-stuck : Also delete parts of worlds that could not be put back and exist nowhere else}';

    protected $description = 'Delete what was kept to bring it back, the maps and the history. Do this right before you remove Worlds.';

    public function handle(): int
    {
        if (Job::query()->where('status', 'running')->exists()) {
            $this->error('Something is being done to a world. Wait until it is over.');

            return self::FAILURE;
        }
        if (! $this->option('also-stuck') && ($only = $this->only()) !== []) {
            $this->error('Parts of worlds lie here that could not be put back. There may be no other copy of them:');
            $this->table(['Server', 'World', 'Folder', 'Since'], $only);
            $this->line('Bring them back or delete them on the page Worlds of the server, or run this with --also-stuck to delete them for good.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm('Deleted worlds and reset parts cannot be brought back after this. Go on?')) {
            return self::FAILURE;
        }
        $left = 0;
        foreach ($this->servers() as $server) {
            try {
                $files = new Files($server);
                if ($files->facts(Names::FOLDER) !== null) {
                    $files->remove(Names::FOLDER);
                }
            } catch (Throwable) {
                $left++;
                $this->warn("$server->name: the node did not answer. The folder ".Names::FOLDER.' is still there.');
            }
        }
        foreach (['worldx_regions', 'worldx_kept', 'worldx_jobs'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::table('migrations')->whereIn('migration', ['2026_12_23_040000_create_worldx_tables', '2026_12_23_120000_add_seal_to_worldx_kept'])->delete();
        $this->info($left === 0 ? 'Done. Now remove the extension.' : 'Done, except for the servers above.');

        return self::SUCCESS;
    }

    /** @return iterable<Server> */
    private function servers(): iterable
    {
        return Server::query()->whereIn('id', Job::query()->select('server_id'))->orWhereIn('id', Kept::query()->select('server_id'))->get();
    }

    /** Work that got stuck, and folders nobody knows any more. @return list<list<string>> */
    private function only(): array
    {
        $all = [];
        foreach ($this->servers() as $server) {
            $jobs = Job::query()->where('server_id', $server->id)->get()->keyBy('id');
            foreach ($jobs->where('note', 'stuck') as $job) {
                $all[] = [$server->name, $job->world, $job->folder(), (string) $job->finished_at];
            }
            // Where the node does not answer nothing is deleted either.
            foreach (rescue(fn (): array => (new Files($server))->in(Names::FOLDER), [], false) as $name => $one) {
                if (ctype_digit((string) $name) && ! $jobs->has((int) $name) && ! Kept::query()->where('server_id', $server->id)->where('folder', Names::FOLDER."/$name")->exists()) {
                    $all[] = [$server->name, '?', Names::FOLDER."/$name", date('Y-m-d H:i:s', $one['changed'])];
                }
            }
        }

        return $all;
    }
}
