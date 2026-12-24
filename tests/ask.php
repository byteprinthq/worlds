<?php
// Asks every route as administrator, as a person with and without the rights, as a stranger, as nobody, and with wrong input.
// The database is rolled back and no work is started. Usage, inside a panel with the extension: php ask.php <name of a server with the worlds of worlds.py that is off>
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, DB, Queue};
use Pterodactyl\Models\{Server, Subuser, User};
use Worlds\{Files, Job, Kept, Work};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$admin = User::query()->where('root_admin', true)->firstOrFail();
$person = User::query()->where('root_admin', false)->firstOrFail();
if (! (new Worlds\Host($server))->off()) { exit("Stop the server first: while it runs, most of this needs the right to stop it as well.\n"); }
DB::beginTransaction();
Subuser::query()->where(['user_id' => $person->id, 'server_id' => $server->id])->delete();
Queue::fake();
Cache::setDefaultDriver('array');
config(['cache.limiter' => 'array']);

$last = null;
$ask = function (?User $user, string $how, string $path, array $body = []) use ($app, $kernel, $server, &$last): string {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/worlds$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    if ($user) { $app['auth']->guard('web')->setUser($user->fresh()); }
    $a = $kernel->handle($r);
    $last = json_decode($a->getContent(), true);

    return $a->getStatusCode().' '.substr($a->getContent(), 0, 300);
};
$wrong = $asked = 0;
$see = function (string $name, string $want, string $got) use (&$wrong, &$asked): void {
    $asked++;
    if (! str_starts_with($got, $want)) { $wrong++; echo "WRONG $name: wanted $want, got $got\n"; }
};
$again = fn () => Job::query()->where('server_id', $server->id)->delete();
$again();
$kept = Kept::query()->create(['server_id' => $server->id, 'kind' => 'reset', 'world' => 'world', 'part' => 'nether', 'folder' => '.worlds/999999', 'items' => [['world/x', '.worlds/999999/world/x']], 'user_name' => 'x'])->id;
$pack = Job::query()->create(['server_id' => $server->id, 'user_id' => $admin->id, 'user_name' => 'x', 'kind' => 'pack', 'world' => 'world', 'status' => 'done', 'step' => 'pack', 'steps' => ['pack'], 'data' => ['archive' => 'server.properties'], 'finished_at' => now()])->id;

