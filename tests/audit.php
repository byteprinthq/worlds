<?php
// What must never happen, tried on a real node: only copies deleted without a word, "deleted" that is not true, files taken away under plugins, mixed settings.
// Usage: php audit.php <name of a server of its own, off, with the samples of worlds.py>. The queue is not needed. Never use a server that matters.
namespace Trash {
    // The other extension, when it is not installed: here it does as it is told.
    if (! class_exists(Bin::class)) {
        class Bin { public static string $do = 'all'; public function put($server, array $paths, $user): array {
            $files = new \Worlds\Files($server);
            if (self::$do === 'all') { $files->remove(...$paths); return ['batches' => ['x'], 'kept' => count($paths), 'unseen' => []]; }
            if (self::$do === 'some') { $files->remove($paths[0]); }
            return ['batches' => [], 'kept' => self::$do === 'some' ? 1 : 0, 'unseen' => array_slice($paths, self::$do === 'some' ? 1 : 0)];
        } }
        // form(): where the real one is installed too, its provider starts with this class and must not be noted as broken by us.
        class Rules { public static function covers($server): bool { return Bin::$do !== 'off'; } public static function form(): array { return []; } }
    }
}

namespace {
    use Illuminate\Contracts\Http\Kernel;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\{Artisan, Cache};
    use Pterodactyl\Models\{Server, User};
    use Trash\Bin;
    use Worlds\{Cleaner, Files, Job, Kept, Names, Steps};

