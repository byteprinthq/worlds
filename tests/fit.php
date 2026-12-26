<?php
// A world arranged for other software than the server runs: said before, and arranged with a copy kept. With real files and the queue of the panel.
// Usage, inside a panel: php fit.php <name of a server with the worlds of worlds.py that is off>. What was on that server is changed.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Server, User};
use Worlds\{Files, Fit, Job};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->firstOrFail();
config(['cache.limiter' => 'array']);
$files = new Files($server);
$last = null;
$ask = function (string $how, string $path, array $body = []) use ($app, $kernel, $server, $admin, &$last): int {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/worlds$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin->fresh());
    $a = $kernel->handle($r);
    $last = json_decode($a->getContent(), true);

    return $a->getStatusCode();
};
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$write = function (string $path, string $text) use ($files): void {
    $above = '';
    foreach (array_slice(explode('/', $path), 0, -1) as $folder) { $above = ltrim("$above/$folder", '/'); if ($files->facts($above) === null) { $files->folder($above); } }
    $files->write($path, $text);
};
$tree = function (string $path) use (&$tree, $files): array {
    $all = [];
    foreach ($files->in($path) as $name => $one) { $all += $one['folder'] ? $tree("$path/$name") : ["$path/$name" => $one['size'] > 900_000 ? "size {$one['size']}" : $files->text("$path/$name")]; }
    ksort($all);

    return $all;
};
$under = fn (array $all): array => array_combine(array_map(fn (string $p): string => substr($p, strpos($p, '/')), array_keys($all)), $all);
$log = fn (string $said) => $files->write('logs/latest.log', "[10:00:00] [Server thread/INFO]: Starting minecraft server version 26.4.1\n$said\n");
$PAPER = '[10:00:00] [Server thread/INFO]: This server is running Paper version 26.4.1-88 (MC: 26.4.1)';
$FABRIC = '[10:00:00] [main/INFO]: Loading Minecraft 26.4.1 with Fabric Loader 0.19.0';
$fits = function (string $folder) use ($ask, &$last): mixed {
    $ask('GET', '/');

    return array_column($last['worlds'], 'fits', 'folder')[$folder] ?? null;
};
$do = function (array $body) use ($ask, &$last): string {
    $code = $ask('POST', '/switch', $body);
    if ($code !== 200) { return "$code ".($last['stop'] ?? ''); }
    for ($n = 0; $n < 200 && ($job = Job::query()->find($last['job']['id']))->status === 'running'; $n++) { usleep(500_000); }

    return trim("$job->status $job->note");
};

$is('Paper by its log', 'paper', Fit::named($PAPER));
$is('Fabric by its log', 'plain', Fit::named($FABRIC));
$is('another one of the kind of Paper is not guessed', null, Fit::named('This server is running CraftBukkit version 1'));

$shared = Fit::INSIDE;
$plain = $tree('world');
foreach ($plain as $path => $text) {
    if (! str_ends_with($path, 'session.lock') && ! str_ends_with($path, '.mca')) { $write('papery'.substr($path, 5), $text); }
}
foreach (['game_rules', 'weather', 'world_gen_settings'] as $one) {
    $files->folder('papery/dimensions/minecraft/overworld');
    $write("papery/$shared/$one.dat", $files->text("papery/data/minecraft/$one.dat"));
    $files->remove("papery/data/minecraft/$one.dat");
}
$paper = $tree('papery');
$log($FABRIC);
$is('a world of Paper on Fabric', 'carry', $fits('papery'));
$is('a world of Fabric on Fabric', null, $fits('world'));
$is('an older Paper on Fabric: its Nether and End come along', 'carry', $fits('skyblock'));
$log($PAPER);
$is('a world of Paper on Paper', null, $fits('papery'));
$is('an older Paper on Paper', null, $fits('skyblock'));
$log('');
$files->remove('logs/latest.log');
$is('without a log it is not known', 'unknown', $fits('papery'));
$log($FABRIC);
sleep(2);
$files->write('server.jar', 'newer than the log');
$is('nor when the server file is newer than the last start', 'unknown', $fits('papery'));
$files->remove('server.jar');