$map = '?world=world&dimension=overworld';
$drawn = DB::table('worldx_regions')->where('server_id', $server->id)->where('world', 'world')->where('dimension', 'overworld')->exists();
$new = ['name' => 'fresh', 'seed' => '', 'type' => 'normal', 'structures' => true, 'hardcore' => false];
// path, body, our right, the rights of the panel it needs as well, wanted answer
$all = [
    ['GET', '/', [], 'view', ['file.read'], 200], ['GET', '/now', [], 'view', ['file.read'], 200], ['GET', '/sizes?world=world', [], 'view', ['file.read'], 200], ['GET', "/map$map", [], 'view', ['file.read'], 200],
    ['GET', "/map/picture$map", [], 'view', ['file.read'], $drawn ? 200 : 404],
    ['POST', '/create', $new, 'change', ['file.read', 'file.create', 'file.update', 'control.start', 'control.stop', 'ext.worlds.switch'], 200],
    ['POST', '/switch', ['world' => 'skyblock', 'apart' => true], 'switch', ['file.read', 'file.update'], 200],
    ['POST', '/rename', ['world' => 'skyblock', 'name' => 'other'], 'change', ['file.read', 'file.create', 'file.update'], 200], ['POST', '/copy', ['world' => 'skyblock', 'name' => 'other'], 'change', ['file.read', 'file.create', 'file.update'], 200],
    ['POST', '/pack', ['world' => 'world'], 'download', ['file.read', 'file.read-content', 'file.archive'], 200], ['GET', "/packs/$pack", [], 'download', ['file.read', 'file.read-content', 'file.archive'], 200],
    ['POST', '/upload', [], 'change', ['file.read', 'file.create', 'file.update'], 200], ['POST', '/import', ['file' => 'none.zip', 'name' => 'other'], 'change', ['file.read', 'file.create', 'file.update'], 409],
    ['POST', '/delete', ['world' => 'skyblock'], 'delete', ['file.read', 'file.delete'], 200], ['POST', '/reset', ['world' => 'world', 'part' => 'nether'], 'delete', ['file.read', 'file.delete'], 200],
    ['POST', '/settings', ['world' => 'none', 'difficulty' => 'hard'], 'change', ['file.read', 'file.create', 'file.update'], 404], ['POST', '/look', ['world' => 'world', 'dimension' => 'overworld'], 'change', ['file.read', 'file.create', 'file.update'], 200],
    ['POST', '/trim', ['world' => 'world', 'dimension' => 'overworld', 'limit' => 0, 'regions' => [[2, 2]]], 'delete', ['file.read', 'file.delete'], 409],
    ['POST', "/kept/$kept", [], 'change', ['file.read', 'file.create', 'file.update'], 200], ['POST', '/stuck/999999999', [], 'change', ['file.read', 'file.create', 'file.update'], 404], ['DELETE', '/stuck/999999999', [], 'delete', ['file.read', 'file.delete'], 404], ['POST', '/cancel', [], 'view', ['file.read'], 409], ['DELETE', '/kept/999999999', [], 'delete', ['file.read', 'file.delete'], 404],
];
$grant = function (array $rights) use ($person, $server): void {
    Subuser::query()->where(['user_id' => $person->id, 'server_id' => $server->id])->delete();
    Subuser::query()->forceCreate(['user_id' => $person->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', ...$rights]]);
    $server->unsetRelations();
};
foreach ($all as [$how, $path, $body, $right, $needs, $want]) {
    Subuser::query()->where(['user_id' => $person->id, 'server_id' => $server->id])->delete();
    $see("nobody $how $path", '401', $ask(null, $how, $path, $body));
    $see("stranger $how $path", '404', $ask($person, $how, $path, $body));
    $clean = function () use ($server, $pack): void { Job::query()->where('server_id', $server->id)->whereKeyNot($pack)->delete(); };
    // With every right but one of those it needs, nothing opens.
    foreach (["ext.worlds.$right", ...$needs] as $one) {
        $grant(array_values(array_diff(["ext.worlds.$right", ...$needs], [$one])));
        $see("without $one $how $path", '403', $ask($person, $how, $path, $body));
    }
    $grant(["ext.worlds.$right", ...$needs]);
    $see("with its rights $how $path", (string) $want, $ask($person, $how, $path, $body));
    $clean();
    $see("admin $how $path", (string) $want, $ask($admin, $how, $path, $body));
    $clean();
}
$see('work was given to the queue', '1', Queue::pushed(Work::class)->isNotEmpty() ? '1' : '0');

foreach (['../world', '/etc', '', 'none', 'worlds', 'logs', '.worlds', "wor\0ld", 'world/region', ['a']] as $name) {
    foreach (['/switch', '/delete', '/pack', '/look'] as $path) {
        $got = $ask($admin, 'POST', $path, ['world' => $name, 'dimension' => 'overworld']);
        $see("$path of ".json_encode($name), str_starts_with($got, '404') ? '404' : '422', $got);
    }
}
foreach (['../x', 'a/b', '.x', '', 'plugins', 'x_nether', 'ä', str_repeat('a', 60), ['a'], "a\nb"] as $name) {
    $see('new name '.json_encode($name), '422', $ask($admin, 'POST', '/create', ['name' => $name] + $new));
    $see('copy to '.json_encode($name), '422', $ask($admin, 'POST', '/copy', ['world' => 'world', 'name' => $name]));
}
foreach (['world', 'WORLD', 'skyblock'] as $name) { $see("taken $name", '409 {"stop":"exists"', $ask($admin, 'POST', '/create', ['name' => $name] + $new)); }
$see('seed with a line', '422', $ask($admin, 'POST', '/create', ['seed' => "1\nop=x"] + $new));
$see('type nobody knows', '422', $ask($admin, 'POST', '/create', ['type' => 'x'] + $new));
$see('delete the one in use', '409 {"stop":"active"', $ask($admin, 'POST', '/delete', ['world' => 'world']));
$see('switch to the one in use', '409 {"stop":"active"', $ask($admin, 'POST', '/switch', ['world' => 'world']));
$see('change bedrock', '409 {"stop":"bedrock"', $ask($admin, 'POST', '/delete', ['world' => 'worlds/Bedrock level']));
$see('part nobody knows', '422', $ask($admin, 'POST', '/reset', ['world' => 'world', 'part' => 'region']));
$see('dimension nobody knows', '404', $ask($admin, 'POST', '/look', ['world' => 'world', 'dimension' => '../x']));
foreach (['../a.zip', 'a/b.zip', 'server.properties', 'a.zip/', "a\n.zip"] as $file) { $see("import $file", '422', $ask($admin, 'POST', '/import', ['file' => $file, 'name' => 'other'])); }
foreach (['.worlds/1', '../x', '.worlds/in-zz', 'plugins'] as $folder) { $see("import from $folder", '422', $ask($admin, 'POST', '/import', ['file' => 'a.zip', 'folder' => $folder, 'name' => 'other'])); }
$see('import from a folder of nobody', '404', $ask($admin, 'POST', '/import', ['file' => 'a.zip', 'folder' => '.worlds/in-0123456789abcdef', 'name' => 'other']));
foreach ([['difficulty' => 'x'], ['time' => 24000], ['time' => '5'], ['spawn' => [1, 2]], ['spawn' => [1, 99999, 3]], ['weather' => "rain\nstop"], ['rules' => ["a\nstop" => true]], ['rules' => ['a b' => true]], ['rules' => ['keepInventory' => 'true']], ['rules' => ['x' => [1]]], ['hardcore' => 'yes']] as $wish) {
    $see('setting '.json_encode($wish), '422', $ask($admin, 'POST', '/settings', ['world' => 'world'] + $wish));
}
$see('no wish', '409 {"stop":"nothing"', $ask($admin, 'POST', '/settings', ['world' => 'world']));
$see('limit nobody offered', '422', $ask($admin, 'POST', '/trim', ['world' => 'world', 'dimension' => 'overworld', 'limit' => 999999, 'regions' => [[2, 0]]]));
$see('pack of another server', '404', $ask($admin, 'GET', '/packs/999999999'));

// The folder of an own upload is known again (the cache of the panel may give numbers back as text); that of another person is not.
$ask($admin, 'POST', '/upload');
$own = $last['folder'] ?? '';
Cache::put("worldx:upload:$server->uuid:$own", (string) $admin->id, 600); // as Redis gives it back
$see('an upload gets a folder', '.worlds/in-', $own);
$see('own upload, no file yet', '409 {"stop":"lost"', $ask($admin, 'POST', '/import', ['file' => 'world.zip', 'folder' => $own, 'name' => 'other']));
$grant(['ext.worlds.view', 'ext.worlds.change', 'file.read', 'file.create', 'file.update']);
$see('upload of another person', '"stop":"gone"', strstr($ask($person, 'POST', '/import', ['file' => 'world.zip', 'folder' => $own, 'name' => 'other']), '"stop"'));

// The folder where things wait is closed to the file manager, whatever way its path is written.
$panel = function (string $how, string $path, array $body = []) use ($app, $kernel, $server, $admin): string {
    $r = Request::create("/api/client/servers/$server->uuid/files$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode($body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser($admin->fresh());
    $a = $kernel->handle($r);

    return $a->getStatusCode().' '.substr($a->getContent(), 0, 200);
};
foreach (['/.worlds', '.worlds/', '/world/../.worlds', '//.worlds/1'] as $path) { $see("list $path", '403', $panel('GET', '/list?directory='.rawurlencode($path))); }
$see('read', '403', $panel('GET', '/contents?file='.rawurlencode('/.worlds/1/x')));
$see('download', '403', $panel('GET', '/download?file='.rawurlencode('/.worlds/1/x')));
$see('write', '403', $panel('POST', '/write?file='.rawurlencode('/.worlds/x')));
$see('move out', '403', $panel('PUT', '/rename', ['root' => '/', 'files' => [['from' => '.worlds/1', 'to' => 'x']]]));
$see('move in', '403', $panel('PUT', '/rename', ['root' => '/world', 'files' => [['from' => 'level.dat', 'to' => '../.worlds/x']]]));
$see('delete', '403', $panel('POST', '/delete', ['root' => '/', 'files' => ['.worlds']]));
$see('pack', '403', $panel('POST', '/compress', ['root' => '/', 'files' => ['.worlds']]));
$see('unpack into it', '403', $panel('POST', '/decompress', ['root' => '/.worlds', 'file' => 'x.zip']));
$see('make', '403', $panel('POST', '/create-folder', ['root' => '/.worlds', 'name' => 'x']));
$see('the root is open', '200', $got = $panel('GET', '/list?directory=%2F'));

// Two at once: the second one is told.
$see('first', '200', $ask($admin, 'POST', '/copy', ['world' => 'skyblock', 'name' => 'one']));
$see('second', '409 {"stop":"busy"', $ask($admin, 'POST', '/copy', ['world' => 'skyblock', 'name' => 'two']));
$see('settings meanwhile', '409 {"stop":"busy"', $ask($admin, 'POST', '/settings', ['world' => 'world', 'difficulty' => 'hard']));
$see('forget meanwhile', '409 {"stop":"busy"', $ask($admin, 'DELETE', "/kept/$kept"));
$grant(['ext.worlds.view', 'file.read']);
$see('stop what another began, without the right', '403', $ask($person, 'POST', '/cancel'));
$see('stop it', '200', $ask($admin, 'POST', '/cancel'));
$again();
Kept::query()->whereKey($kept)->delete();
$server->forceFill(['status' => Server::STATUS_SUSPENDED])->save();
$got = $ask($admin, 'POST', '/copy', ['world' => 'skyblock', 'name' => 'one']);
$see('suspended', '409', $got);
DB::rollBack();
$left = array_filter(array_keys((new Files($server->fresh()))->in('.worlds')), fn ($name) => str_starts_with((string) $name, 'in-'));
$left && (new Files($server->fresh()))->remove(...array_map(fn ($name) => ".worlds/$name", array_values($left)));
echo $wrong ? "$wrong of $asked wrong\n" : "All $asked right\n";
exit($wrong ? 1 : 0);
