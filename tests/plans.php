<?php
// With Plans: what this extension does with a stand-in for \Plans\Plans. Writes nothing, needs no node.
// Run in a panel container, from a copy of this folder: php tests/plans.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Worlds\\') && is_file($f = dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($c, 7)).'.php') ? require $f : null);
// The stand-in stands before the panel starts, so that an installed Plans is never asked. Without Plans = not enabled.
eval('namespace Plans; class Plans { public static function open($e, $s): bool { return $GLOBALS["open"]; } public static function limit($e, $s, $k): mixed { return $GLOBALS["wire"][$k] ?? null; } }');
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$GLOBALS['enabled'] = [];
$app->instance(Pterodactyl\Services\Extensions\ExtensionRepository::class, new class extends Pterodactyl\Services\Extensions\ExtensionRepository
{
    public function __construct() {}
    public function enabled(): Illuminate\Support\Collection { return collect($GLOBALS['enabled']); }
    // The settings of the owner are not under test: every setting has its default.
    public function settings(string $id): Pterodactyl\Services\Extensions\ExtensionSettings { return new Pterodactyl\Services\Extensions\ExtensionSettings('wire-none'); }
});

$wrong = $asked = 0;
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$server = new Pterodactyl\Models\Server;
$server->forceFill(['id' => 987654321, 'uuid' => '00000000-0000-4000-8000-00000000wire', 'egg_id' => 1]);
/** Plans is installed from here on, saying what is given here. */
$plans = function (array $plan = [], bool $open = true): void {
    $GLOBALS['enabled'] = ['plans' => true];
    $GLOBALS['wire'] = $plan;
    $GLOBALS['open'] = $open;
};
$defaults = json_decode((string) file_get_contents(dirname(__DIR__).'/plans.json'), true)['limits'];
use Worlds\{Allowed, Refused, World, WorldsController};

// A stand-in for the files of a server: so many worlds, nothing else.
eval('namespace Worlds; final class Files { public function __construct($s = null) {} public function in(string $d): array {
    if ($d === "") { $all = []; for ($i = 1; $i <= $GLOBALS["worlds"]; $i++) { $all["w$i"] = ["folder" => true, "size" => 0]; } return $all; }
    return str_contains($d, "/") ? [] : ["level.dat" => ["folder" => false, "size" => 1]]; } }');
$of = fn (string $m) => new ReflectionMethod(WorldsController::class, $m);
$room = function () use ($of, $server): string {
    try { $of('room')->invoke(new WorldsController, $server); return 'ok'; } catch (Refused $no) { return $no->getMessage().' '.$no->detail; }
};
$GLOBALS['worlds'] = 3;

$is('without Plans: open', true, Allowed::open($server));
$is('without Plans: any number', 'ok', $room());
$is('without Plans: download', true, Allowed::limit($server, 'download', true));
foreach ($defaults as $key => $one) { $is("without Plans the default of plans.json: $key", $one['default'], Allowed::limit($server, $key, $one['default'])); }

$plans(['worlds' => 4, 'upload' => 100, 'download' => false]);
$is('one place left', 'ok', $room());
$plans(['worlds' => 3]);
$is('full, and the number is named', 'limit_worlds 3', $room());
$plans(['worlds' => 1]);
$is('lowered below what exists: only new is refused', 'limit_worlds 1', $room());
$is('the worlds are still there', 3, count(World::all(new Worlds\Files)));
$plans(['worlds' => 0]);
$is('0 is no limit', 'ok', $room());
$plans(['upload' => 100]);
$is('smaller upload of the plan', 100, $of('largest')->invoke(new WorldsController, $server));
$plans(['upload' => 0]);
$is('no plan limit: the setting', 2048, $of('largest')->invoke(new WorldsController, $server));
$plans(['download' => false]);
$is('download closed', false, Allowed::limit($server, 'download', true));
$plans([], false);
$is('closed', false, Allowed::open($server));

// Two at once: whoever comes second finds the lock taken, so the count is never made twice side by side.
$plans(['worlds' => 4]);
$lock = Illuminate\Support\Facades\Cache::lock("worldx:server:$server->id", 30);
$lock->get();
try { Worlds\Alone::on($server, fn () => $room()); $got = 'ran'; } catch (Refused $no) { $got = $no->getMessage(); } finally { $lock->release(); }
$is('two at once', 'busy', $got);

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
