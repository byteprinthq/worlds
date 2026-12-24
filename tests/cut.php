<?php
// Breaks every job at every single change it makes on the node, and looks at every byte of the worlds afterwards. Three ways to break: the program is killed right after
// the change (kill), the disk is full at it and half a file is left (full), the node is gone from then on (gone).
// Usage: php cut.php <name of a server of its own, off, with the samples of worlds.py> [kind] [kill|undo|full|gone]. Never use a server that matters.
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\{Response, Utils};
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Http};
use Psr\Http\Message\RequestInterface;
use Pterodactyl\Models\{Server, User};
use Worlds\{Files, Job, Kept, Names, Steps};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$app->instance('request', Request::create('/'));
// The queue of the panel stays out of it: here every step is taken by hand.
config(['queue.default' => 'nowhere', 'queue.connections.nowhere' => ['driver' => 'null']]);

/** The nth change on the node goes wrong. */
$mark = getenv('WORLDX_MARK') ?: '/tmp/worldx-cut-'.getmypid();
putenv("WORLDX_MARK=$mark");
$break = function (string $how, int $which) use ($mark): void {
    // An object: a number would be counted anew for each request.
    $count = (object) ['n' => 0];
    Http::globalMiddleware(fn (callable $next): callable => function (RequestInterface $request, array $options) use ($next, $how, $which, $count, $mark) {
        if ($how === 'gone' && $count->n >= $which) {
            return Create::rejectionFor(new ConnectException('cURL error 7: no node', $request));
        }
        // Nothing needs room to be deleted.
        if ($request->getMethod() === 'GET' || ($how === 'full' && str_ends_with($request->getUri()->getPath(), '/files/delete')) || ++$count->n !== $which) {
            return $next($request, $options);
        }
        file_put_contents($mark, "$how $which ".$request->getUri()->getPath());
        if ($how === 'gone') {
            return Create::rejectionFor(new ConnectException('cURL error 7: no node', $request));
        }
        if ($how === 'full') {
            $body = (string) $request->getBody();
            if (str_ends_with($request->getUri()->getPath(), '/files/write')) {
                $next($request->withBody(Utils::streamFor(substr($body, 0, intdiv(strlen($body), 2))))->withHeader('Content-Length', (string) intdiv(strlen($body), 2)), $options)->wait();
            }

            return Create::promiseFor(new Response(500, ['Content-Type' => 'application/json'], '{"error":"write: no space left on device"}'));
        }
        $next($request, $options)->wait();
        posix_kill(getmypid(), SIGKILL);
    });
};
$ask = function (Server $server, string $how, string $path, array $body = []) use ($app, $kernel): array {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/worlds$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser(User::query()->where('root_admin', true)->firstOrFail());
    $a = $kernel->handle($r);

    return [$a->getStatusCode(), json_decode($a->getContent(), true)];
};

if ($argv[1] === '--run') {
    $break($argv[3], (int) $argv[4]);
    for ($job = Job::query()->findOrFail($argv[2]), $n = 0; $job->status === 'running' && $n < 200; $n++) {
        $wait = app(Steps::class)->run($job);
        $job->tick++;
        $job->save();
        if ($wait > 0) { usleep($argv[3] === 'gone' ? 1000 : 300_000); }
    }
    exit;
}
if ($argv[1] === '--ask') {
    $break($argv[5], (int) $argv[6]);
    echo json_encode($ask(Server::query()->findOrFail($argv[2]), 'POST', $argv[3], json_decode($argv[4], true)));
    exit;
}

