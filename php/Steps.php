<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Contracts\Servers\SendsServerPower;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * The work of a job, step by step. Every step can run again without harm: it looks at what is there and does only what is missing.
 * What takes long stops after a while and goes on in the next turn, so that other work of the panel gets its turn, too.
 */
final class Steps
{
    private const int NEXT = 0;

    private const int WAIT = 3;

    /** Seconds one turn works before it hands over. */
    private const int TURN = 35;

    /** Seconds until a server that does not stop, a start without an end or an archive that does not get ready is given up. */
    private const int STOP = 180;

    private const int START = 300;

    private const int ARCHIVE = 3600;

    /** An archive that does not grow for so long is ready. The node does not say it by itself once nobody waits for the answer. */
    private const int STILL = 30;

    private const array PERCENT = ['fetch' => 1, 'read' => 5, 'unpack' => 25, 'place' => 60, 'stop' => 5, 'copy' => 10, 'arrange' => 79, 'pack' => 15, 'move' => 60, 'sift' => 50, 'bin' => 60, 'props' => 80, 'start' => 88, 'watch' => 92, 'look' => 0, 'mend' => 50];

    private Server $server;

    private Files $files;

    private Host $host;

    private float $until = 0;

    public function __construct(private readonly SendsServerPower $power) {}

    /** @return int seconds to wait before the next step */
    public function run(Job $job): int
    {
        $server = $job->server();
        if ($server === null) {
            return self::NEXT;
        }
        $this->server = $server;
        $this->host = new Host($server);
        $this->files = $this->host->files;
        $this->until = microtime(true) + self::TURN;
        // What is written down on the way belongs to the person who asked for it.
        if (($user = $job->user()) !== null) {
            Auth::setUser($user);
        }
        try {
            if ($job->cancel && $job->cancellable()) {
                $this->undo($job, 'cancelled', 'cancelled');

                return self::NEXT;
            }
            throw_if($server->isSuspended() || $server->transfer !== null || $server->status !== null, Refused::class, 'busy');

            return $this->{$job->step}($job);
        } catch (Refused $problem) {
            $this->give($job, $problem->getMessage(), $problem->detail);
        } catch (Throwable $problem) {
            if ($problem instanceof DaemonConnectionException && Files::full($problem)) {
                $this->give($job, 'disk');

                return self::NEXT;
            }
            // The node may be away for a moment.
            $again = ($job->data['again'] ?? 0) + 1;
            if ($again <= 5) {
                $this->remember($job, ['again' => $again]);

                return self::WAIT * $again;
            }
            report($problem);
            $this->give($job, 'node');
        } finally {
            Auth::forgetGuards();
        }

        return self::NEXT;
    }

    /** It cannot go on. Once the server is started again everything is done, and its files are its own: then nothing is moved back any more. */
    private function give(Job $job, string $note, ?string $detail = null): void
    {
        if (in_array($job->step, ['start', 'watch'], true)) {
            $this->finish($job, 'no_answer');
        } else {
            $this->undo($job, 'failed', $note, $detail);
        }
    }

    private function stop(Job $job): int
    {
        if ($this->host->off()) {
            return $this->forward($job);
        }
        if (! isset($job->data['stopping'])) {
            // It was off when this was asked for and somebody started it since. Then it has to run again afterwards, and the person has to be allowed to do that.
            if (! ($job->data['was_running'] ?? false)) {
                throw_unless($job->user()?->can('control.stop', $this->server) && $job->user()->can('control.start', $this->server), Refused::class, 'started');
                $job->steps = array_values(array_unique([...$job->steps, 'start', 'watch']));
            }
            $this->power->send($this->server, 'stop');
            $this->remember($job, ['stopping' => time(), 'told' => time(), 'was_running' => true]);
        } elseif (time() - $job->data['stopping'] > self::STOP) {
            // Nobody is thrown out by force here: that can damage a world.
            throw new Refused('stop');
        } elseif (time() - $job->data['told'] > 20) {
            // A server that was only just starting may not have heard it.
            $this->power->send($this->server, 'stop');
            $this->remember($job, ['told' => time()]);
        }

        return self::WAIT;
    }

