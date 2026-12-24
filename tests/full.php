<?php
// The disk of the server is really full, as the node counts it. Usage: php full.php <name of a server of its own, off, with the samples and a disk of 75 MiB>
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Server, User};
use Worlds\{Files, Job, Kept, Names, Steps};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
config(['queue.default' => 'nowhere', 'queue.connections.nowhere' => ['driver' => 'null']]);
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$files = new Files($server);
$ask = function (string $path, array $body) use ($app, $kernel, $server): array {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/worlds$path", 'POST', server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser(User::query()->where('root_admin', true)->firstOrFail());
    $a = $kernel->handle($r);

    return [$a->getStatusCode(), json_decode($a->getContent(), true)];
};
$do = function (string $path, array $body) use ($ask): string {
    [$code, $said] = $ask($path, $body);
    if (! isset($said['job'])) { return "$code ".($said['stop'] ?? json_encode($said)); }
    $job = Job::query()->findOrFail($said['job']['id']);
    for ($n = 0; $job->status === 'running' && $n < 300; $n++) { if (app(Steps::class)->run($job) > 0) { usleep(300_000); } $job->tick++; $job->save(); }

    return trim("$job->status $job->note $job->detail");
};
$bytes = function (string $path) use (&$bytes, $files): array {
    $all = [];
    foreach ($files->in($path) as $name => $one) { $at = ltrim("$path/$name", '/'); $all += $one['folder'] ? ["$at/" => ''] + $bytes($at) : [$at => hash('sha256', $files->text($at, 400_000_000))]; }

    return $all;
};
$wrong = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong): void { if ($want !== $got) { $wrong++; } echo $want === $got ? 'right' : 'WRONG', " $name: ", substr(json_encode(is_array($got) ? count($got).' files' : $got), 0, 300), "\n"; };
Kept::query()->where('server_id', $server->id)->delete(); Job::query()->where('server_id', $server->id)->delete();
if ($files->facts(Names::FOLDER) !== null) { $files->remove(Names::FOLDER); }
$start = $bytes('');
$is('copy of a world that is too large', 'failed disk', $do('/copy', ['world' => 'world', 'name' => 'too much']));
$is('every byte as before', $start, $bytes(''));
// Now to the last bytes.
for ($size = 16_000_000, $n = 0; $size >= 100; ) { try { $files->write("filler/$n", random_bytes($size)); $n++; } catch (Throwable) { if ($files->facts("filler/$n") !== null) { $files->remove("filler/$n"); } $size = intdiv($size, 2); } }
$is('there is no more room', true, (function () use ($files): bool { try { $files->write('more', str_repeat('x', 4000)); $files->remove('more'); return false; } catch (Throwable $x) { return Files::full($x); } })());
$full = $bytes('');
$is('settings', '409 disk', $do('/settings', ['world' => 'skyblock', 'difficulty' => 'hard']));
$is('settings of the world in use', '409 disk', $do('/settings', ['world' => 'world', 'difficulty' => 'hard', 'mode' => 'creative']));
$is('every byte as before', $full, $bytes(''));
$is('taking away needs no room', 'done', $do('/reset', ['world' => 'skyblock', 'part' => 'nether']));
$is('and so does bringing back', 'done', $do('/kept/'.Kept::query()->where('server_id', $server->id)->latest('id')->value('id'), []));
$is('every byte as before', $full, $bytes(''));
$is('the End, where a file is written', 'failed disk', $do('/reset', ['world' => 'skyblock', 'part' => 'end']));
$is('every byte as before', $full, $bytes(''));
$files->remove('filler');
echo $wrong ? "$wrong wrong\n" : "all right\n";
