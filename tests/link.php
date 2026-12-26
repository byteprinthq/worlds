<?php

// World from a link, for real: the panel, its node and a file server with honest and hostile answers.
// Usage: php link.php <name of a server> <base of the file server> <base of its private address> [only]
// The base has to be an address the panel takes for public and that never leaves the machine (for example a docker network with 11.x), the
// private base is the same server over an address of a private network. tests/link-server.py is the server, tests/link-files.py makes its files.
// What was on the server is changed: never use one that matters.

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Server, Subuser, User};
use Worlds\{Address, Files, Job, Refused, World};

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
[, $name, $base, $inside] = $argv;
$only = $argv[4] ?? null;
$server = Server::query()->where('name', $name)->firstOrFail();
$admin = User::query()->where('root_admin', true)->orderBy('id')->firstOrFail();
$ask = function (string $how, string $path, array $body = [], ?User $as = null) use ($app, $kernel, $server, $admin): array {
    $r = Request::create("/api/client/servers/$server->uuid/extensions/worlds$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], content: $how === 'GET' ? null : json_encode((object) $body));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser(($as ?? $admin)->fresh());
    $a = $kernel->handle($r);

    return [$a->getStatusCode(), json_decode($a->getContent(), true)];
};
$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($want).', got '.json_encode($got)."\n";
    }
};
$files = new Files($server);
$clean = function (string ...$paths) use ($files): void {
    $there = array_filter($paths, fn (string $p): bool => $files->facts($p) !== null);
    if ($there !== []) {
        $files->remove(...$there);
    }
};
/** Begins a download and waits for its end. "done", "failed fetch_page" … */
$fetch = function (string $url, string $world, int $seconds = 150, ?callable $meanwhile = null) use ($ask, $is): string {
    [$code, $said] = $ask('POST', '/link', ['url' => $url, 'name' => $world]);
    if ($code !== 200) {
        return trim("$code {$said['stop']} {$said['detail']}");
    }
    $began = microtime(true);
    do {
        usleep(300_000);
        $job = Job::query()->find($said['job']['id']);
        if ($job === null) {
            return 'gone';
        }
        if ($meanwhile && $meanwhile($job) === true) {
            $meanwhile = null;
        }
    } while ($job->status === 'running' && microtime(true) - $began < $seconds);
    $is('the address is forgotten', false, isset($job->data['link']) && $job->status !== 'running');
    printf("   %-60s %-30s %5.1f s\n", substr($url, 0, 60), trim("$job->status $job->note $job->detail"), microtime(true) - $began);

    return trim("$job->status $job->note $job->detail");
};
/** What a failed download may not leave behind. */
$nothing = function (string $what) use ($files, $is): void {
    // Folders of things that can still come back stay; nothing else of a download may.
    $kept = Worlds\Kept::query()->pluck('folder')->map(fn ($f) => basename((string) $f))->all();
    $left = array_filter(array_keys($files->in('.worlds')), fn ($n) => (str_starts_with((string) $n, 'in-') || ctype_digit((string) $n)) && ! in_array((string) $n, $kept, true));
    $is("$what: nothing left in .worlds", [], array_values(array_filter($left, fn ($n) => ! Job::query()->where('note', 'choose')->exists())));
};
function filesize_there(Files $files, string $path): ?int
{
    return $files->facts($path)['size'] ?? null;
}
$part = function (string $key, callable $do) use ($only): void {
    if ($only === null || $only === $key) {
        echo "-- $key\n";
        $do();
    }
};