    /** Somebody may have started the server again in the meantime. */
    private function quiet(Job $job): void
    {
        throw_if(in_array('stop', $job->steps, true) && ! $this->host->off(), Refused::class, 'started');
    }

    private function copy(Job $job): int
    {
        $this->quiet($job);
        $data = $job->data;
        if (! isset($data['walk'])) {
            foreach ($data['copy'] as [, $to]) {
                throw_if($this->files->facts($to) !== null, Refused::class, 'exists', $to);
            }
            $this->remember($job, ['walk' => array_map(fn (array $pair): array => [...$pair, true], $data['copy']), 'copying' => true, 'bytes' => 0]);
            $job->save();
        }
        // A turn that broke off may have left copies beside the files of the world.
        $this->sweep($job);
        while (($job->data['walk'] ?? []) !== []) {
            if ($this->cancelled($job)) {
                return self::NEXT;
            }
            [$from, $to, $outer] = $job->data['walk'][0];
            $here = $this->files->in($from);
            $this->files->folder($to);
            $there = $this->files->in($to);
            $deeper = $todo = [];
            foreach ($here as $name => $one) {
                $name = (string) $name;
                if ($one['folder']) {
                    $deeper[] = ["$from/$name", "$to/$name", false];
                } elseif (! ($outer && in_array($name, ['session.lock', 'uid.dat'], true)) && ! isset($there[$name])) {
                    // Two worlds with the same uid.dat are not loaded by Bukkit; it makes a new one.
                    $todo[] = $name;
                }
            }
            while ($todo !== []) {
                $some = [];
                for ($bytes = 0; $todo !== [] && count($some) < 40 && $bytes < 100_000_000;) {
                    $some[] = $name = array_shift($todo);
                    $bytes += $here[$name]['size'];
                }
                $this->files->copy($from, $to, $some, $here, function (array $copies) use ($job): void {
                    $this->remember($job, ['pending' => $copies]);
                    $job->save();
                });
                $this->remember($job, ['pending' => null, 'bytes' => ($job->data['bytes'] ?? 0) + $bytes]);
                $this->percent($job, 'copy', $job->data['bytes'], $job->data['total'] ?? 0);
                $job->save();
                if ($todo !== [] && microtime(true) > $this->until) {
                    return self::NEXT;
                }
            }
            // Every file has to be there in full.
            $there = $this->files->in($to);
            foreach ($here as $name => $one) {
                if (! $one['folder'] && ! ($outer && in_array($name, ['session.lock', 'uid.dat'], true)) && ($there[$name]['size'] ?? -1) !== $one['size']) {
                    throw new Refused('copy', (string) $name);
                }
            }
            $this->remember($job, ['walk' => [...array_slice($job->data['walk'], 1), ...$deeper]]);
            $job->save();
            if (microtime(true) > $this->until) {
                return self::NEXT;
            }
        }

        return $this->forward($job);
    }

    /** Asked while the work goes on, so that nobody waits long; the next turn puts everything back. */
    private function cancelled(Job $job): bool
    {
        return (bool) Job::query()->whereKey($job->id)->value('cancel');
    }

    private function sweep(Job $job): void
    {
        $pending = $job->data['pending'] ?? null;
        if ($pending === null) {
            return;
        }
        $there = $this->files->in(dirname($pending[0]));
        $left = array_filter($pending, fn (string $path): bool => isset($there[basename($path)]));
        if ($left !== []) {
            $this->files->remove(...$left);
        }
        $this->remember($job, ['pending' => null]);
    }

