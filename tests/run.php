<?php
// Does everything for real, one after the other, on a server of its own with tests/server.py, and looks at the files afterwards.
// The queue of the panel has to run. Usage: php run.php <name of the server> [only]. What was on that server is changed: never use one that matters.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Server, User};
use Worlds\{Files, Host, Job, Kept, Level, Properties, World};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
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
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
/** Begins something and waits for its end. "done", "done crashed", "failed exists" … */
$do = function (string $path, array $body = [], ?callable $meanwhile = null) use ($ask, $server): string {
    [$code, $said] = $ask('POST', $path, $body);
    if ($code !== 200) { return "$code ".json_encode($said); }
    $began = microtime(true);
    do {
        usleep(400_000);
        $job = Job::query()->find($said['job']['id']);
        if ($meanwhile && $meanwhile($job) === true) { $meanwhile = null; }
    } while ($job->status === 'running' && microtime(true) - $began < 400);
    printf("%-46s %-24s %5.1f s\n", $path.' '.($body['world'] ?? '').' '.($body['name'] ?? $body['part'] ?? ''), trim("$job->status $job->note $job->detail"), microtime(true) - $began);

    return trim("$job->status $job->note");
};
$files = new Files($server);
$host = fn (): Host => new Host($server);
$tree = function (string $path) use (&$tree, $files): array {
    $all = [];
    foreach ($files->in($path) as $name => $one) { $all += $one['folder'] ? $tree("$path/$name") : ["$path/$name" => $one['size']]; }

    return $all;
};
$prop = fn (string $key): ?string => Properties::get($files->text('server.properties'), $key);
$kept = fn (): ?Kept => Kept::query()->where('server_id', $server->id)->latest('id')->first();
$facts = fn (string $name): array => World::find($files, $name)->facts($files);
$state = function (string $want) use ($host): bool { for ($n = 0; $n < 40; $n++) { if ($host()->state() === ($want === 'off' ? 'offline' : 'running')) { return true; } sleep(1); } return false; };
$only = $argv[2] ?? null;
$part = function (string $name, callable $do) use ($only): void { if ($only === null || $only === $name) { echo "-- $name\n"; $do(); } };