$server = Server::query()->where('name', $argv[1])->firstOrFail();
$files = new Files($server);
$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): bool {
    $asked++;
    if ($want === $got) { return true; }
    $wrong++;
    if (is_array($want) && is_array($got)) { $got = ['missing' => array_keys(array_diff_key($want, $got)), 'new' => array_keys(array_diff_key($got, $want)), 'other' => array_keys(array_diff_assoc(array_intersect_key($got, $want), $want))]; $want = 'the same'; }
    echo "WRONG $name: wanted ".json_encode($want).', got '.substr(json_encode($got), 0, 600)."\n";

    return false;
};
/** Every file with the checksum of its bytes. Between two breaks only the worlds the job has to do with are read, that is long enough. */
$near = '//';
$bytes = function (string $path) use (&$bytes, &$near, $files): array {
    $all = [];
    foreach ($files->in($path) as $name => $one) {
        if ($path === '' && ! preg_match($near, (string) $name)) { continue; }
        if ($path === '' && (! ($one['folder'] || $name === 'server.properties') || in_array((string) $name, [Names::FOLDER, 'logs'], true))) { continue; }
        $at = ltrim("$path/$name", '/');
        $all += $one['folder'] ? ["$at/" => ''] + $bytes($at) : [$at => hash('sha256', $files->text($at, 400_000_000))];
    }

    return $all;
};
$hidden = fn (): array => $files->facts(Names::FOLDER) === null ? [] : array_map(strval(...), array_keys($files->in(Names::FOLDER)));
$self = fn (string ...$what): string => (string) shell_exec('php '.escapeshellarg(__FILE__).' '.implode(' ', array_map(escapeshellarg(...), $what)).' 2>/dev/null');
$run = function (Job $job, string $how = 'none', int $n = 0) use ($self, $mark): Job { @unlink($mark); $self('--run', (string) $job->id, $how, (string) $n); return $job->fresh(); };
$begin = function (string $path, array $body) use ($ask, $server): Job {
    [$code, $said] = $ask($server, 'POST', $path, $body);
    if ($code !== 200) { throw new Exception("$path: $code ".json_encode($said)); }
    return Job::query()->findOrFail($said['job']['id']);
};
$newest = fn (): Kept => Kept::query()->where('server_id', $server->id)->latest('id')->firstOrFail();
$back = function () use ($begin, $newest, $run, $is, $server): void {
    $is('back', 'done', $run($begin('/kept/'.$newest()->id, []))->status);
    // What lay there instead is kept in exchange; it is not needed here.
};
$tidy = function () use ($server, $files): void {
    Kept::query()->where('server_id', $server->id)->delete();
    Job::query()->where('server_id', $server->id)->delete();
    if ($files->facts(Names::FOLDER) !== null) { $files->remove(Names::FOLDER); }
    Cache::lock("worldx:server:$server->id")->forceRelease();
};