    private function pack(Job $job): int
    {
        $this->quiet($job);
        $archives = fn (): array => array_filter($this->files->in(''), fn (string|int $name): bool => preg_match('/^archive-.*\.tar\.gz$/', (string) $name) === 1, ARRAY_FILTER_USE_KEY);
        if (! isset($job->data['packing'])) {
            $this->files->folder($job->folder());
            $this->remember($job, ['packing' => time(), 'others' => array_map(strval(...), array_keys($archives()))]);
            $job->save();
            $name = $this->files->pack('', $job->data['folders'], 45);
            if ($name !== null) {
                return $this->packed($job, $name);
            }

            return self::WAIT;
        }
        $new = array_filter($archives(), fn (string|int $name): bool => ! in_array((string) $name, $job->data['others'], true), ARRAY_FILTER_USE_KEY);
        if ($new === [] && $this->files->facts($this->archive($job)) !== null) {
            // It lies in its place already; a break came before that was written down.
            return $this->packed($job, '');
        }
        if ($new === []) {
            // The turn ended before the node began, or the node gave up.
            throw_if(($job->data['size'] ?? 0) > 0 || time() - $job->data['packing'] > 120, Refused::class, 'pack');

            return self::WAIT;
        }
        throw_if(count($new) > 1, Refused::class, 'pack_two');
        throw_if(time() - $job->data['packing'] > self::ARCHIVE, Refused::class, 'slow');
        $name = (string) array_key_first($new);
        $size = $new[$name]['size'];
        if ($size !== ($job->data['size'] ?? -1)) {
            $this->remember($job, ['size' => $size, 'grew' => time()]);
            $this->percent($job, 'pack', $size, $job->data['total'] ?? 0);

            return self::WAIT;
        }

        return time() - $job->data['grew'] >= self::STILL ? $this->packed($job, $name) : self::WAIT * 2;
    }

    private function archive(Job $job): string
    {
        return $job->folder().'/'.str_replace(' ', '_', basename($job->world)).'.tar.gz';
    }

    private function packed(Job $job, string $name): int
    {
        $archive = $this->archive($job);
        if ($name !== '') {
            $this->files->move([[$name, $archive]]);
        }
        $this->remember($job, ['archive' => $archive, 'size' => $this->files->facts($archive)['size'] ?? 0]);

        return $this->forward($job);
    }

    /** The download runs by itself (see Fetch); this only starts it and looks how far it is. */
    private function fetch(Job $job): int
    {
        if (! isset($job->data['launched'])) {
            // Two people at once, or ten: the others wait here.
            $started = Cache::lock('worldx:fetch:start', 30)->get(function () use ($job): bool {
                if (! Fetch::room()) {
                    return false;
                }
                $this->files->folder($job->data['sent']);
                $this->remember($job, ['launched' => time(), 'waiting' => null]);
                $job->save();
                Fetch::launch($job->id);

                return true;
            });
            if ($started !== true) {
                $this->remember($job, ['waiting' => true]);

                return self::WAIT * 2;
            }

            return 2;
        }
        $state = Fetch::state($job->id);
        if (($state['trouble'] ?? null) !== null) {
            throw new Refused($state['trouble'], $state['detail']);
        }
        if ($state['done'] ?? false) {
            $this->remember($job, ['from' => $state['file'], 'got' => $state['got'], 'size' => $state['size'], 'link' => null]);

            return $this->forward($job);
        }
        // The process ended without a word: the panel was restarted in the middle, or the machine.
        throw_if($state === null || $state['alive'] < time() - Fetch::STALE, Refused::class, 'fetch_broken');
        $this->remember($job, ['got' => $state['got'], 'size' => $state['size']]);
        if ($state['size'] > 0) {
            $job->percent = max($job->percent, (int) (1 + 54 * $state['got'] / $state['size']));
        }

        return 2;
    }

