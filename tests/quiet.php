<?php

// What runs on the schedule of the panel, and when: nothing while nothing is set up, the right job at the right minute once something is.
// Everything happens inside one database transaction that is taken back at the end, on a test panel with the extension installed.
// Never point it at a panel people use.
declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as Job;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

const PREFIX = 'worlds:';
const TABLES = ['worldx_jobs', 'worldx_kept'];

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Starts the console of the panel, which is where extensions hand in their jobs.
$app->make(Kernel::class)->all();
Queue::fake();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$mine = fn () => collect($app->make(Schedule::class)->events())->filter(fn (Job $one): bool => str_starts_with((string) $one->description, PREFIX));
// What the schedule would do at this time: the jobs whose minute it is and whose question is answered with yes.
$runs = function (string $time) use ($app, $mine): array {
    Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
    $names = $mine()->filter(fn (Job $one): bool => $one->isDue($app) && $one->filtersPass($app))->map(fn (Job $one): string => substr((string) $one->description, strlen(PREFIX)))->sort()->values()->all();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();

    return $names;
};
// A row with only what the question looks at; the rest may stay empty.
$row = fn (string $table, array $with) => DB::table($table)->insert($with);
$times = ['00:00', '00:23', '00:37', '00:53', '04:50', '12:00', '12:01', '12:05', '12:37', '12:47', '12:53'];
$server = (int) DB::table('servers')->min('id');
$clear = function (): void {
    foreach (TABLES as $table) {
        DB::table($table)->delete();
    }
};

// Only a node that does not answer is left alone, not one that answers with an error about one server.
$said = fn (Throwable $why) => new Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException($why);
$gone = $said(new Illuminate\Http\Client\ConnectionException('cURL error 28'));
$answered = $said(new Illuminate\Http\Client\RequestException(new Illuminate\Http\Client\Response(new GuzzleHttp\Psr7\Response(500))));
$is('no answer, also wrapped once more', [true, true, false, false], [Worlds\Round::noAnswer($gone), Worlds\Round::noAnswer(new RuntimeException('x', 0, $gone)), Worlds\Round::noAnswer($answered), Worlds\Round::noAnswer(new RuntimeException('x'))]);

DB::statement("SET SESSION sql_mode = ''");
DB::statement('SET SESSION foreign_key_checks = 0');
DB::beginTransaction();
try {
    $clear();
    // A panel that was used lately remembers where something was sent to.
    Cache::forget('worldx:uploads');
    foreach ($times as $time) {
        $is("nothing set up, $time", [], $runs("2026-12-27 $time"));
    }

    Cache::forget('worldx:uploads');
    $row('worldx_jobs', ['server_id' => $server, 'status' => 'done', 'kind' => 'x', 'steps' => '[]', 'data' => '{}', 'updated_at' => '2020-01-01 00:00:00']);
    $is('only a finished job: the cleaning once an hour, at its own minute', [[], ['clean'], []], [$runs('2026-12-27 12:01'), $runs('2026-12-27 12:53'), $runs('2026-12-27 12:00')]);
    DB::table('worldx_jobs')->update(['status' => 'running', 'updated_at' => '2037-01-01 00:00:00']);
    $is('work that goes on by itself is left alone', [], $runs('2026-12-27 12:01'));
    DB::table('worldx_jobs')->update(['updated_at' => '2020-01-01 00:00:00']);
    $is('work that lost its worker is picked up', ['wake'], $runs('2026-12-27 12:01'));
} finally {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
echo "$asked checked, ", $wrong === 0 ? 'all right' : "$wrong wrong", "\n";
exit($wrong === 0 ? 0 : 1);
