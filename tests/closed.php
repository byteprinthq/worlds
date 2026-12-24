<?php
// The file manager must not reach the folder of this extension, also when Trash is installed. Usage: php closed.php <name of a server of its own> [last]
// The panel starts extensions by the names of their folders. With "last" the order is turned round here, so that Trash starts after this one.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pterodactyl\Models\{Server, User};
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Worlds\Files;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
if (($argv[2] ?? '') === 'last') {
    $app->afterResolving(ExtensionRepository::class, function (ExtensionRepository $all): void {
        static $turned = false;
        if ($turned) { return; }
        $turned = true;
        $list = $all->discovered();
        (new ReflectionProperty($all, 'discovered'))->setValue($all, $list->reverse());
    });
}
if ($provider = getenv('WORLDX_PROVIDER')) { require $provider; }
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
$app->bind(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, fn () => new class { public function handle($r, $n) { return $n($r); } });
$server = Server::query()->where('name', $argv[1] ?? '')->firstOrFail();
$files = new Files($server);
$ask = function (string $how, string $path, array $body = [], ?string $plain = null) use ($app, $kernel, $server): array {
    $r = Request::create("/api/client/servers/$server->uuid/files/$path", $how, server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => $plain === null ? 'application/json' : 'text/plain'], content: $how === 'GET' ? null : ($plain ?? json_encode((object) $body)));
    $app->instance('request', $r);
    $app['auth']->forgetGuards();
    $app['auth']->guard('web')->setUser(User::query()->where('root_admin', true)->firstOrFail());
    $a = $kernel->handle($r);

    return [$a->getStatusCode(), (string) $a->getContent()];
};
echo 'Trash: ', class_exists(Trash\Bin::class) ? (Trash\Rules::covers($server) ? 'on' : 'installed, not for this server') : 'not installed', "\n";
echo 'Order: ', $app->make(ExtensionRepository::class)->enabled()->keys()->implode(', '), "\n";
$files->folder('.worlds/closed-test');
$files->write('.worlds/closed-test/a.txt', 'only copy');
$files->write('beside.txt', 'x');
$wrong = 0;
foreach ([
    'delete the folder' => ['POST', 'delete', ['root' => '/', 'files' => ['.worlds']]],
    'delete in it' => ['POST', 'delete', ['root' => '/.worlds', 'files' => ['closed-test']]],
    'delete with others' => ['POST', 'delete', ['root' => '/', 'files' => ['beside.txt', '.worlds/closed-test/a.txt']]],
    'delete by a detour' => ['POST', 'delete', ['root' => '/logs/..', 'files' => ['./.worlds']]],
    'rename the folder' => ['PUT', 'rename', ['root' => '/', 'files' => [['from' => '.worlds', 'to' => 'mine']]]],
    'rename out of it' => ['PUT', 'rename', ['root' => '/', 'files' => [['from' => '.worlds/closed-test/a.txt', 'to' => 'mine.txt']]]],
    'rename into it' => ['PUT', 'rename', ['root' => '/', 'files' => [['from' => 'beside.txt', 'to' => '.worlds/closed-test/b.txt']]]],
    'write' => ['POST', 'write?file='.rawurlencode('/.worlds/closed-test/a.txt'), [], 'other'],
    'read' => ['GET', 'contents?file='.rawurlencode('/.worlds/closed-test/a.txt')],
    'look in' => ['GET', 'list?directory='.rawurlencode('/.worlds')],
    'copy' => ['POST', 'copy', ['location' => '/.worlds/closed-test/a.txt']],
    'pack' => ['POST', 'compress', ['root' => '/', 'files' => ['.worlds']]],
    'make a folder' => ['POST', 'create-folder', ['root' => '/.worlds', 'name' => 'x']],
] as $name => $call) {
    [$code] = $ask(...$call);
    $there = $files->facts('.worlds/closed-test/a.txt') !== null && $files->text('.worlds/closed-test/a.txt') === 'only copy' && array_keys($files->in('.worlds/closed-test')) === ['a.txt'] && $files->facts('beside.txt') !== null;
    $right = $code === 403 && $there;
    if (! $right) { $wrong++; $files->folder('.worlds/closed-test'); $files->write('.worlds/closed-test/a.txt', 'only copy'); $files->write('beside.txt', 'x'); }
    echo $right ? 'right' : 'WRONG', " $name: $code", $there ? '' : ', it is not as it was', "\n";
}
[$code, $list] = $ask('GET', 'list?directory=/');
$hidden = $code === 200 && ! str_contains($list, '.worlds');
echo $hidden ? 'right' : 'WRONG', " not shown\n";
[$code] = $ask('POST', 'delete', ['root' => '/', 'files' => ['beside.txt']]);
echo $code < 300 && $files->facts('beside.txt') === null ? 'right' : 'WRONG', " other files can be deleted: $code\n";
$files->remove('.worlds/closed-test');
echo $wrong || ! $hidden ? "something is wrong\n" : "all right\n";