    private function read(Job $job): int
    {
        $archive = $job->data['from'];
        $facts = $this->files->facts($archive) ?? throw new Refused('lost', basename($archive));
        throw_if($facts['size'] > Rules::number('archive') * 1024 * 1024, Refused::class, 'too_large');
        $kind = Entries::kind($this->files->head($archive, 16)) ?? throw new Refused('archive');
        // The node goes by the name, too, so the name has to say what it is.
        throw_unless(preg_match($kind === 'zip' ? '/\.zip$/i' : '/\.(tar\.gz|tgz)$/i', $archive), Refused::class, 'archive');
        // A zip is read twice, both in one turn.
        $until = time() + 270;
        $entries = Entries::read($kind, $facts['size'], fn (callable $take) => $this->files->pour($archive, $take(...), max(1, $until - time())), Rules::number('unpacked') * 1024 * 1024);
        $choices = $entries->choices();
        if (count($choices) > 1 && ! isset($job->data['pick'])) {
            // Nothing is unpacked yet. The archive waits, and the page asks which of the worlds is wanted.
            $this->remember($job, ['choices' => array_slice($choices, 0, 50)]);
            $job->forceFill(['status' => 'done', 'note' => 'choose', 'finished_at' => now()]);

            return self::NEXT;
        }
        // Said before the node starts to unpack, not after it has stopped half way.
        throw_if($this->server->disk > 0 && $this->host->used() + $entries->size() > $this->server->disk * 1024 * 1024, Refused::class, 'disk');
        $this->remember($job, ['parts' => $entries->world($job->data['pick'] ?? null), 'last' => $entries->last(), 'total' => $entries->size()]);

        return $this->forward($job);
    }

    private function unpack(Job $job): int
    {
        $into = $job->folder().'/x';
        [$last, $size] = $job->data['last'];
        if (! isset($job->data['unpacking'])) {
            $this->files->folder($into);
            $this->remember($job, ['unpacking' => time()]);
            $job->save();
            if (! $this->files->unpack($job->data['from'], $into, 45)) {
                return self::WAIT;
            }
        }
        if (($this->files->facts("$into/$last")['size'] ?? -1) !== $size) {
            throw_if(time() - $job->data['unpacking'] > self::ARCHIVE / 2, Refused::class, 'slow');

            return self::WAIT * 2;
        }

        return $this->forward($job);
    }

    private function place(Job $job): int
    {
        $inside = $job->folder().'/x';
        $pairs = [];
        $lost = [];
        foreach (['world' => '', 'nether' => '_nether', 'end' => '_the_end'] as $part => $tail) {
            $folder = $job->data['parts'][$part] ?? null;
            if ($folder === null) {
                continue;
            }
            $from = $folder === '' ? $inside : "$inside/$folder";
            $to = $job->data['to'].$tail;
            $pairs[] = [$from, $to];
            foreach (array_keys(array_intersect_key($this->files->in($from), ['session.lock' => 0, 'uid.dat' => 0])) as $name) {
                $lost[] = "$from/$name";
            }
        }
        // Only a world we can read ourselves is put where the server finds it.
        if ($this->files->facts($pairs[0][0].'/level.dat') !== null) {
            try {
                new Level(['level.dat' => $this->files->text($pairs[0][0].'/level.dat')]);
            } catch (Damaged) {
                throw new Refused('damaged');
            }
        }
        if ($lost !== []) {
            $this->files->remove(...$lost);
        }
        if (! isset($job->data['phases'])) {
            $this->remember($job, ['phases' => [$pairs], 'phase' => 0]);
            $job->save();
        }
        $this->phases($job);

        return $this->forward($job);
    }

    private function move(Job $job): int
    {
        $this->quiet($job);
        $this->phases($job);
        if (($job->data['part'] ?? null) === 'end' && $job->kind === 'reset') {
            $this->forgetDragon($job);
        }

        return $this->forward($job);
    }