$part('addresses', function () use ($is): void {
    $why = function (string $url): string {
        try {
            Address::read($url)->resolve();

            return 'open';
        } catch (Refused $e) {
            return $e->getMessage();
        }
    };
    foreach (['ftp://a.example.com/w.zip' => 'fetch_address', 'file:///etc/passwd' => 'fetch_address', 'https://user:pass@example.com/w.zip' => 'fetch_address',
        'http://exa mple.com/w.zip' => 'fetch_address', 'not an address' => 'fetch_address', 'http://localhost/w.zip' => 'fetch_inside', 'http://127.0.0.1/w.zip' => 'fetch_inside',
        'http://2130706433/w.zip' => 'fetch_inside', 'http://0x7f.0.0.1/w.zip' => 'fetch_inside', 'http://[::1]/w.zip' => 'fetch_inside', 'http://[::ffff:127.0.0.1]/w.zip' => 'fetch_inside',
        'http://10.0.0.1/w.zip' => 'fetch_inside', 'http://172.18.0.1/w.zip' => 'fetch_inside', 'http://192.168.1.1/w.zip' => 'fetch_inside', 'http://169.254.169.254/latest' => 'fetch_inside',
        'http://100.64.1.1/w.zip' => 'fetch_inside', 'http://0.0.0.0/w.zip' => 'fetch_inside', 'http://[fd00::1]/w.zip' => 'fetch_inside', 'http://[fe80::1]/w.zip' => 'fetch_inside',
        'http://[64:ff9b::a00:1]/w.zip' => 'fetch_inside', 'http://[2002:a00:1::]/w.zip' => 'fetch_inside', 'http://168.63.129.16/' => 'fetch_inside', 'http://example.com:22/w.zip' => 'fetch_port',
        'https://www.planetminecraft.com/project/some-map/' => 'fetch_page', 'https://www.curseforge.com/minecraft/worlds/x' => 'fetch_page', 'https://www.mediafire.com/file/abc/w.zip/file' => 'fetch_page',
        'https://mega.nz/file/abc' => 'fetch_page', 'https://drive.google.com/file/d/x/view' => 'fetch_page'] as $url => $want) {
        $is("address $url", $want, $why($url));
    }
    $is('a public address by number', 'open', $why('http://93.184.215.14/w.zip'));
});

$part('rights', function () use ($ask, $is, $server, $base): void {
    $friend = User::query()->where('username', 'friend')->first();
    if ($friend === null) {
        echo "   no second person, skipped\n";

        return;
    }
    [$code] = $ask('POST', '/link', ['url' => "$base/f/one.zip", 'name' => 'x'], $friend);
    $is('a stranger is turned away', true, in_array($code, [403, 404], true));
    Subuser::query()->where(['user_id' => $friend->id, 'server_id' => $server->id])->delete();
    $sub = Subuser::query()->forceCreate(['user_id' => $friend->id, 'server_id' => $server->id, 'permissions' => ['websocket.connect', 'ext.worlds.view', 'file.read']]);
    [$code] = $ask('POST', '/link', ['url' => "$base/f/one.zip", 'name' => 'x'], $friend);
    $is('a helper who may only look', 403, $code);
    $sub->update(['permissions' => ['ext.worlds.change', 'file.read', 'file.update']]);
    [$code] = $ask('POST', '/link', ['url' => "$base/f/one.zip", 'name' => 'x'], $friend);
    $is('the right without the file rights of the panel', 403, $code);
    $sub->delete();
    [$code] = $ask('POST', '/link', ['url' => "$base/f/one.zip"]);
    $is('no name', 422, $code);
    [$code] = $ask('POST', '/link', ['url' => str_repeat('a', 2001), 'name' => 'x']);
    $is('an endless address', 422, $code);
    [$code] = $ask('POST', '/link', ['url' => "$base/f/one.zip", 'name' => '../x']);
    $is('a name with a path', 422, $code);
});

