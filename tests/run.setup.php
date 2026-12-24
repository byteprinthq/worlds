<?php
// The servers of tests/run.sh, made on the panel and its node, and taken away again with "clean". Everything that begins with "worlds run" or "worldsrun-" is ours.
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\{CreatesServers, DeletesServers};
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\{Allocation, Egg, Node, Server, User};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

foreach (Server::query()->where('name', 'like', 'worlds run %')->get() as $old) {
    app(DeletesServers::class)->withForce()->delete($old);
}
Egg::query()->where('name', 'like', 'worlds run %')->get()->each->delete();
User::query()->where('username', 'like', 'worldsrun-%')->delete();
Allocation::query()->where('ip_alias', 'worldsrun')->delete();
if (($argv[1] ?? '') === 'clean') {
    exit("Cleaned.\n");
}

$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => 'worldsrun-person', 'email' => 'worldsrun-person@example.test', 'name_first' => 'Test', 'name_last' => 'Person', 'password' => Str::random(60), 'language' => 'en', 'root_admin' => false]);
$egg = function (string $name, array $more): Egg {
    $egg = Egg::query()->where('name', 'Test game')->firstOrFail()->replicate();
    $egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => "worlds run $name", 'docker_images' => ['Test' => '~byteprint-worlds-test:1'], 'script_install' => "#!/bin/bash\n",
        'config_startup' => '{"done": "Done ("}', 'config_stop' => 'stop', 'config_files' => '{}', 'features' => [], ...$more])->save();

    return $egg;
};
$place = fn (string $ip, int $port): Allocation => Allocation::query()->forceCreate(['node_id' => Node::query()->orderBy('id')->value('id'), 'ip' => $ip, 'ip_alias' => 'worldsrun', 'port' => $port]);
$make = function (string $name, Egg $egg, Allocation $at, int $disk = 1000) use ($admin): Server {
    $server = app(CreatesServers::class)->create(['name' => "worlds run $name", 'description' => '', 'owner_id' => $admin->id, 'egg_id' => $egg->id, 'image' => '~byteprint-worlds-test:1', 'startup' => $egg->startup,
        'environment' => [], 'memory' => 512, 'swap' => 0, 'disk' => $disk, 'io' => 500, 'cpu' => 200, 'database_limit' => 0, 'allocation_limit' => 2, 'backup_limit' => 3, 'allocation_id' => $at->id, 'skip_scripts' => true]);
    for ($end = time() + 120; $server->fresh()->status !== null && time() < $end; usleep(500_000)) {
    }
    if ($server->fresh()->status !== null) {
        throw new RuntimeException("$name was not installed by the node: {$server->fresh()->status}");
    }

    return $server->fresh();
};

$java = $egg('Minecraft', ['startup' => 'python server.py java -jar server.jar', 'features' => ['eula']]);
// Every part that changes files gets the samples afresh, on a server of its own.
foreach (['ask' => 1000, 'fit' => 1000, 'run' => 1000, 'audit' => 1000, 'closed' => 1000, 'cut' => 1000, 'full' => 75] as $name => $disk) {
    $server = $make($name, $java, $place('0.0.0.0', 47840 + count(Server::query()->where('name', 'like', 'worlds run %')->get())), $disk);
    $files = Daemon::server($server)->files();
    $files->putContent('/samples.zip', (string) file_get_contents(__DIR__.'/../samples.zip'));
    $files->decompressFile('/', 'samples.zip');
    $files->deleteFiles('/', ['samples.zip']);
    foreach (['server.py', 'worlds.py'] as $one) {
        $files->putContent("/$one", (string) file_get_contents(__DIR__."/$one"));
    }
    $files->putContent('/server.properties', "level-name=world\ndifficulty=easy\ngamemode=survival\n");
    // As if it had run before: the page compares the worlds with the version its log names.
    $files->createDirectory('logs', '/');
    $files->putContent('/logs/latest.log', "[10:00:00] [Server thread/INFO]: Starting minecraft server version 26.4.1\n");
}
echo "Made.\n";