    /**
     * Puts the files of a world where the software of the server reads them: the shared files of a world of Paper where the others have them,
     * its Nether and End from beside the world into it; for Paper, old folders beside a newer world of the others go aside. A copy of the
     * world as it was has been made before.
     */
    private function arrange(Job $job): int
    {
        $this->quiet($job);
        if (! isset($job->data['phases'])) {
            $world = World::find($this->files, $job->data['to']) ?? throw new Refused('gone');
            $aside = $over = $in = [];
            if (($job->data['fit'] ?? 'carry') === 'keep') {
                // The same names as the extension Versions gives them.
                $in = array_map(fn (string $folder): array => [$folder, "{$folder}_before_{$job->id}"], Fit::beside($this->files, $world)['stale']);
            } else {
                foreach (Fit::SHARED as $one) {
                    $from = "$world->folder/".Fit::INSIDE."/$one.dat";
                    $to = "$world->folder/".Fit::OUTSIDE."/$one.dat";
                    if ($this->files->facts($from) === null) {
                        continue;
                    }
                    $in[] = [$from, $to];
                    // One left from an earlier time under the other software gives way; the copy has it.
                    if ($this->files->facts($to) !== null) {
                        $aside = [$job->folder(), "{$job->folder()}/old"];
                        $over[] = [$to, "{$job->folder()}/old/$one.dat"];
                    }
                }
                if ($in !== []) {
                    foreach ([Names::FOLDER, ...$aside, "$world->folder/data", "$world->folder/".Fit::OUTSIDE] as $folder) {
                        if ($this->files->facts($folder) === null) {
                            $this->files->folder($folder);
                        }
                    }
                }
                array_push($in, ...Fit::beside($this->files, $world)['join']);
            }
            $this->remember($job, ['phases' => [$over, $in], 'phase' => 0]);
        }
        $this->phases($job);

        return $this->forward($job);
    }

    /** Several rounds of moving, one after the other. Which one it is at is written down before it begins. */
    private function phases(Job $job): void
    {
        while (isset($job->data['phases'][$job->data['phase'] ?? 0])) {
            $phase = $job->data['phase'] ?? 0;
            $this->remember($job, ['moving' => true]);
            $job->save();
            $this->files->move($job->data['phases'][$phase]);
            $this->remember($job, ['phase' => $phase + 1]);
            $job->save();
        }
    }

    /** Until 26.1 level.dat remembers that the dragon was beaten, so a new End would stay without one. */
    private function forgetDragon(Job $job): void
    {
        // One that was cut off in the middle.
        $this->files->swap(array_map(fn (array $pair): array => [...$pair, $job->folder()."/.new/$pair[0]"], $job->data['edits'] ?? []));
        foreach ($job->data['folders'] as $folder) {
            $path = "$folder/level.dat";
            $kept = $job->folder()."/$path";
            if ($this->files->facts($path) === null || in_array([$path, $kept], $job->data['edits'] ?? [], true)) {
                continue;
            }
            $raw = $this->files->text($path);
            try {
                $level = new Level(['level.dat' => $raw]);
            } catch (Damaged) {
                continue;
            }
            $level->forgetDragon();
            if (($new = $level->written()) !== []) {
                $fresh = $job->folder()."/.new/$path";
                $this->files->folder($job->folder()."/.new/$folder");
                $this->files->write($fresh, $new['level.dat']);
                throw_if($this->files->text($fresh) !== $new['level.dat'], Refused::class, 'disk');
                $this->remember($job, ['edits' => [...($job->data['edits'] ?? []), [$path, $kept]]]);
                $job->save();
                $this->files->swap([[$path, $kept, $fresh]]);
            }
        }
    }

    /**
     * Only regions the person saw and said yes to. One that was written to in the meantime stays.
     */
    private function sift(Job $job): int
    {
        $this->quiet($job);
        if (! isset($job->data['phases'])) {
            $world = World::find($this->files, $job->world) ?? throw new Refused('gone');
            $dimension = $job->data['part'];
            $folder = $world->dimensions[$dimension] ?? throw new Refused('gone');
            $safe = Trim::safe($this->files, $world, $dimension, $world->facts($this->files)['spawn'] ?? null);
            $here = $this->files->in("$folder/region");
            $sure = [];
            foreach ($job->data['regions'] as [$x, $z, $size, $changed]) {
                $name = "r.$x.$z.mca";
                // Written to since it was read: somebody was there, or the server saved it. It stays.
                if (! isset($safe["$x.$z"]) && ($here[$name]['size'] ?? null) === $size && $here[$name]['changed'] === $changed) {
                    $sure[] = $name;
                }
            }
            throw_if($sure === [], Refused::class, 'nothing');
            $pairs = [];
            foreach (['region', 'entities', 'poi'] as $kind) {
                foreach (array_keys(array_intersect_key($this->files->in("$folder/$kind"), array_flip($sure))) as $name) {
                    $pairs[] = ["$folder/$kind/$name", $job->folder()."/$folder/$kind/$name"];
                }
            }
            $this->remember($job, ['phases' => [$pairs], 'phase' => 0, 'count' => count($sure), 'regions' => null]);
        }
        $this->phases($job);

        return $this->forward($job);
    }