$part('page', function () use ($ask, $is): void {
    [$code, $page] = $ask('GET', '/');
    $is('page', 200, $code);
    $is('worlds', ['world', 'worlds/Bedrock level', 'skyblock', 'adventure map'], array_column($page['worlds'], 'folder'));
    $is('layouts', ['new', 'bedrock', 'split', 'old'], array_column($page['worlds'], 'layout'));
    $is('against', ['same', 'unknown', 'older', 'older'], array_column($page['worlds'], 'against'));
    $is('dimensions', [['overworld', 'nether', 'end'], ['overworld', 'nether', 'end'], ['overworld', 'nether', 'end']], [$page['worlds'][0]['dimensions'], $page['worlds'][2]['dimensions'], $page['worlds'][3]['dimensions']]);
    $is('seed as text', '-4172144997902289642', $page['worlds'][0]['facts']['seed']);
    foreach (['world', 'skyblock', 'adventure map'] as $name) { [$code, $sizes] = $ask('GET', '/sizes?world='.rawurlencode($name)); echo "$name ", json_encode($sizes), "\n"; $is('sizes', 200, $code); }
});
$part('copy', function () use ($do, $is, $tree, $files): void {
    foreach (['world', 'skyblock'] as $name) {
        $is("copy $name", 'done', $do('/copy', ['world' => $name, 'name' => "$name two"]));
        foreach ($name === 'world' ? [''] : ['', '_nether', '_the_end'] as $tail) {
            $before = $tree($name.$tail);
            unset($before["$name$tail/session.lock"], $before["$name$tail/uid.dat"]);
            $after = $tree("$name two$tail");
            $is('same files', array_values($before), array_values($after));
            $is('same names', array_map(fn ($p) => substr($p, strlen($name.$tail)), array_keys($before)), array_map(fn ($p) => substr($p, strlen("$name two$tail")), array_keys($after)));
        }
    }
    $is('nothing left beside', [], array_filter(array_keys($tree('world')), fn ($p) => str_contains($p, ' copy')));
});
$part('rename', function () use ($do, $is, $files): void {
    $is('rename', 'done', $do('/rename', ['world' => 'skyblock two', 'name' => 'islands']));
    $is('all three', [true, true, true, false], array_map(fn ($p) => $files->facts($p) !== null, ['islands', 'islands_nether', 'islands_the_end', 'skyblock two']));
});
$part('delete', function () use ($do, $is, $files, $kept, $tree): void {
    $before = $tree('islands');
    $is('delete', 'done', $do('/delete', ['world' => 'islands']));
    $is('gone', [null, null], [$files->facts('islands'), $files->facts('islands_nether')]);
    if (($row = $kept())?->kind === 'delete') {
        $is('back', 'done', $do("/kept/$row->id"));
        $is('as before', $before, $tree('islands'));
        $is('nothing kept', null, Kept::query()->find($row->id));
    }
});
$part('reset', function () use ($do, $is, $files, $kept, $tree, $facts): void {
    foreach (['skyblock' => 'end', 'adventure map' => 'nether', 'world' => 'players'] as $name => $which) {
        $before = $tree($name) + ($name === 'skyblock' ? $tree('skyblock_the_end') : []);
        $is("reset $which of $name", 'done', $do('/reset', ['world' => $name, 'part' => $which]));
        $after = $tree($name) + ($name === 'skyblock' && $files->facts('skyblock_the_end') ? $tree('skyblock_the_end') : []);
        $is('something is gone', true, count($after) < count($before));
        echo '  gone: ', implode(', ', array_slice(array_keys(array_diff_key($before, $after)), 0, 4)), "\n";
        $is('back', 'done', $do('/kept/'.$kept()->id));
        $is('as before', $before, $tree($name) + ($name === 'skyblock' ? $tree('skyblock_the_end') : []));
    }
});
$part('settings', function () use ($ask, $do, $is, $facts, $prop, $kept): void {
    foreach (['world' => ['minecraft:keep_inventory' => true], 'skyblock' => ['keepInventory' => true]] as $name => $rules) {
        $before = $facts($name);
        $said_before = [$prop('difficulty'), $prop('gamemode')];
        [$code, $said] = $ask('POST', '/settings', ['world' => $name, 'difficulty' => 'hard', 'mode' => 'creative', 'weather' => 'rain', 'spawn' => [1, 70, 2], 'rules' => $rules]);
        $is("settings of $name", [200, 'file'], [$code, $said['by'] ?? $said]);
        $now = $facts($name);
        $is('written', ['hard', 'creative', 'rain', [1, 70, 2], true], [$now['difficulty'], $now['mode'], $now['weather'], $now['spawn'], $now['rules'][array_key_first($rules)]]);
        if ($name === 'world') { $is('and in server.properties', ['hard', 'creative'], [$prop('difficulty'), $prop('gamemode')]); }
        $is('back', 'done', $do('/kept/'.$kept()->id));
        $is('as before', $before, $facts($name));
        if ($name === 'world') { $is('and server.properties', $said_before, [$prop('difficulty'), $prop('gamemode')]); }
    }
});
$part('pack', function () use ($ask, $do, $is, $files): void {
    $is('pack', 'done', $do('/pack', ['world' => 'skyblock']));
    $job = Job::query()->latest('id')->first();
    [$code, $said] = $ask('GET', "/packs/$job->id");
    $is('address', 200, $code);
    // The way into the archive leads over the node; the panel can pour it as well.
    $files->move([[$job->data['archive'], 'sent.tar.gz']]);
    $is('no archive left in the root', [], array_filter(array_keys($files->in('')), fn ($n) => str_starts_with((string) $n, 'archive-')));
});
$part('import', function () use ($do, $is, $files, $tree): void {
    $is('import what was packed', 'done', $do('/import', ['file' => 'sent.tar.gz', 'name' => 'came back']));
    $before = $tree('skyblock');
    unset($before['skyblock/uid.dat'], $before['skyblock/session.lock']);
    $is('same files', array_values($before), array_values($tree('came back')));
    $is('the others as well', true, $files->facts('came back_nether') !== null && $files->facts('came back_the_end') !== null);
    $at = sys_get_temp_dir().'/worldx-run.zip';
    foreach (['../evil.txt' => 'failed path', 'My map/run.sh' => 'failed program'] as $name => $want) {
        @unlink($at); $zip = new ZipArchive; $zip->open($at, ZipArchive::CREATE);
        $zip->addFromString('My map/level.dat', $files->text('adventure map/level.dat')); $zip->addFromString('My map/region/r.0.0.mca', 'x'); $zip->addFromString($name, 'x'); $zip->close();
        $files->write('evil.zip', file_get_contents($at));
        $is("archive with $name", $want, $do('/import', ['file' => 'evil.zip', 'name' => 'evil']));
        $is('nothing of it', [null, null], [$files->facts('evil'), $files->facts('evil.txt')]);
    }
    @unlink($at); $zip = new ZipArchive; $zip->open($at, ZipArchive::CREATE); $zip->addFromString('deep/er/My map/level.dat', $files->text('adventure map/level.dat')); $zip->addFromString('deep/er/My map/region/r.0.0.mca', 'x'); $zip->close();
    $files->write('good.zip', file_get_contents($at)); unlink($at);
    $is('zip, deep inside', 'done', $do('/import', ['file' => 'good.zip', 'name' => 'deep one']));
    $is('there', ['level.dat', 'region'], collect(array_keys($files->in('deep one')))->sort()->values()->all());
    $files->remove('evil.zip', 'good.zip', 'sent.tar.gz', 'deep one', 'came back', 'came back_nether', 'came back_the_end');
});
$part('map', function () use ($ask, $do, $is, $files, $kept, $tree): void {
    $is('look', 'done', $do('/look', ['world' => 'world', 'dimension' => 'overworld']));
    [, $map] = $ask('GET', '/map?world=world&dimension=overworld');
    $is('all read', [20, 20, null], [$map['files'], $map['read'], $map['refused']]);
    $go = array_filter($map['regions'], fn ($r) => $r[3] === 0 && ! $r[4]);
    echo '  can go: ', implode(' ', array_map(fn ($r) => "$r[0].$r[1]", $go)), '; stay: ', implode(' ', array_map(fn ($r) => "$r[0].$r[1]", array_filter($map['regions'], fn ($r) => $r[4]))), "\n";
    $is('not what was not seen', 'changed', $ask('POST', '/trim', ['world' => 'world', 'dimension' => 'overworld', 'limit' => 0, 'regions' => [[0, 0]]])[1]['stop'] ?? null);
    $size = fn (): int => $ask('GET', '/sizes?world=world')[1]['total'];
    [$large, $before] = [$size(), $tree('world/dimensions/minecraft/overworld')];
    $is('trim', 'done', $do('/trim', ['world' => 'world', 'dimension' => 'overworld', 'limit' => 0, 'regions' => array_map(fn ($r) => [$r[0], $r[1]], array_values($go))]));
    $gone = array_diff_key($before, $tree('world/dimensions/minecraft/overworld'));
    $is('three files for each region', 3 * count($go), count($gone));
    $is('people count regions, not files', count($go), $ask('GET', '')[1]['kept'][0]['count']);
    $is('smaller now', true, $size() < $large);
    // Somebody looks at the size while it comes back: that number must not stay.
    $is('back', 'done', $do('/kept/'.$kept()->id, [], function () use ($size): bool { $size(); return false; }));
    $is('the size is the one of now', $large, $size());
    $is('says what came back', 'trim', $ask('GET', '/now')[1]['history'][0]['of']);
    $is('as before', $before, $tree('world/dimensions/minecraft/overworld'));
});
$part('version', function () use ($ask, $is, $files, $server): void {
    $files->folder('logs'); $files->write('logs/latest.log', "[10:00:00] [Server thread/INFO]: Starting minecraft server version 26.4.1\n");
    $of = fn (): array => array_column($ask('GET', '')[1]['worlds'], 'against', 'folder');
    $before = $of();
    $is('older is known', 'older', $before['adventure map']);
    $files->write('logs/latest.log', "[10:00:01] a log that has just begun\n"); Illuminate\Support\Facades\Cache::forget('worldx:version:'.$server->uuid);
    $is('and stays known while the log begins anew', $before, $of());
    $is('cancel when it is over', 'over', $ask('POST', '/cancel')[1]['stop'] ?? null);
});
$part('server', function () use ($ask, $do, $is, $files, $prop, $host, $state, $facts): void {
    $is('new world', 'done', $do('/create', ['name' => 'Second', 'seed' => 'hello', 'type' => 'flat', 'structures' => false, 'hardcore' => true, 'difficulty' => 'hard', 'mode' => 'creative']));
    $is('runs with it', ['Second', 'hello', 'minecraft:flat', 'false', 'true', 'running'], [$prop('level-name'), $prop('level-seed'), $prop('level-type'), $prop('generate-structures'), $prop('hardcore'), $host()->state()]);
    $is('the game took it', ['99162322', 'creative', true, true], [$facts('Second')['seed'], $facts('Second')['mode'], $facts('Second')['hardcore'], $facts('Second')['flat']]);
    [$code, $said] = $ask('POST', '/settings', ['world' => 'Second', 'difficulty' => 'easy', 'rules' => ['minecraft:keep_inventory' => true]]);
    $is('by command', [200, 'console'], [$code, $said['by'] ?? $said]);
    sleep(2);
    echo '  ', implode('  ', array_slice(explode("\n", trim($files->text('logs/latest.log'))), -3)), "\n";
    [, $said] = $ask('POST', '/settings', ['world' => 'world', 'difficulty' => 'easy']);
    $is('not the files of another world', 'stop_first', $said['stop'] ?? null);
    $is('copy the one in use', 'done', $do('/copy', ['world' => 'Second', 'name' => 'Second copy']));
    $is('runs again', 'running', $host()->state());
    $is('switch', 'done', $do('/switch', ['world' => 'world']));
    $is('switched', ['world', '-4172144997902289642', 'false', 'running'], [$prop('level-name'), $prop('level-seed'), $prop('hardcore'), $host()->state()]);
    $is('rename the one in use', 'done', $do('/rename', ['world' => 'world', 'name' => 'renamed']));
    $is('renamed', ['renamed', 'running', null], [$prop('level-name'), $host()->state(), $files->facts('world')]);
    $is('and back', 'done', $do('/rename', ['world' => 'renamed', 'name' => 'world']));
    // Another world while the server runs: without plugins the person decides, with them it has to be off.
    $is('runs', true, $state('on'));
    $since = $files->facts('logs/latest.log')['changed'];
    $is('without plugins it may stay on', 'done', $do('/copy', ['world' => 'adventure map', 'name' => 'aside', 'stop' => false]));
    $is('it was not stopped', ['running', $since], [$host()->state(), $files->facts('logs/latest.log')['changed']]);
    $files->folder('plugins');
    $files->write('plugins/Many.jar', 'x');
    foreach ([['/rename', ['name' => 'aside two']], ['/copy', ['name' => 'aside two']], ['/pack', []], ['/reset', ['part' => 'nether']], ['/delete', []]] as [$path, $body]) {
        $is("with plugins, $path", [409, 'plugins'], [($said = $ask('POST', $path, $body + ['world' => 'aside', 'stop' => false]))[0], $said[1]['stop'] ?? null]);
    }
    $is('with plugins and a stop', 'done', $do('/rename', ['world' => 'aside', 'name' => 'aside two']));
    $is('it was stopped and runs again', true, $host()->state() === 'running' && $files->facts('logs/latest.log')['changed'] > $since);
    $files->remove('plugins', 'aside two');
});
$part('trouble', function () use ($ask, $do, $is, $files, $prop, $host, $server, $state): void {
    // Somebody makes the goal while the server stops: everything is as before, and the server runs again.
    $is('goal is taken meanwhile', 'failed exists', $do('/copy', ['world' => 'world', 'name' => 'late'], function (Job $job) use ($files) { $files->folder('late'); return true; }));
    $is('the other one stays', [true, 0], [$files->facts('late') !== null, count($files->in('late'))]);
    $files->remove('late');
    $is('stopped by a person', 'cancelled cancelled', $do('/copy', ['world' => 'world', 'name' => 'half'], function (Job $job) use ($ask) { if ($job->step !== 'copy') { return false; } $ask('POST', '/cancel'); return true; }));
    $is('nothing of it', null, $files->facts('half'));
    $is('off or on as before', true, $state('on'));
    $files->write('crash', 'x');
    $is('the new world does not start', 'done crashed', $do('/create', ['name' => 'Broken', 'seed' => '', 'type' => 'normal', 'structures' => true, 'hardcore' => false]));
    $files->remove('crash');
    $is('back to the one before', 'done', $do('/switch', ['world' => 'world']));
    $is('uses it', 'world', $prop('level-name'));
});
echo 'left in .worlds: ', implode(', ', array_keys($files->facts('.worlds') ? $files->in('.worlds') : [])), "\n";
echo $wrong ? "$wrong of $asked wrong\n" : "All $asked right\n";
exit($wrong ? 1 : 0);
