<?php
// What runs every minute costs one question while nothing waits, and still does its work when something does. Writes to a table in memory only.
// Run in a panel container, from a copy of this folder: timeout 120 php tests/schedule.php
declare(strict_types=1);

require '/app/vendor/autoload.php';
spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Worlds\\') && is_file($f = dirname(__DIR__).'/php/'.str_replace('\\', '/', substr($c, 7)).'.php') ? require $f : null);
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\{Bus, DB};

config(['database.connections.wire' => ['driver' => 'sqlite', 'database' => ':memory:'], 'database.default' => 'wire']);
$wrong = $asked = $queries = 0;
DB::listen(function () use (&$queries): void { $queries++; });
$is = function (string $name, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) { $wrong++; echo "WRONG $name: wanted ".json_encode($want).', got '.json_encode($got)."\n"; }
};
$ask = function (Closure $what) use (&$queries): array {
    Bus::fake();
    $queries = 0;
    $said = $what();

    return [$said, $queries, count(Bus::dispatched(Worlds\Work::class))];
};
$then = fn (int $minutes): string => now()->subMinutes($minutes)->format('Y-m-d H:i:s');
DB::statement('create table worldx_jobs (id integer primary key, server_id int, status text, tick int, updated_at text, created_at text)');
$row = fn (string $status, int $ago) => DB::table('worldx_jobs')->insert(['server_id' => 1, 'status' => $status, 'tick' => 0, 'updated_at' => $then($ago), 'created_at' => $then($ago)]);

$row('done', 60);
$is('nothing waits: one question, nothing queued', [1, 0], array_slice($ask(fn () => Worlds\Work::wake()), 1));
$row('running', 1);
$is('one that goes on by itself is left alone', [1, 0], array_slice($ask(fn () => Worlds\Work::wake()), 1));
$row('running', 10);
$is('one that got lost, as after a restart, is queued again', 1, $ask(fn () => Worlds\Work::wake())[2]);
$is('and not a second time the next minute', 0, $ask(fn () => Worlds\Work::wake())[2]);

echo "$asked asked, $wrong wrong\n";
exit($wrong ? 1 : 0);