    /** Into the trash of the extension Trash, when it is there and keeps things for this server. */
    private function bin(Job $job): int
    {
        $this->quiet($job);
        $left = array_values(array_filter($job->data['folders'], fn (string $folder): bool => $this->files->facts($folder) !== null));
        if ($left !== []) {
            $said = app(\Trash\Bin::class)->put($this->server, $left, $job->user());
            // "Deleted" is only said when all of it lies in the trash.
            throw_if(in_array(true, $this->files->are($left), true) || $said['unseen'] !== [] || $said['kept'] !== count($left), Refused::class, 'bin');
        }

        return $this->forward($job);
    }

    private function props(Job $job): int
    {
        $this->quiet($job);
        if (! isset($job->data['props_before'])) {
            $before = [];
            foreach (array_keys($job->data['props']) as $key) {
                $before[$key] = Properties::get($this->host->properties(), $key);
            }
            // An empty value is not the same as none, so both are kept as they are.
            $job->data = ['props_before' => $before] + $job->data;
            $job->save();
        }
        $this->host->setProperties($job->data['props']);

        return $this->forward($job);
    }

    private function start(Job $job): int
    {
        if ($this->host->off()) {
            $this->power->send($this->server, 'start');
        }
        $this->remember($job, ['starting' => time()]);

        return $this->forward($job);
    }

    private function watch(Job $job): int
    {
        $state = $this->host->state();
        $since = time() - $job->data['starting'];
        if ($state === 'running') {
            // The world it was told to make has to be there now.
            $made = $job->kind !== 'create' || $this->files->facts($job->data['to'].'/level.dat') !== null;
            if (! $made && $since < 60) {
                return self::WAIT * 2;
            }

            return $this->finish($job, $made ? null : 'not_made');
        }
        if ($state === 'offline' && ($since > 45 || ($job->data['seen'] ?? false))) {
            return $this->finish($job, 'crashed');
        }
        if ($state !== 'offline') {
            $this->remember($job, ['seen' => true]);
        }

        return $since > self::START ? $this->finish($job, 'slow_start') : self::WAIT;
    }

    /** Reads the region files of one dimension, only those that changed since the last time. */
    private function look(Job $job): int
    {
        $world = World::find($this->files, $job->world) ?? throw new Refused('gone');
        $dimension = $job->data['part'];
        $folder = ($world->dimensions[$dimension] ?? throw new Refused('gone')).'/region';
        $all = [];
        foreach ($this->files->in($folder) as $name => $one) {
            if (! $one['folder'] && ($place = Place::named((string) $name)) !== null) {
                $all["$place[0].$place[1]"] = [...$place, $one['size'], $one['changed'], (string) $name];
            }
        }
        throw_if(count($all) > Rules::number('regions'), Refused::class, 'many_regions', (string) Rules::number('regions'));
        $known = [];
        $over = [];
        foreach (Place::of($this->server, $world->folder, $dimension)->select(['id', 'x', 'z', 'size', 'changed'])->get() as $place) {
            $now = $all["$place->x.$place->z"] ?? null;
            if ($now === null) {
                $over[] = $place->id;
            } elseif ($now[2] === $place->size && $now[3] === $place->changed) {
                $known["$place->x.$place->z"] = true;
            }
        }
        foreach (array_chunk($over, 500) as $some) {
            Place::query()->whereKey($some)->delete();
        }
        foreach (array_diff_key($all, $known) as $key => [$x, $z, $size, $changed, $name]) {
            if (microtime(true) > $this->until || $this->cancelled($job)) {
                $this->percent($job, 'look', count($known), count($all));

                return self::NEXT;
            }
            $seen = $size === 0 ? ['chunks' => 0, 'unsure' => 0, 'longest' => 0, 'picture' => null]
                : $this->files->borrow("$folder/$name", fn (string $path): array => Region::look($path, $dimension !== 'nether'));
            Place::query()->updateOrCreate(
                ['server_id' => $this->server->id, 'world' => $world->folder, 'dimension' => $dimension, 'x' => $x, 'z' => $z],
                ['size' => $size, 'changed' => $changed, 'chunks' => $seen['chunks'], 'unsure' => $seen['unsure'], 'longest' => min($seen['longest'], 1 << 52), 'picture' => $seen['picture'] === null ? null : gzcompress($seen['picture'], 6)],
            );
            $known[$key] = true;
        }

        return $this->forward($job);
    }