$part('fetch', function () use ($fetch, $is, $files, $clean, $nothing, $base, $server): void {
    foreach (['one.zip', 'one.tar.gz'] as $archive) {
        $clean('fetched');
        $is("$archive", 'done', $fetch("$base/f/$archive", 'fetched'));
        $is("$archive: level.dat is there", true, $files->facts('fetched/level.dat') !== null);
        $nothing($archive);
    }
    $clean('fetched');
    $is('a redirect', 'done', $fetch("$base/go?to=$base/f/one.zip", 'fetched'));
    $clean('fetched');
    $is('an answer without an ending in the address', 'done', $fetch("$base/disp/one.zip?as=map.bin", 'fetched'));
    $clean('fetched');
    $is('a key in the address', 'done', $fetch("$base/f/one.zip?key=SECRETKEY987", 'fetched'));
});

$part('refused', function () use ($fetch, $is, $files, $clean, $nothing, $base, $inside): void {
    $clean('refused');
    $want = [
        "$base/page" => 'failed fetch_page maps.worlds.test', "$base/liar/rar.zip" => 'failed fetch_kind', "$base/f/page.zip" => 'failed fetch_page maps.worlds.test', "$base/f/rar.zip" => 'failed fetch_kind',
        "$base/status/x" => 'failed fetch_status 404', "$base/status/x?code=500" => 'failed fetch_status 500', "$base/nolen" => 'failed fetch_size', "$base/loop" => 'failed fetch_steps',
        "$base/huge" => 'failed large', "$base/go?to=$inside/f/one.zip" => 'failed fetch_inside', "$base/go?to=http://127.0.0.1/x" => 'failed fetch_inside',
        "$base/go?to=ftp://x.example.com/x" => 'failed fetch_address', "$base/go?to=http://169.254.169.254/" => 'failed fetch_inside',
        "http://both.worlds.test/f/one.zip" => 'failed fetch_inside', "http://inside.worlds.test/f/one.zip" => 'failed fetch_inside', "http://nothing.invalid/x.zip" => 'failed fetch_name',
        "http://maps.worlds.test:9999/x.zip" => 'failed fetch_silent', "https://maps.worlds.test:80/x.zip" => 'failed fetch_secure',
    ];
    foreach ($want as $url => $say) {
        $got = $fetch($url, 'refused');
        $is($url, $say, preg_replace('/^(failed large) .*/', '$1', $got));
        $is("$url: no world", null, $files->facts('refused'));
        $nothing($url);
    }
});

$part('hostile', function () use ($fetch, $is, $files, $clean, $nothing, $base): void {
    $want = ['escape.zip' => 'failed path', 'escape2.zip' => 'failed path', 'absolute.zip' => 'failed path', 'link.zip' => 'failed link', 'link.tar.gz' => 'failed link',
        'program.zip' => 'failed program', 'bomb.zip' => 'failed too_large', 'thousands.zip' => 'failed too_many', 'nolevel.zip' => 'failed no_world', 'upper.zip' => 'failed no_world',
        'packs.zip' => 'failed no_world', 'cut.zip' => 'failed archive'];
    foreach ($want as $archive => $say) {
        $got = $fetch("$base/f/$archive", 'hostile', 300);
        $is($archive, $say, implode(' ', array_slice(explode(' ', $got), 0, 2)));
        $is("$archive: no world", null, $files->facts('hostile'));
        $nothing($archive);
    }
    $is('nothing outside', null, $files->facts('escaped.txt'));
});

$part('several', function () use ($fetch, $ask, $is, $files, $clean, $base): void {
    $clean('pick', 'pick_two');
    $is('two worlds', 'done choose', $fetch("$base/f/two.zip", 'pick'));
    [, $now] = $ask('GET', '/now');
    $job = $now['history'][0];
    $is('the choices', ['Alpha', 'Beta', 'old/Alpha'], $job['choose']['worlds']);
    [$code] = $ask('POST', '/import', ['folder' => $job['choose']['folder'], 'file' => $job['choose']['file'], 'name' => 'pick', 'pick' => '../etc']);
    $is('a choice that is none', 200, $code);
    for ($n = 0; $n < 100 && Job::query()->where('status', 'running')->exists(); $n++) {
        usleep(300_000);
    }
    $is('refused', 'no_world', Job::query()->latest('id')->value('note'));
    $is('no world from it', null, $files->facts('pick'));
});