// Two long logs look the same by their size: another server file means another software.
$long = str_repeat("[10:00:01] [Server thread/INFO]: a line\n", 4000);
$files->write('server.jar', 'one');
sleep(2);
$log("$PAPER\n$long");
$is('a long log of Paper', null, $fits('papery'));
$files->write('server.jar', 'another');
sleep(2);
$log("$FABRIC\n$long");
$is('a long log of Fabric after it', 'carry', $fits('papery'));
$files->remove('server.jar');

$log($FABRIC);
$is('not without a copy', '409 fit_copy', $do(['world' => 'papery']));
$is('nor an older Paper', '409 fit_copy', $do(['world' => 'skyblock']));
$is('with a copy', 'done', $do(['world' => 'papery', 'copy' => 'papery kept']));
$is('the copy is the world as it was, byte for byte', $under($paper), $under($tree('papery kept')));
$now = $tree('papery');
$is('the files lie where Fabric reads them', [true, true, true], array_map(fn (string $one): bool => ($now["papery/data/minecraft/$one.dat"] ?? null) === $paper["papery/$shared/$one.dat"], ['game_rules', 'weather', 'world_gen_settings']));
$is('and only there', [], array_values(array_filter(array_keys($now), fn (string $p): bool => str_contains($p, "/$shared/") && in_array(basename($p, '.dat'), Fit::SHARED, true))));
$is('the server uses it', true, str_contains($files->text('server.properties'), "level-name=papery\n"));

// An older Paper: the Nether and the End beside the world go into it, as with Versions.
$there = fn (string $path): bool => $files->facts($path) !== null;
// A copy leaves out the two files that make it the same world to the server.
$folders = fn (string $name): array => array_filter($under($tree($name)), fn (string $path): bool => ! in_array(basename($path), ['session.lock', 'uid.dat'], true), ARRAY_FILTER_USE_KEY);
$nether = $under($tree('skyblock_nether/DIM-1'));
$sky = [$folders('skyblock'), $folders('skyblock_nether'), $folders('skyblock_the_end')];
$is('with a copy', 'done', $do(['world' => 'skyblock', 'copy' => 'sky kept']));
$is('the Nether and End lie inside now', [true, true], [$there('skyblock/DIM-1'), $there('skyblock/DIM1')]);
$is('the Nether byte for byte', array_values($nether), array_values($under($tree('skyblock/DIM-1'))));
$is('and are not beside it any more', [false, false], [$there('skyblock_nether/DIM-1'), $there('skyblock_the_end/DIM1')]);
$is('the copy is as it was', $sky, [$folders('sky kept'), $folders('sky kept_nether'), $folders('sky kept_the_end')]);
$is('nothing more to arrange in the copy than before', 'carry', $fits('sky kept'));
// A folder beside a world that has no Nether of its own kind: nobody knows where it is.
$write('odd/level.dat', $files->text('sky kept/level.dat'));
$files->folder('odd_nether');
$files->folder('odd_nether/region');
$is('a folder of a kind we do not know', 'apart', $fits('odd'));
$is('not without a yes', '409 apart', $do(['world' => 'odd']));
$log($PAPER);
$is('a world of Fabric on Paper', 'keep', $fits('world'));
// An old Nether left beside a world of the others since 26.1: it goes aside, or Paper would take it for the world's.
$write('world_nether/DIM-1/region/r.0.0.mca', 'old');
$is('not without a copy either', '409 fit_copy', $do(['world' => 'world']));
$before = $tree('world');
$is('with one', 'done', $do(['world' => 'world', 'copy' => 'world kept']));
$is('the world itself is not touched', $before, $tree('world'));
$is('the old Nether beside it went aside', [false, 1], [$there('world_nether'), count(array_filter(array_keys($files->in('')), fn ($name): bool => str_starts_with((string) $name, 'world_nether_before_')))]);
$is('and its copy is the same', $under($before), $under($tree('world kept')));
$is('an older Paper on Paper needs nothing', 'done', $do(['world' => 'skyblock']));
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