    private function forward(Job $job): int
    {
        $this->remember($job, ['again' => null]);
        $next = $job->steps[array_search($job->step, $job->steps, true) + 1] ?? null;
        if ($next === null) {
            return $this->finish($job, null);
        }
        $job->step = $next;
        $job->percent = max($job->percent, self::PERCENT[$next]);

        return self::NEXT;
    }

    private function percent(Job $job, string $step, int $done, int $all): void
    {
        $from = self::PERCENT[$step];
        $to = $step === 'look' ? 99 : 78;
        $job->percent = max($job->percent, $all > 0 ? (int) min($to, $from + ($to - $from) * $done / $all) : $from);
    }

    private function finish(Job $job, ?string $note): int
    {
        $data = $job->data;
        // What went out of the way can be brought back.
        $items = [];
        if (in_array($job->kind, ['delete', 'reset', 'trim', 'back'], true)) {
            // Bringing something back moves what is there now away first, and only that is kept.
            $items = [...($data['phases'][0] ?? []), ...($data['edits'] ?? [])];
        }
        // When the node does not answer now, it comes back without a check.
        $seal = $items === [] ? null : rescue(fn (): array => Seal::of($this->files, array_values($items)));
        // All of it or nothing: a break in the middle must not leave a job that is over but still counts as running.
        DB::transaction(function () use ($job, $note, $data, $items, $seal): void {
            if ($items !== []) {
                Kept::query()->firstOrCreate(['server_id' => $this->server->id, 'folder' => $job->folder()], [
                    'kind' => $job->kind, 'world' => $job->world, 'part' => $data['part'] ?? null, 'items' => array_values($items), 'user_name' => $job->user_name,
                    'props' => $data['props_before'] ?? null, 'seal' => $seal,
                ]);
            }
            if ($job->kind === 'back') {
                Kept::query()->whereKey($data['kept'])->delete();
            }
            if ($job->kind === 'rename') {
                Place::of($this->server, $job->world)->update(['world' => $data['to']]);
            }
            if ($job->kind === 'delete') {
                Place::of($this->server, $job->world)->delete();
            }
            $job->forceFill(['status' => 'done', 'percent' => 100, 'note' => $note, 'finished_at' => now()])->save();
        });
        $this->clean($job, $items !== [] || $job->kind === 'pack');
        if ($job->kind !== 'look') {
            Activity::event('server:worlds.'.$job->kind)->subject($this->server)->property(['world' => $job->world, 'to' => $data['to'] ?? $job->world, 'part' => $data['part'] ?? ''])->log();
        }

        return self::NEXT;
    }