$part('several-pick', function () use ($fetch, $ask, $is, $files, $clean, $base): void {
    $clean('pick');
    $is('two worlds', 'done choose', $fetch("$base/f/two.zip", 'pick'));
    [, $now] = $ask('GET', '/now');
    $job = $now['history'][0];
    [$code, $said] = $ask('POST', '/import', ['folder' => $job['choose']['folder'], 'file' => $job['choose']['file'], 'name' => 'pick', 'pick' => 'old/Alpha']);
    $is('chosen', 200, $code);
    for ($n = 0; $n < 100 && Job::query()->where('status', 'running')->exists(); $n++) {
        usleep(300_000);
    }
    $is('done', 'done', Job::query()->latest('id')->value('status'));
    $is('the world is there', true, $files->facts('pick/level.dat') !== null);
    $is('the archive is gone', null, $files->facts($job['choose']['folder']));
});

$part('progress', function () use ($fetch, $is, $files, $clean, $nothing, $base): void {
    $clean('big');
    $seen = [];
    $is('a large one, slowly', 'done', $fetch("$base/f/large.zip?rate=6000000", 'big', 250, function (Job $job) use (&$seen): ?bool {
        $seen[] = [$job->step, $job->percent, $job->data['got'] ?? null, $job->data['size'] ?? null];

        return false;
    }));
    $got = array_values(array_filter(array_column($seen, 2), fn ($x) => $x !== null));
    $sorted = $got;
    sort($sorted);
    $percents = array_column($seen, 1);
    $inOrder = $percents;
    sort($inOrder);
    $is('bytes only grow', $sorted, $got);
    $is('percent only grows', $inOrder, $percents);
    echo '   bytes seen: ', count(array_unique($got)), ' values, from ', min($got ?: [0]), ' to ', max($got ?: [0]), "\n";
    $is('it was in the middle', true, count(array_unique($got)) > 5);
    $is('all of it arrived', 150_000_000, filesize_there($files, 'big/region/r.9.9.mca'));
    $clean('big');
});

$part('cancel', function () use ($fetch, $ask, $is, $files, $nothing, $base): void {
    $at = null;
    $said = null;
    $is('cancelled', 'cancelled cancelled', $fetch("$base/f/large.zip?rate=3000000", 'stopped', 120, function (Job $job) use ($ask, &$at, &$said): bool {
        if (($job->data['got'] ?? 0) < 10_000_000) {
            return false;
        }
        $at = microtime(true);
        [$said] = $ask('POST', '/cancel');

        return true;
    }));
    $is('the cancel was taken', 200, $said);
    printf("   ended %.1f s after Cancel\n", microtime(true) - $at);
    sleep(4);
    $nothing('cancel');
    $is('no world', null, $files->facts('stopped'));
    $is('no download left running', '', trim((string) shell_exec('ps -o args | grep "worlds:fetch" | grep -v grep')));
});

$part('quiet', function () use ($fetch, $is, $nothing, $base): void {
    $is('the source goes quiet', 'failed fetch_silent', $fetch("$base/once/large.zip?give=100000", 'quiet', 200));
    $nothing('quiet');
    $is('the source closes half way', 'failed fetch_broken', $fetch("$base/once/large.zip?give=3000000&cut=1", 'quiet'));
    $nothing('cut off');
    $is('nothing at all', 'failed fetch_silent', $fetch("$base/silent", 'quiet'));
    $nothing('silent');
});

$part('slow', function () use ($fetch, $is, $nothing, $base): void {
    $is('too slow', 'failed fetch_slow', $fetch("$base/f/one.zip?rate=5000", 'slow', 250));
    $nothing('slow');
});