    require '/app/vendor/autoload.php';
    $app = require '/app/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    $app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
    config(['queue.default' => 'nowhere', 'queue.connections.nowhere' => ['driver' => 'null']]);
    if (! property_exists(Bin::class, 'do')) { exit("Run this on a panel without Trash: it plays its part to try what happens when it fails.\n"); }
    $server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
    $files = new Files($server);
    $admin = User::query()->where('root_admin', true)->firstOrFail();
    $ask = function (string $how, string $path, array $body = []) use ($app, $kernel, $server, $admin): array {
        $r = Request::create("/api/client/servers/$server->uuid/extensions/worlds$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
        $app->instance('request', $r);
        $app['auth']->forgetGuards();
        $app['auth']->guard('web')->setUser($admin->fresh());
        $a = $kernel->handle($r);

        return [$a->getStatusCode(), json_decode($a->getContent(), true)];
    };
    $wrong = $asked = 0;
    $is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
        $asked++;
        if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.substr(json_encode($got), 0, 400)."\n"; } else { echo "right $name\n"; }
    };
    $run = function (array $said): Job {
        $job = Job::query()->findOrFail($said[1]['job']['id'] ?? throw new Exception(json_encode($said)));
        for ($n = 0; $job->status === 'running' && $n < 200; $n++) { if (app(Steps::class)->run($job) > 0) { usleep(300_000); } $job->tick++; $job->save(); }

        return $job;
    };
    $clear = function () use ($server, $files): void {
        Kept::query()->where('server_id', $server->id)->delete(); Job::query()->where('server_id', $server->id)->delete();
        if ($files->facts(Names::FOLDER) !== null) { $files->remove(Names::FOLDER); }
        Cache::lock("worldx:server:$server->id")->forceRelease();
    };
    /** A reset that got stuck: the only Nether of skyblock lies in the folder of the job. */
    $stuck = function () use ($ask, $run, $files): Job {
        Bin::$do = 'off';
        $job = $run($ask('POST', '/reset', ['world' => 'skyblock', 'part' => 'nether']));
        Kept::query()->where('folder', $job->folder())->delete();
        $job->forceFill(['status' => 'failed', 'note' => 'stuck', 'detail' => null])->save();

        return $job;
    };
    $nether = 'skyblock_nether/DIM-1/region/r.0.0.mca';
    $sum = hash('sha256', $files->text($nether, 90_000_000));
    $safe = fn (Job $job): bool => $files->facts($job->folder()."/skyblock_nether/DIM-1/region/r.0.0.mca") !== null || $files->facts($job->folder()."/skyblock_nether/DIM-1") !== null;
    $clear();

    // 1. Removing the extension.
    $job = $stuck();
    $is('it lies in the folder of the job', [true, null], [$safe($job), $files->facts($nether)]);
    // Never for real when it would go through: the tables are still needed.
    if (class_exists(Worlds\Alone::class)) {
        $is('worlds:forget stops', 1, Artisan::call('worlds:forget', ['--force' => true]));
        echo Artisan::output();
        $is('and leaves it', true, $safe($job));
    } else {
        $is('worlds:forget knows of stuck work', true, str_contains(file_get_contents((new ReflectionClass(Worlds\ForgetCommand::class))->getFileName()), 'stuck'));
    }
    // 2. A hundred days later.
    $job->forceFill(['finished_at' => now()->subDays(100), 'created_at' => now()->subDays(100)])->save();
    Cleaner::run();
    $is('still known after 100 days', true, Job::query()->whereKey($job->id)->exists());
    Cache::put('worldx:uploads', [$server->id => time()], 3600);
    Cleaner::run();
    $is('still there after 100 days', true, $safe($job));
    $is('on the page', [$job->id], array_column($ask('GET', '/')[1]['stuck'] ?? [], 'id'));
    $said = $ask('POST', "/stuck/$job->id");
    $is('can be brought back', 200, $said[0]);
    if ($said[0] === 200) { $done = $run($said); $is('is brought back', 'done mended', "$done->status $done->note"); $is('and is the last thing that was done', $done->id, $ask('GET', '/now')[1]['history'][0]['id']); }
    $is('with the same bytes', $sum, $files->facts($nether) === null ? null : hash('sha256', $files->text($nether, 90_000_000)));
    $clear();
    // The database was set back: a folder nobody knows.
    $files->folder(Names::FOLDER.'/999999999/x');
    $kept = new ReflectionMethod(Cleaner::class, 'server');
    $files->folder(Names::FOLDER.'/in-0123456789abcdef');
    $kept->invoke(null, $server, []);
    $is('a folder nobody knows stays', true, $files->facts(Names::FOLDER.'/999999999') !== null);
    $clear();

    // 3. The trash takes nothing, or only a part.
    foreach (['none' => ['failed bin', [true, true, true]], 'some' => ['failed bin_part', [false, true, true]]] as $how => [$want, $there]) {
        Bin::$do = $how;
        foreach (['', '_nether', '_the_end'] as $tail) { $files->folder("gone$tail"); $files->write("gone$tail/level.dat", $files->text("skyblock$tail/level.dat")); $files->folder("gone$tail/region"); }
        $job = $run($ask('POST', '/delete', ['world' => 'gone']));
        $is("the trash takes $how", $want, trim("$job->status $job->note"));
        $is('there', $there, [$files->facts('gone') !== null, $files->facts('gone_nether') !== null, $files->facts('gone_the_end') !== null]);
        foreach (['gone', 'gone_nether', 'gone_the_end'] as $one) { if ($files->facts($one) !== null) { $files->remove($one); } }
    }
    Bin::$do = 'off';
    $clear();

    // 5. Only what was agreed to.
    $run($ask('POST', '/look', ['world' => 'world', 'dimension' => 'overworld']));
    $map = $ask('GET', '/map?world=world&dimension=overworld')[1];
    $go = array_values(array_map(fn ($r) => [$r[0], $r[1]], array_filter($map['regions'], fn ($r) => $r[3] === 0 && ! $r[4])));
    $is('there is something to clear', true, count($go) >= 4);
    $over = 'world/dimensions/minecraft/overworld/region';
    $all = count($files->in($over));
    $said = $ask('POST', '/trim', ['world' => 'world', 'dimension' => 'overworld', 'limit' => 0, 'count' => count($go), 'regions' => array_slice($go, 0, 3)]);
    // Somebody visits one of the three after the yes.
    [$x, $z] = $go[1];
    $files->write("$over/r.$x.$z.mca", $files->text("$over/r.$x.$z.mca", 90_000_000));
    $job = $run($said);
    $is('two of three go', ['done', $all - 2, true], [$job->status, count($files->in($over)), $files->facts("$over/r.$x.$z.mca") !== null]);
    $back = $run($ask('POST', '/kept/'.Kept::query()->where('server_id', $server->id)->latest('id')->value('id')));
    $is('and come back', ['done', $all], [$back->status, count($files->in($over))]);
    $clear();

    // 7. The cleaning while somebody is at work.
    $files->folder(Names::FOLDER.'/in-0123456789abcdef');
    $files->write(Names::FOLDER.'/in-0123456789abcdef/x.txt', 'x');
    $lock = Cache::lock("worldx:server:$server->id", 60); $lock->get();
    Cache::put('worldx:uploads', [$server->id => time()], 3600);
    $job = $ask('POST', '/copy', ['world' => 'skyblock', 'name' => 'other']);
    $is('two at once: the second is told', [409, 'busy'], [$job[0], $job[1]['stop'] ?? null]);
    $lock->release();
    $clear();

    // 9. Somebody changed what was put away.
    $job = $run($ask('POST', '/reset', ['world' => 'skyblock', 'part' => 'end']));
    $row = Kept::query()->where('server_id', $server->id)->latest('id')->firstOrFail();
    $lies = $row->items[0][1];
    $files->write("$lies/planted.txt", 'x');
    $said = $ask('POST', "/kept/$row->id");
    $is('a file that was planted is seen', [409, 'altered'], [$said[0], $said[1]['stop'] ?? null]);
    echo '  ', $said[1]['detail'] ?? '', "\n";
    if ($said[0] === 200) { $run($said); } else { $is('and it comes back when the person says so', 'done', $run($ask('POST', "/kept/$row->id", ['anyway' => true]))->status); }
    foreach ($files->in(dirname($row->items[0][0])) as $name => $_) { if ($files->facts($row->items[0][0].'/planted.txt') !== null) { $files->remove($row->items[0][0].'/planted.txt'); } }
    $clear();
    echo $wrong ? "$wrong of $asked wrong\n" : "$asked right\n";
    exit($wrong ? 1 : 0);
}