    /** What only this job needed. */
    private function clean(Job $job, bool $keep): void
    {
        rescue(function () use ($job, $keep): void {
            $over = [];
            if (! $keep && $this->files->facts($job->folder()) !== null) {
                $over[] = $job->folder();
            }
            // The archive somebody sent for this is ours; one that lay on the server already is not.
            $sent = $job->data['sent'] ?? null;
            if ($sent !== null && $this->files->facts($sent) !== null) {
                $over[] = $sent;
            }
            // Everything that was written down has left it. Whatever else is found in it is not ours to delete right now.
            if (isset($job->data['kept_folder']) && $job->status === 'done' && $this->files->facts($job->data['kept_folder']) !== null && $this->files->tree([$job->data['kept_folder']])[0] === []) {
                $over[] = $job->data['kept_folder'];
            }
            if ($over !== []) {
                $this->files->remove(...$over);
            }
            if ($this->files->facts(Names::FOLDER) !== null && $this->files->in(Names::FOLDER) === []) {
                $this->files->remove(Names::FOLDER);
            }
        });
    }

    /** Puts everything back as it was and says why. */
    private function undo(Job $job, string $status, string $note, ?string $detail = null): void
    {
        // The address is of no use once it is over, and can hold a key.
        $this->remember($job, ['link' => null]);
        $data = $job->data;
        try {
            if ($data['copying'] ?? false) {
                $this->sweep($job);
                $new = array_filter(array_column($data['copy'], 1), fn (string $folder): bool => $this->files->facts($folder) !== null);
                if ($new !== []) {
                    $this->files->remove(...$new);
                }
            }
            // Nothing is moved about under a server that runs again.
            if (($data['moving'] ?? false) && in_array('stop', $job->steps, true) && ! $this->host->off()) {
                throw new Refused('started');
            }
            $this->files->unswap($data['edits'] ?? []);
            if ($data['moving'] ?? false) {
                for ($phase = min($data['phase'] ?? 0, count($data['phases']) - 1); $phase >= 0; $phase--) {
                    $this->files->move($this->files->moved($data['phases'][$phase]));
                }
            }
            if (isset($data['props_before'])) {
                $this->host->setProperties($data['props_before']);
            }
            if (($data['packing'] ?? 0) && ! isset($data['archive'])) {
                $left = array_filter(array_keys($this->files->in('')), fn (string|int $name): bool => preg_match('/^archive-.*\.tar\.gz$/', (string) $name) === 1 && ! in_array((string) $name, $data['others'] ?? [], true));
                // With two of them nobody knows whose is whose.
                if (count($left) === 1) {
                    $this->files->remove((string) reset($left));
                }
            }
            if ($job->step === 'bin' && ($gone = array_keys($this->files->are($data['folders']), false, true)) !== []) {
                // What lies in the trash comes back from there and not from here.
                $note = 'bin_part';
                $detail = implode(', ', $gone);
            }
            $job->forceFill(['status' => $status]);
            $this->clean($job, false);
            rescue(function () use ($data): void {
                if (($data['was_running'] ?? false) && isset($data['stopping']) && $this->host->off()) {
                    $this->power->send($this->server, 'start');
                }
            });
        } catch (Throwable $problem) {
            report($problem);
            // Then the page offers to bring it back later. The cleaning never touches it.
            if (($data['moving'] ?? false) || ($data['copying'] ?? false) || isset($data['props_before'])) {
                $this->remember($job, ['why' => $problem instanceof Refused ? $problem->getMessage() : (Files::full($problem) ? 'disk' : 'node'), 'why_detail' => $problem instanceof Refused ? $problem->detail : null]);
                $status = 'failed';
                $note = 'stuck';
                $detail = null;
            }
        }
        $job->forceFill(['status' => $status, 'note' => $note, 'detail' => $detail === null ? null : mb_strimwidth($detail, 0, 250), 'finished_at' => now()]);
        if ($status === 'failed' && $job->kind !== 'look') {
            Activity::event('server:worlds.failed')->subject($this->server)->property(['world' => $job->world])->log();
        }
    }

    /** Somebody asked to try once more to put back what got stuck. */
    private function mend(Job $job): int
    {
        $this->undo($job, 'done', 'mended');

        return self::NEXT;
    }

    /** @param array<string, mixed> $facts null forgets one */
    private function remember(Job $job, array $facts): void
    {
        $job->data = array_filter($facts + $job->data, fn (mixed $x): bool => $x !== null);
    }
}
