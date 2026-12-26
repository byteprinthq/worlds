<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;
use Throwable;

/** Every hour: what waited long enough goes for good, and what was left behind by a break goes, too. */
final class Cleaner
{
    /** Uploads nobody did anything with, in seconds. */
    private const int UPLOAD = 6 * 3600;

    /** Asked before anything runs: is there a kept copy or a job that could leave something behind? */
    public static function waits(): bool
    {
        return (bool) rescue(fn (): bool => Job::query()->exists() || Kept::query()->exists() || Cache::get('worldx:uploads', []) !== [], false, false);
    }

    public static function run(float $until = INF): void
    {
        $days = Rules::number('days');
        $old = $days === 0 ? collect() : Kept::query()->where('created_at', '<', now()->subDays($days))->get();
        $busy = Job::query()->where('status', 'running')->pluck('server_id')->all();
        $packs = Job::query()->where('kind', 'pack')->where('status', 'done')->where('finished_at', '>', now()->subDays(8))->pluck('server_id')->all();
        $recent = Job::query()->where('finished_at', '>', now()->subDays(2))->pluck('server_id')->all();
        foreach (Server::query()->whereIn('id', array_diff(array_unique([...$old->pluck('server_id')->all(), ...$packs, ...$recent, ...array_keys(Cache::get('worldx:uploads', []))]), $busy))->get()->shuffle() as $server) {
            if (microtime(true) > $until) {
                break;
            }
            if (Round::leftOut($server->node_id)) {
                continue;
            }
            try {
                // Nobody begins anything in the meantime.
                Alone::on($server, fn () => self::server($server, $old->where('server_id', $server->id)->all()));
            } catch (Throwable $problem) {
                if (Round::noAnswer($problem)) {
                    Round::leaveOut($server->node_id);
                }
                // Its node does not answer, or somebody is at work there. The next hour comes.
            }
        }
        // One that got stuck may hold the only copy of something. It stays until a person decides.
        Job::query()->where('status', '!=', 'running')->where('finished_at', '<', now()->subDays(90))->where(fn ($query) => $query->whereNull('note')->orWhere('note', '!=', 'stuck'))->delete();
    }

    /** @param array<int, Kept> $old */
    private static function server(Server $server, array $old): void
    {
        $files = new Files($server);
        $there = $files->in(Names::FOLDER);
        $known = $stay = $held = [];
        foreach (Job::query()->where('server_id', $server->id)->get() as $job) {
            $known[(string) $job->id] = true;
            if ($job->ready() || $job->status === 'running' || $job->note === 'stuck') {
                $stay[(string) $job->id] = true;
                $held[$job->data['kept'] ?? 0] = true;
            }
        }
        // What was being brought back when it got stuck may lie half here and half there.
        $old = array_filter($old, fn (Kept $kept): bool => ! isset($held[$kept->id]));
        foreach (Kept::query()->where('server_id', $server->id)->whereKeyNot(array_values(array_map(fn (Kept $kept): int => $kept->id, $old)))->pluck('folder') as $folder) {
            $stay[basename((string) $folder)] = true;
        }
        $gone = array_flip(array_map(fn (Kept $kept): string => basename((string) $kept->folder), $old));
        $over = [];
        foreach ($there as $name => $one) {
            $name = (string) $name;
            // Only names we gave ourselves. A number nobody knows (the database was set back) may be the only copy of something, so it stays, too.
            $ours = preg_match('/^(\d+|in-[0-9a-f]{16}|set-\d{8}-\d{6}-[0-9a-f]{6})$/D', $name) === 1;
            if ($ours && ! isset($stay[$name]) && (isset($gone[$name]) || ($one['changed'] < time() - self::UPLOAD && (isset($known[$name]) || ! ctype_digit($name))))) {
                $over[] = Names::FOLDER.'/'.$name;
            }
        }
        if ($over !== []) {
            $files->remove(...$over);
        }
        foreach ($old as $kept) {
            $kept->delete();
        }
        if ($over !== [] && $files->in(Names::FOLDER) === []) {
            $files->remove(Names::FOLDER);
        }
    }
}