$part('limits', function () use ($fetch, $is, $nothing, $base, $server): void {
    $settings = Pterodactyl\Facades\Extensions::settings('worlds');
    $settings->set('archive', 100);
    $is('larger than the owner allows', 'failed large 100', $fetch("$base/f/large.zip", 'limit'));
    $settings->set('archive', 2048);
    $nothing('limit');
    $disk = $server->disk;
    $server->forceFill(['disk' => 300])->save();
    $is('not enough space on the server', 'failed disk', $fetch("$base/f/large.zip", 'limit'));
    $nothing('disk');
    $server->forceFill(['disk' => $disk])->save();
    $settings->set('links', false);
    $is('turned off by the owner', '409 fetch_off', $fetch("$base/f/one.zip", 'limit'));
    $settings->set('links', true);
});

$part('pin', function () use ($is, $base): void {
    // An address of the newer kind written as a number. Whether there is a way out or not, curl has to take the pin (49: it did not).
    $handle = curl_init();
    curl_setopt_array($handle, Address::read('https://[2606:4700:4700::1111]/x')->pin('2606:4700:4700::1111') + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    curl_exec($handle);
    $is('curl takes the pin of an address given as an IPv6 number', false, curl_errno($handle) === 49);
    // inside.worlds.test is the file server over its private address. Pinned to the public one, every way of writing the name has to
    // arrive there: were the pin not used, curl would look the name up itself and land inside.
    $public = gethostbyname((string) parse_url($base, PHP_URL_HOST));
    foreach (['inside.worlds.test', 'inside.worlds.test.', 'inside.worlds.test..', 'INSIDE.Worlds.TEST', 'InSiDe.worlds.test.'] as $host) {
        $address = Address::read("http://$host/status/x?code=204");
        $handle = curl_init();
        curl_setopt_array($handle, $address->pin($public) + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        curl_exec($handle);
        $is("$host goes to the pinned address", [204, true], [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), Address::went($handle, $public)]);
        $is("$host is written anew", 'http://inside.worlds.test:80/status/x?code=204', $address->url);
    }
    foreach (['inside%2eworlds%2etest', 'inside.worlds%2Etest', 'insidé.worlds.test', 'inside。worlds。test', 'ｉnside.worlds.test'] as $host) {
        try {
            Address::read("http://$host/x");
            $why = 'taken';
        } catch (Refused $e) {
            $why = $e->getMessage();
        }
        $is("$host is refused", true, in_array($why, ['fetch_name', 'fetch_address'], true));
    }
});

// A name whose answer changes, tests/link-dns.py: the name server of the panel has to be that one while this runs, see there.
// The first answer is public and passes the check, the next one is private: only a pinned connection stays outside.
$part('rebind', function () use ($fetch, $is, $files, $clean, $nothing, $base): void {
    if (! str_contains((string) @file_get_contents('/etc/resolv.conf'), getenv('LINK_DNS') ?: 'unset')) {
        echo "   the panel does not ask tests/link-dns.py, skipped\n";

        return;
    }
    $n = random_int(1, 1 << 30);
    $written = ["plain$n.rebind.test", "dot$n.rebind.test.", "dots$n.rebind.test..", "UPPER$n.Rebind.TEST", "Both$n.REBIND.test."];
    foreach ($written as $host) {
        $clean('rebound');
        $is("$host", 'done', $fetch("http://$host/f/one.zip", 'rebound'));
        $clean('rebound');
        $is("sent on to $host", 'done', $fetch("$base/go?to=".rawurlencode("http://re$host/f/one.zip"), 'rebound'));
    }
    foreach (["x$n%2erebind%2etest", "ré$n.rebind.test"] as $host) {
        $is("$host", '409 fetch_name', $fetch("http://$host/f/one.zip", 'rebound'));
        $clean('rebound');
        $is("sent on to $host", 'failed fetch_name', $fetch("$base/go?to=".rawurlencode("http://$host/f/one.zip"), 'rebound'));
    }
    $nothing('rebind');
    $clean('rebound');
});

echo "$asked asked, $wrong wrong\n";