$regions = function () use ($ask, $server, $begin, $run): array {
    $run($begin('/look', ['world' => 'world', 'dimension' => 'overworld']));
    $map = $ask($server, 'GET', '/map?world=world&dimension=overworld')[1];

    return array_values(array_map(fn (array $r): array => [$r[0], $r[1]], array_filter($map['regions'], fn (array $r): bool => $r[3] === 0 && ! $r[4])));
};
// What is asked, and how it is taken back afterwards.
$kinds = [
    'rename' => [fn () => ['/rename', ['world' => 'skyblock', 'name' => 'sky two']], fn () => $run($begin('/rename', ['world' => 'sky two', 'name' => 'skyblock']))],
    'copy' => [fn () => ['/copy', ['world' => 'adventure map', 'name' => 'second']], fn () => $files->remove('second')],
    'delete' => [fn () => ['/delete', ['world' => 'skyblock']], $back],
    'nether' => [fn () => ['/reset', ['world' => 'skyblock', 'part' => 'nether']], $back],
    'end' => [fn () => ['/reset', ['world' => 'skyblock', 'part' => 'end']], $back],
    'players' => [fn () => ['/reset', ['world' => 'world', 'part' => 'players']], $back],
    'trim' => [fn () => ['/trim', ['world' => 'world', 'dimension' => 'overworld', 'limit' => 0, 'regions' => $regions()]], $back],
    'import' => [fn () => ['/import', ['file' => 'good.zip', 'name' => 'came']], fn () => $files->remove('came')],
    'pack' => [fn () => ['/pack', ['world' => 'adventure map']], fn () => null],
    'switch' => [fn () => ['/switch', ['world' => 'adventure map', 'newer' => true]], fn () => $run($begin('/switch', ['world' => 'world', 'newer' => true]))],
];
$tidy();
if (($argv[2] ?? 'switch') === 'switch') { foreach (['adventure map', 'world'] as $one) { $run($begin('/switch', ['world' => $one, 'newer' => true])); } }
$whole = $start = $bytes('');
echo count($start), " files and folders\n";
if (in_array($argv[2] ?? 'import', ['import'], true)) {
    $at = tempnam(sys_get_temp_dir(), 'zip'); unlink($at);
    $zip = new ZipArchive; $zip->open($at, ZipArchive::CREATE);
    foreach (['level.dat', 'region/r.0.0.mca', 'DIM-1/region/r.0.0.mca'] as $one) { $zip->addFromString("deep/map/$one", $files->text("adventure map/$one", 90_000_000)); }
    $zip->close();
    $files->write('good.zip', file_get_contents($at)); unlink($at);
}
if (($argv[2] ?? 'back') === 'back') {
    // Something new lies where the kept part comes back to, so both have to change places.
    $near = '/^sky|^server/';
    $start = $bytes('');
    foreach (['kill', 'undo', 'full', 'gone'] as $how) {
        if (($argv[3] ?? $how) !== $how) { continue; }
        for ($n = 1; $n < 60; $n++) {
            $run($begin('/reset', ['world' => 'skyblock', 'part' => 'nether']));
            $row = $newest();
            $files->folder('skyblock_nether/DIM-1/region'); $files->write('skyblock_nether/DIM-1/region/new.txt', 'new');
            $between = $bytes('');
            $job = $run($begin("/kept/$row->id", []), $how === 'undo' ? 'kill' : $how, $n);
            $at = @file_get_contents($mark);
            $name = 'back, '.($at ?: "$how $n, whole");
            if ($at && $how === 'kill') { $job = $run($job); }
            // Once it is done only the tidying is left, and that is nothing to undo.
            $was = $how;
            if ($at && in_array($how, ['undo', 'gone'], true) && $job->status === 'done' && $job->note === null) { $how = 'kill'; }
            if ($at && $how === 'undo') { $job->update(['step' => 'mend']); $job = $run($job); $is("$name, put back", 'done mended', trim("$job->status $job->note $job->detail")); }
            if ($at && $job->note === 'stuck') {
                $is("$name, what it needs cannot be deleted", 'held', $ask($server, 'DELETE', "/kept/$row->id")[1]['stop'] ?? null);
                $ask($server, 'POST', "/stuck/$job->id"); $job = $run($job->fresh()); $is("$name, brought back", 'done mended', trim("$job->status $job->note $job->detail"));
            }
            if ($at && $how !== 'kill') { $is("$name, as between", $between, $bytes('')); $job = $run($begin("/kept/$row->id", [])); }
            $is("$name, done", 'done', trim("$job->status $job->note $job->detail"));
            if (! $is("$name, every byte", $start, $bytes(''))) { exit("The worlds are not as before; stopped.\n"); }
            $tidy();
            $how = $was;
            if (! $at) { break; }
        }
        echo "back $how: ", $n - 1, " places\n";
    }
    $near = '//';
}
foreach ($kinds as $kind => [$wish, $undo]) {
    if (($argv[2] ?? $kind) !== $kind) { continue; }
    [$path, $body] = $wish();
    $near = match ($kind) { 'rename', 'delete', 'nether', 'end' => '/^sky|^server/', 'copy' => '/^adv|^second|^server/', 'switch' => '/^server/', 'import' => '/^came|^server/', 'pack' => '/^adv|^archive|^server/', default => '/^world|^server/' };
    $start = $bytes('');
    $is("$kind", 'done', $run($begin($path, $body))->status);
    $after = $bytes('');
    $is("$kind changes something", $kind !== 'pack', $after !== $start);
    $undo();
    $is("$kind, every byte is back", $start, $bytes(''));
    $tidy();
    foreach (['kill', 'undo', 'full', 'gone'] as $how) {
        if (($argv[3] ?? $how) !== $how) { continue; }
        for ($n = 1; $n < 60; $n++) {
            [$path, $body] = $wish();
            $job = $run($begin($path, $body), $how === 'undo' ? 'kill' : $how, $n);
            $at = @file_get_contents($mark);
            if (! $at) { $is("$kind $how $n came to its end", 'done', $job->status); $undo(); $tidy(); break; }
            $name = "$kind, $at";
            if ($how === 'kill') {
                $job = $run($job);
                if ($is("$name, goes on", 'done', trim("$job->status $job->note"))) { $is("$name, result", $after, $bytes('')); $undo(); }
            } elseif (in_array($how, ['undo', 'gone'], true) && $job->status === 'done') {
                $is("$name, only the tidying was left", $after, $bytes('')); $undo();
            } elseif ($how === 'undo') {
                $job->update(['step' => 'mend']);
                $job = $run($job);
                $is("$name, put back", 'done mended', trim("$job->status $job->note $job->detail"));
            } elseif ($how === 'full') {
                $is("$name, failed", 'failed disk', trim("$job->status $job->note $job->detail"));
            } else {
                $is("$name, failed", true, $job->status === 'failed' && in_array($job->note, ['node', 'stuck'], true));
                if ($job->note === 'stuck') {
                    $is("$name, on the page", [$job->id], array_column($ask($server, 'GET', '/')[1]['stuck'], 'id'));
                    $said = $ask($server, 'POST', "/stuck/$job->id");
                    // And broken once more while it is put back.
                    $job = $run($job->fresh(), 'kill', $n % 3 + 1);
                    if ($job->status === 'running') { $job = $run($job); }
                    $is("$name, brought back", [200, 'done mended'], [$said[0], trim("$job->status $job->note $job->detail")]);
                }
            }
            if (! $is("$name, every byte", $start, $bytes(''))) { exit("The worlds are not as before; stopped.\n"); }
            if ($how === 'full' || $job->note === 'mended') { $is("$name, nothing hidden left", [], $hidden()); }
            $tidy();
        }
        echo "$kind $how: ", $n - 1, " places\n";
    }
    $near = '//';
    $is("$kind, all worlds in the end", $whole, $bytes(''));
}
if (in_array($argv[2] ?? 'settings', ['settings'], true)) {
    $body = json_encode(['world' => 'skyblock', 'difficulty' => 'hard', 'rules' => ['keepInventory' => true]]);
    foreach (['world' => json_encode(['world' => 'world', 'difficulty' => 'hard', 'mode' => 'creative']), 'skyblock' => $body] as $world => $body) {
        $near = $world === 'world' ? '/^world$|^server/' : '/^sky|^server/';
        $start = $bytes('');
        foreach (['kill', 'full', 'gone'] as $how) {
            if (($argv[3] ?? $how) !== $how) { continue; }
            for ($n = 1; $n < 60; $n++) {
                @unlink($mark);
                $said = json_decode($self('--ask', (string) $server->id, '/settings', $body, $how, (string) $n), true);
                Cache::lock("worldx:server:$server->id")->forceRelease();
                $at = @file_get_contents($mark);
                $row = Kept::query()->where('server_id', $server->id)->latest('id')->first();
                $name = "settings of $world, ".($at ?: "$how $n, whole");
                if ($how === 'full' && $at) { $is("$name, says so", [409, 'disk'], [$said[0] ?? null, $said[1]['stop'] ?? null]); }
                if ($how !== 'full' && $row !== null) {
                    [$code, $answer] = $ask($server, 'POST', "/kept/$row->id");
                    if ($code === 200) { $job = $run(Job::query()->findOrFail($answer['job']['id'])); $is("$name, back", 'done', trim("$job->status $job->note $job->detail")); }
                    else { $is("$name, nothing to bring back", 'gone', $answer['stop'] ?? $answer); }
                } elseif ($row !== null) { $back(); }
                if (! $is("$name, every byte", $start, $bytes(''))) { exit("The worlds are not as before; stopped.\n"); }
                if ($how === 'full' && $at) { $is("$name, nothing hidden left", [], $hidden()); }
                $tidy();
                if (! $at) { break; }
            }
            echo "settings of $world $how: ", $n - 1, " places\n";
        }
    }
}
echo $wrong ? "$wrong of $asked wrong\n" : "$asked right\n";
exit($wrong ? 1 : 0);
