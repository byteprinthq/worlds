<?php

declare(strict_types=1);

namespace Worlds;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Pterodactyl\Contracts\Servers\SendsServerCommands;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Nodes\NodeJwt;
use Throwable;

final class WorldsController
{
    /** What the panel itself asks for the same thing. Our own right alone opens nothing that is closed to the person elsewhere. */
    private const array NEEDS = [
        'view' => ['file.read'],
        'switch' => ['file.read', 'file.update'],
        'change' => ['file.read', 'file.create', 'file.update'],
        'delete' => ['file.read', 'file.delete'],
        'download' => ['file.read', 'file.read-content', 'file.archive'],
    ];

    private const array POWER = ['control.start', 'control.stop'];

    private const array KINDS = ['normal' => 'minecraft:normal', 'flat' => 'minecraft:flat', 'large' => 'minecraft:large_biomes', 'amplified' => 'minecraft:amplified'];

    public function page(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');
        $host = new Host($server);
        $active = $host->active();
        $all = World::all($host->files);
        $facts = [];
        foreach ($all as $world) {
            $facts[$world->folder] = $this->facts($server, $host, $world);
        }
        $version = $host->version();
        $running = $this->running($version, $facts);
        $days = Rules::number('days');
        $software = Fit::software($server, $host->files);
        $worlds = array_map(fn (World $world): array => [
            'folder' => $world->folder, 'layout' => $world->layout, 'folders' => $world->folders, 'dimensions' => array_keys($world->dimensions),
            'active' => $world->folder === $active || $world->folder === "worlds/$active",
            'against' => $facts[$world->folder] === null || $world->layout === 'bedrock' ? 'unknown' : Host::compare($facts[$world->folder], $running),
            'fits' => $facts[$world->folder] === null ? null : Fit::of($host->files, $world, $software),
            'facts' => $facts[$world->folder] === null ? null : array_diff_key($facts[$world->folder], ['data_version' => 0]),
        ], $all);
        usort($worlds, fn (array $a, array $b): int => [$b['active'], $b['facts']['played'] ?? 0] <=> [$a['active'], $a['facts']['played'] ?? 0]);
        $archives = [];
        foreach ($host->files->in('') as $name => $one) {
            if (! $one['folder'] && preg_match('/\.(zip|tar\.gz|tgz)$/i', (string) $name)) {
                $archives[] = ['name' => (string) $name, 'size' => $one['size']];
            }
        }

        return new JsonResponse([
            'state' => $host->state(), 'version' => $version, 'active' => $active,
            'worlds' => $worlds,
            'can' => ['download' => $this->rights($request, $server)['download'] && Allowed::limit($server, 'download', true)] + $this->rights($request, $server),
            // Said on the page: the rights would allow it, the plan of this server does not.
            'download_closed' => $this->rights($request, $server)['download'] && ! Allowed::limit($server, 'download', true),
            'plugins' => $host->hasPlugins(),
            'trash' => self::trash($server),
            // How many days things can come back; 0 is until somebody deletes them.
            'keep' => ['days' => $days, 'trash' => self::trash($server) ? \Trash\Rules::days() : null],
            'map' => Rules::map(),
            'links' => Rules::links(),
            'archives' => $archives,
            'limits' => ['upload' => min($server->node->upload_size, $this->largest($server)) * 1024 * 1024, 'archive' => Rules::number('archive') * 1024 * 1024, 'chosen' => $this->largest($server) * 1024 * 1024],
            // How many worlds the plan of this server allows; 0 is as many as there are.
            'most' => (int) Allowed::limit($server, 'worlds', 0),
            'job' => Job::runningOn($server)?->shown(),
            'history' => $this->history($server),
            'stuck' => Job::query()->where('server_id', $server->id)->where('note', 'stuck')->latest('id')->get()->map(fn (Job $job): array => $job->stuck()),
            'kept' => Kept::query()->where('server_id', $server->id)->latest('id')->limit(100)->get()->map(fn (Kept $kept): array => $kept->shown($days)),
        ]);
    }

    /** Asked every few seconds while something is done. Nothing in it needs the node. */
    public function now(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return new JsonResponse(['job' => Job::runningOn($server)?->shown(), 'history' => $this->history($server)]);
    }

    public function sizes(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($request, $server): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            // While files move the count is already old when it is there. What got stuck can end a second time, so the time counts as well.
            if (Job::runningOn($server) !== null) {
                return Sizes::of($host->files, $world, $server);
            }
            $last = Job::query()->where('server_id', $server->id)->max('id').' '.Job::query()->where('server_id', $server->id)->max('finished_at');

            return Cache::remember("worldx:sizes:$server->uuid:".hash('sha256', "$world->folder/$last"), 300, fn (): array => Sizes::of($host->files, $world, $server));
        });
    }

    public function create(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change', self::POWER);
        $this->may($request, $server, 'switch');
        $input = $request->validate([
            'name' => ['required', 'string', $this->name()],
            'seed' => ['nullable', 'string', fn (string $field, mixed $value, Closure $fail) => Names::seed((string) $value) || $fail((string) trans('validation.regex', ['attribute' => $field]))],
            'type' => ['required', Rule::in(array_keys(self::KINDS))],
            'structures' => ['required', 'boolean'],
            'hardcore' => ['required', 'boolean'],
            'difficulty' => ['nullable', Rule::in(Level::DIFFICULTIES)],
            'mode' => ['nullable', Rule::in(Level::MODES)],
        ]);

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $this->free($host, $input['name']);

            return $this->begin($request, $server, 'create', $host->active(), ['stop', 'props', 'start', 'watch'], [
                'to' => $input['name'], 'before' => $host->active(),
                'props' => array_filter([
                    'level-name' => $input['name'], 'level-seed' => trim($input['seed'] ?? ''), 'level-type' => self::KINDS[$input['type']],
                    'generate-structures' => $input['structures'] ? 'true' : 'false', 'hardcore' => $input['hardcore'] ? 'true' : 'false',
                    'difficulty' => $input['difficulty'] ?? null, 'gamemode' => $input['mode'] ?? null,
                ], fn (?string $x): bool => $x !== null),
            ], $host, adds: true);
        });
    }

    public function switch(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'switch');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'newer' => ['boolean'], 'apart' => ['boolean'], 'copy' => ['nullable', 'string', $this->name()]]);
        if (isset($input['copy'])) {
            $this->may($request, $server, 'change');
        }

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            throw_if($world->folder === $host->active(), Refused::class, 'active');
            $facts = $this->facts($server, $host, $world) ?? throw new Refused('damaged');
            $all = [$world->folder => $facts];
            if (($now = World::find($host->files, $host->active())) !== null) {
                $all[$now->folder] = $this->facts($server, $host, $now);
            }
            // An older version cannot read what a newer one wrote, and what it cannot read it writes over.
            throw_if(Host::compare($facts, $this->running($host->version(), $all)) === 'newer' && ! ($input['newer'] ?? false), Refused::class, 'newer', $facts['version']);
            $fit = Fit::of($host->files, $world, Fit::software($server, $host->files));
            // The world as it is now stays as a world of its own, so that there is a way back.
            throw_if(($fit === 'carry' || $fit === 'keep') && ! isset($input['copy']), Refused::class, 'fit_copy');
            throw_if($fit === 'apart' && ! ($input['apart'] ?? false), Refused::class, 'apart');
            $data = ['to' => $world->folder, 'before' => $host->active(), 'props' => ['level-name' => $world->folder, 'hardcore' => $facts['hardcore'] ? 'true' : 'false'] + ($facts['seed'] === null ? [] : ['level-seed' => $facts['seed']])];
            if (isset($input['copy'])) {
                $this->free($host, $input['copy']);
                $data += ['copy' => $this->pairs($world, $input['copy']), 'total' => Sizes::of($host->files, $world, $server)['total']];
            }

            // Where the software rearranges the files itself, only a Nether and End left beside a world of the others are in its way.
            $arrange = $fit === 'carry' || ($fit === 'keep' && Fit::beside($host->files, $world)['stale'] !== []);
            $data += $arrange ? ['fit' => $fit] : [];
            $steps = ['stop', ...(isset($input['copy']) ? ['copy'] : []), ...($arrange ? ['arrange'] : []), 'props'];

            return $this->begin($request, $server, 'switch', $host->active(), $steps, $data, $host, adds: isset($input['copy']));
        });
    }

    public function rename(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'name' => ['required', 'string', $this->name()], 'stop' => ['boolean']]);

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            $this->free($host, $input['name']);
            $active = $world->folder === $host->active();
            $data = ['to' => $input['name'], 'phases' => [$this->pairs($world, $input['name'])], 'phase' => 0] + ($active ? ['props' => ['level-name' => $input['name']]] : []);

            return $this->begin($request, $server, 'rename', $world->folder, [...$this->stop($host, $active, $input), 'move', ...($active ? ['props'] : [])], $data, $host);
        });
    }

    public function copy(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'name' => ['required', 'string', $this->name()], 'stop' => ['boolean']]);

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            $this->free($host, $input['name']);
            $data = ['to' => $input['name'], 'copy' => $this->pairs($world, $input['name']), 'total' => Sizes::of($host->files, $world, $server)['total']];

            return $this->begin($request, $server, 'copy', $world->folder, [...$this->stop($host, $world->folder === $host->active(), $input), 'copy'], $data, $host, adds: true);
        });
    }

    public function pack(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'download');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'stop' => ['boolean']]);

        return $this->answer(function () use ($request, $server, $input): array {
            throw_unless(Allowed::limit($server, 'download', true), Refused::class, 'no_download');
            $host = new Host($server);
            $world = $this->world($request, $host, true);
            $data = ['folders' => $world->folders, 'total' => Sizes::of($host->files, $world, $server)['total']];

            return $this->begin($request, $server, 'pack', $world->folder, [...$this->stop($host, $this->isActive($host, $world), $input), 'pack'], $data, $host);
        });
    }

    public function packLink(Request $request, Server $server, NodeJwt $jwt, int $job): JsonResponse
    {
        $this->may($request, $server, 'download');

        return $this->answer(function () use ($request, $server, $jwt, $job): array {
            throw_unless(Allowed::limit($server, 'download', true), Refused::class, 'no_download');
            $pack = Job::query()->where('server_id', $server->id)->find($job);
            throw_unless($pack?->ready(), Refused::class, 'gone');
            $file = $pack->data['archive'];
            throw_if((new Files($server))->facts($file) === null, Refused::class, 'gone');
            $token = $this->token($jwt, $server, $request->user(), JwtScope::FileDownload, ['file_path' => $file]);
            Activity::event('server:file.download')->subject($server)->property('file', $file)->log();

            return ['url' => $server->node->getConnectionAddress().'/download/file?token='.$token];
        });
    }

    /** An address the browser sends the archive to. It goes straight to the node, as uploads of the panel do. */
    public function upload(Request $request, Server $server, NodeJwt $jwt): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->answer(function () use ($request, $server, $jwt): array {
            throw_if(Job::runningOn($server) !== null, Refused::class, 'busy');
            // Said before the archive travels, not after. The import asks again.
            $this->room($server);
            $folder = Names::FOLDER.'/in-'.bin2hex(random_bytes(8));
            (new Files($server))->folder($folder);
            Cache::put("worldx:upload:$server->uuid:$folder", $request->user()->id, 3600 * 6);
            // So that the hourly cleaning knows where to look when nothing comes of it.
            Cache::put('worldx:uploads', [$server->id => time()] + Cache::get('worldx:uploads', []), 86400 * 2);
            $token = $this->token($jwt, $server, $request->user(), JwtScope::FileUpload, []);

            return ['url' => $server->node->getConnectionAddress().'/upload/file?token='.$token, 'folder' => $folder];
        });
    }

    public function import(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate([
            'folder' => ['nullable', 'string', 'regex:~^\.worlds/in-[0-9a-f]{16}$~D'],
            'file' => ['required', 'string', 'max:255', 'regex:~^[^/\\\\\x00-\x1f]+\.(zip|tar\.gz|tgz)$~iuD'],
            'name' => ['required', 'string', $this->name()],
            'pick' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $folder = $input['folder'] ?? null;
            // An archive with several worlds waits for a choice; anybody who may change worlds can make it.
            $waiting = $folder !== null && Job::query()->where('server_id', $server->id)->where('note', 'choose')->get()->contains(fn (Job $job): bool => ($job->data['sent'] ?? null) === $folder);
            // Redis gives a number back as text.
            throw_if($folder !== null && ! $waiting && (int) Cache::get("worldx:upload:$server->uuid:$folder") !== $request->user()->id, Refused::class, 'gone');
            $from = ($folder === null ? '' : "$folder/").$input['file'];
            $facts = $host->files->facts($from);
            throw_if($facts['folder'] ?? true, Refused::class, 'lost', $input['file']);
            // Also for an archive that was not sent from this page: the plan says what may become a world.
            $most = (int) Allowed::limit($server, 'upload', 0);
            throw_if($most > 0 && ($facts['size'] ?? 0) > $most * 1024 * 1024, Refused::class, 'large', (string) $most);
            $this->free($host, $input['name']);

            return $this->begin($request, $server, 'import', $input['name'], ['read', 'unpack', 'place'], array_filter(['to' => $input['name'], 'from' => $from, 'sent' => $folder, 'pick' => $input['pick'] ?? null], fn (mixed $x): bool => $x !== null), $host, adds: true);
        });
    }

    /** A world from the address of an archive. The panel loads it and sends it on to the node; see Fetch. */
    public function link(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['url' => ['required', 'string', 'max:2000'], 'name' => ['required', 'string', $this->name()]]);

        return $this->answer(function () use ($request, $server, $input): array {
            throw_unless(Rules::links(), Refused::class, 'fetch_off');
            // What can be said without asking anybody is said at once.
            $address = Address::read($input['url']);
            $host = new Host($server);
            $this->free($host, $input['name']);
            $folder = Names::FOLDER.'/in-'.bin2hex(random_bytes(8));
            $data = ['to' => $input['name'], 'sent' => $folder, 'host' => $address->host, 'link' => Crypt::encryptString($address->url)];
            $said = $this->begin($request, $server, 'link', $input['name'], ['fetch', 'read', 'unpack', 'place'], $data, $host, adds: true);
            // So that the hourly cleaning knows where to look when nothing comes of it.
            Cache::put('worldx:uploads', [$server->id => time()] + Cache::get('worldx:uploads', []), 86400 * 2);
            // The host, never the whole address: it can hold a key.
            Activity::event('server:worlds.fetch')->subject($server)->property(['world' => $input['name'], 'host' => $address->host])->log();

            return $said;
        });
    }

    public function delete(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'delete');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'stop' => ['boolean']]);

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            throw_if($world->folder === $host->active(), Refused::class, 'active');
            $trash = self::trash($server);

            return $this->begin($request, $server, 'delete', $world->folder, [...$this->stop($host, false, $input), $trash ? 'bin' : 'move'],
                ['folders' => $world->folders] + ($trash ? [] : ['away' => $world->folders]), $host);
        });
    }

    public function reset(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'delete');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'part' => ['required', Rule::in(['nether', 'end', 'players'])], 'stop' => ['boolean']]);

        return $this->answer(function () use ($request, $server, $input): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            $away = $world->part($input['part'], $host->files);
            throw_if($away === [], Refused::class, 'nothing');

            return $this->begin($request, $server, 'reset', $world->folder, [...$this->stop($host, $world->folder === $host->active(), $input), 'move'], ['part' => $input['part'], 'folders' => $world->folders, 'away' => $away], $host);
        });
    }

    public function back(Request $request, Server $server, int $kept): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate(['stop' => ['boolean'], 'anyway' => ['boolean']]);

        return $this->answer(function () use ($request, $server, $kept, $input): array {
            $host = new Host($server);
            $row = Kept::query()->where('server_id', $server->id)->find($kept) ?? throw new Refused('gone');
            if ($row->kind === 'delete') {
                $this->free($host, $row->world);
            }
            if ($row->seal === null && $row->kind === 'settings') {
                // Cut off in the middle: only what was really put away can come back.
                $is = $host->files->are(array_column($row->items, 1));
                $row->items = array_values(array_filter($row->items, fn (array $item): bool => $is[$item[1]]));
                if ($row->items === []) {
                    $row->delete();
                    throw new Refused('gone');
                }
            }
            // A world that got another name in the meantime would get a second, half one beside it.
            // Settings are the exception: they may be the very file that is missing.
            throw_if($row->kind !== 'delete' && World::find($host->files, $row->world) === null && ($row->kind !== 'settings' || $host->files->facts($row->world) === null), Refused::class, 'gone');
            if ($row->seal !== null && ! ($input['anyway'] ?? false) && ($broken = Seal::broken($host->files, $row->items, $row->seal)) !== []) {
                throw_unless(Kept::query()->whereKey($row->id)->exists(), Refused::class, 'gone');
                throw new Refused('altered', implode(', ', array_slice($broken, 0, 3)).(count($broken) > 3 ? ' …' : ''));
            }
            $active = $host->active() === $row->world;
            $props = $active ? $row->props ?? ($row->kind === 'settings' ? $this->propsOf($host, $row) : []) : [];

            return $this->begin($request, $server, 'back', $row->world, [...$this->stop($host, $active, $input), 'move', ...($props === [] ? [] : ['props'])],
                ['part' => $row->part, 'of' => $row->kind, 'kept' => $row->id, 'kept_folder' => $row->folder, 'items' => $row->items] + ($props === [] ? [] : ['props' => $props]), $host,
                // A deleted world that comes back is one more again.
                adds: $row->kind === 'delete');
        });
    }

    public function forget(Request $request, Server $server, int $kept): JsonResponse
    {
        $this->may($request, $server, 'delete');

        return $this->answer(fn (): array => Alone::on($server, function () use ($server, $kept): array {
            $row = Kept::query()->where('server_id', $server->id)->find($kept) ?? throw new Refused('gone');
            throw_if(Job::query()->where('server_id', $server->id)->where('note', 'stuck')->where('data->kept', $kept)->exists(), Refused::class, 'held');
            $files = new Files($server);
            if ($files->facts($row->folder) !== null) {
                $files->remove($row->folder);
            }
            $row->delete();
            Activity::event('server:worlds.forget')->subject($server)->property(['world' => $row->world])->log();

            return ['done' => true];
        }));
    }

    /** Tries once more to put back what got stuck. */
    public function mend(Request $request, Server $server, int $job): JsonResponse
    {
        $this->may($request, $server, 'change');

        return $this->answer(fn (): array => Alone::on($server, function () use ($request, $server, $job): array {
            throw_if($server->isSuspended() || $server->transfer !== null || $server->status !== null, Refused::class, 'busy');
            $row = Job::query()->where('server_id', $server->id)->where('note', 'stuck')->find($job) ?? throw new Refused('gone');
            // Whether the server ran back then no longer matters.
            $row->forceFill([
                'status' => 'running', 'step' => 'mend', 'note' => null, 'detail' => null, 'finished_at' => null, 'cancel' => false, 'percent' => 0,
                'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'data' => ['was_running' => false] + $row->data,
            ])->save();
            Work::next($row, 0);

            return ['job' => $row->shown()];
        }));
    }

    /** Deletes what got stuck for good. */
    public function drop(Request $request, Server $server, int $job): JsonResponse
    {
        $this->may($request, $server, 'delete');

        return $this->answer(fn (): array => Alone::on($server, function () use ($server, $job): array {
            $row = Job::query()->where('server_id', $server->id)->where('note', 'stuck')->find($job) ?? throw new Refused('gone');
            $files = new Files($server);
            if ($files->facts($row->folder()) !== null) {
                $files->remove($row->folder());
            }
            $row->forceFill(['note' => 'dropped'])->save();
            Activity::event('server:worlds.forget')->subject($server)->property(['world' => $row->world])->log();

            return ['done' => true];
        }));
    }

    public function settings(Request $request, Server $server, SendsServerCommands $commands): JsonResponse
    {
        $this->may($request, $server, 'change');
        $input = $request->validate([
            'world' => ['required', 'string', 'max:255'],
            'difficulty' => ['nullable', Rule::in(Level::DIFFICULTIES)],
            'mode' => ['nullable', Rule::in(Level::MODES)],
            'hardcore' => ['nullable', 'boolean:strict'],
            'time' => ['nullable', 'integer:strict', 'between:0,23999'],
            'weather' => ['nullable', Rule::in(['clear', 'rain', 'thunder'])],
            'spawn' => ['nullable', 'array', 'list', 'size:3'],
            'spawn.0' => ['integer:strict', 'between:-29999984,29999984'],
            'spawn.1' => ['integer:strict', 'between:-2032,2031'],
            'spawn.2' => ['integer:strict', 'between:-29999984,29999984'],
            'rules' => ['nullable', 'array', 'max:200'],
        ]);
        foreach ($input['rules'] ?? [] as $name => $value) {
            abort_unless(Names::rule((string) $name) && (is_bool($value) || (is_int($value) && abs($value) <= 2_147_483_647)), 422);
        }
        $wishes = array_filter(array_diff_key($input, ['world' => 0]), fn (mixed $x): bool => $x !== null && $x !== []);

        return $this->answer(function () use ($request, $server, $commands, $wishes): array {
            throw_if($wishes === [], Refused::class, 'nothing');

            return Alone::on($server, function () use ($request, $server, $commands, $wishes): array {
                $host = new Host($server);
                $world = $this->world($request, $host);
                $active = $world->folder === $host->active();
                $state = $host->state();
                $level = $this->level($world, $host->files);
                // The server reads these at every start and would set them back.
                $props = ! $active ? [] : array_filter(['difficulty' => $wishes['difficulty'] ?? null, 'gamemode' => $wishes['mode'] ?? null, 'hardcore' => isset($wishes['hardcore']) ? ($wishes['hardcore'] ? 'true' : 'false') : null], fn (?string $x): bool => $x !== null);
                if ($state === 'offline') {
                    $this->write($request, $server, $host, $world, $level, $wishes, $props);
                } else {
                    // Files of a running server are its own: it would write over them.
                    throw_unless($active, Refused::class, 'stop_first');
                    throw_unless($state === 'running', Refused::class, 'starting');
                    throw_if(isset($wishes['hardcore']), Refused::class, 'stop_first');
                    $this->need($request, $server, ['control.console']);
                    foreach (Commands::for($wishes, $level->facts()['rules'], $world->layout === 'split') as $line) {
                        $commands->send($server, $line);
                    }
                    $commands->send($server, 'save-all');
                    $host->setProperties($props);
                }
                Activity::event('server:worlds.settings')->subject($server)->property(['world' => $world->folder, 'what' => implode(', ', [...array_keys(array_diff_key($wishes, ['rules' => 0])), ...array_keys($wishes['rules'] ?? [])])])->log();

                return ['by' => $state === 'offline' ? 'file' : 'console'];
            });
        });
    }

    /** What is known of a dimension for the map, and which regions could go. */
    public function map(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($request, $server): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            $dimension = $this->dimension($request, $world);
            $places = Place::of($server, $world->folder, $dimension)->select(['x', 'z', 'size', 'changed', 'chunks', 'unsure', 'longest'])->get();
            $now = [];
            foreach ($host->files->in($world->dimensions[$dimension].'/region') as $name => $one) {
                if (($place = Place::named((string) $name)) !== null) {
                    $now["$place[0].$place[1]"] = [$one['size'], $one['changed']];
                }
            }
            $fresh = $places->filter(fn (Place $place): bool => ($now["$place->x.$place->z"] ?? null) === [$place->size, $place->changed]);
            try {
                $safe = Trim::safe($host->files, $world, $dimension, $this->facts($server, $host, $world)['spawn'] ?? null);
                $refused = null;
            } catch (Refused $problem) {
                $safe = [];
                $refused = $problem->getMessage();
            }

            return [
                'files' => count($now), 'read' => $fresh->count(), 'seen' => $places->isNotEmpty(), 'most' => Rules::number('regions'),
                'refused' => $refused, 'limits' => Trim::LIMITS,
                'regions' => $fresh->map(fn (Place $place): array => [$place->x, $place->z, $place->size, $place->unsure > 0 ? -1 : $place->longest, isset($safe["$place->x.$place->z"])])->values(),
                'picture' => $places->isEmpty() || $dimension === 'nether' ? null : hash('xxh3', $places->toJson()),
            ];
        });
    }

    /** All read regions of a dimension as one picture, as large as fits. */
    public function picture(Request $request, Server $server): Response|JsonResponse
    {
        $this->may($request, $server, 'view');
        $input = $request->validate(['world' => ['required', 'string', 'max:255'], 'dimension' => ['required', 'string', 'max:120']]);
        $query = Place::of($server, $input['world'], $input['dimension']);
        $edge = (clone $query)->selectRaw('min(x) as left_x, max(x) as right_x, min(z) as top_z, max(z) as bottom_z')->toBase()->first();
        abort_if($edge?->left_x === null, 404);
        $wide = $edge->right_x - $edge->left_x + 1;
        $high = $edge->bottom_z - $edge->top_z + 1;
        // Every second, fourth … point, until it fits.
        for ($step = 1; $step < Region::SIDE && max($wide, $high) * intdiv(Region::SIDE, $step) > 2048; $step *= 2);
        $side = intdiv(Region::SIDE, $step);
        abort_if(max($wide, $high) * $side > 4096, 404);
        $rows = array_fill(0, $high * $side, str_repeat("\0", $wide * $side));
        foreach ($query->whereNotNull('picture')->select(['x', 'z', 'picture'])->cursor() as $place) {
            $raw = @gzuncompress((string) $place->picture, Region::SIDE ** 2);
            if ($raw === false || strlen($raw) !== Region::SIDE ** 2) {
                continue;
            }
            for ($z = 0; $z < $side; $z++) {
                $line = substr($raw, $z * $step * Region::SIDE, Region::SIDE);
                if ($step > 1) {
                    $thin = '';
                    for ($x = 0; $x < Region::SIDE; $x += $step) {
                        $thin .= $line[$x];
                    }
                    $line = $thin;
                }
                $row = ($place->z - $edge->top_z) * $side + $z;
                $rows[$row] = substr_replace($rows[$row], $line, ($place->x - $edge->left_x) * $side, $side);
            }
        }

        return new Response(Colours::png($rows), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function look(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'change');
        $request->validate(['world' => ['required', 'string', 'max:255'], 'dimension' => ['required', 'string', 'max:120']]);

        return $this->answer(function () use ($request, $server): array {
            throw_unless(Rules::map(), Refused::class, 'map_off');
            $host = new Host($server);
            $world = $this->world($request, $host);

            return $this->begin($request, $server, 'look', $world->folder, ['look'], ['part' => $this->dimension($request, $world)], $host);
        });
    }

    public function trim(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'delete');
        $input = $request->validate([
            'world' => ['required', 'string', 'max:255'], 'dimension' => ['required', 'string', 'max:120'], 'stop' => ['boolean'],
            'limit' => ['required', 'integer', Rule::in(Trim::LIMITS)], 'regions' => ['required', 'array', 'list'],
        ]);
        $wanted = [];
        foreach ($input['regions'] as $one) {
            abort_unless(is_array($one) && array_is_list($one) && count($one) === 2 && is_int($one[0]) && is_int($one[1]), 422);
            $wanted["$one[0].$one[1]"] = true;
        }

        return $this->answer(function () use ($request, $server, $input, $wanted): array {
            $host = new Host($server);
            $world = $this->world($request, $host);
            $dimension = $this->dimension($request, $world);
            $found = Trim::find($server, $world->folder, $dimension, (int) $input['limit'], Trim::safe($host->files, $world, $dimension, $this->facts($server, $host, $world)['spawn'] ?? null));
            // The person said yes to these on the map and not to something else.
            $regions = array_values(array_filter($found, fn (Place $place): bool => isset($wanted["$place->x.$place->z"])));
            throw_if(count($regions) !== count($wanted), Refused::class, 'changed');

            return $this->begin($request, $server, 'trim', $world->folder, [...$this->stop($host, $world->folder === $host->active(), $input), 'sift'], ['part' => $dimension, 'regions' => array_map(fn (Place $place): array => [$place->x, $place->z, $place->size, $place->changed], $regions)], $host);
        });
    }

    public function cancel(Request $request, Server $server): JsonResponse
    {
        $this->may($request, $server, 'view');

        return $this->answer(function () use ($request, $server): array {
            $job = Job::runningOn($server) ?? throw new Refused('over');
            $this->may($request, $server, ['switch' => 'switch', 'pack' => 'download', 'delete' => 'delete', 'reset' => 'delete', 'trim' => 'delete'][$job->kind] ?? 'change');
            throw_unless($job->cancellable(), Refused::class, 'late');
            // Only a wish: the step that is running now reads it before it does the next thing.
            Job::query()->whereKey($job->id)->update(['cancel' => true]);

            return ['cancelling' => true];
        });
    }

    /**
     * @param  list<string>  $steps
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function begin(Request $request, Server $server, string $kind, string $world, array $steps, array $data, Host $host, bool $adds = false): array
    {
        throw_if($server->isSuspended() || $server->transfer !== null || $server->status !== null, Refused::class, 'busy');
        throw_if(Backup::query()->where('server_id', $server->id)->whereNull('completed_at')->where('created_at', '>', now()->subHours(6))->exists(), Refused::class, 'backup');
        $running = $host->state() !== 'offline';
        if (in_array('stop', $steps, true)) {
            if ($running) {
                $this->need($request, $server, self::POWER);
                $steps = array_values(array_unique([...$steps, 'start', 'watch']));
            } elseif ($kind !== 'create') {
                $steps = array_values(array_diff($steps, ['start', 'watch']));
            }
        }

        return Alone::on($server, function () use ($request, $server, $kind, $world, $steps, $data, $running, $adds): array {
            // Inside the lock, where no other job runs: two at once cannot both take the last place.
            if ($adds) {
                $this->room($server);
            }
            $job = DB::transaction(function () use ($request, $server, $kind, $world, $steps, $data, $running): Job {
                // Two people pressing at the same time: the second one sees the job of the first.
                Server::query()->whereKey($server->id)->lockForUpdate()->first();
                throw_if(Job::runningOn($server) !== null, Refused::class, 'busy');
                // Somebody may have deleted it for good since it was looked at.
                throw_if(isset($data['kept']) && ! Kept::query()->whereKey($data['kept'])->exists(), Refused::class, 'gone');
                $job = Job::query()->create([
                    'server_id' => $server->id, 'user_id' => $request->user()->id, 'user_name' => $request->user()->username, 'kind' => $kind, 'world' => $world,
                    'status' => 'running', 'step' => $steps[0], 'steps' => $steps, 'data' => [],
                ]);
                // Where things go is named after the job, so it is only known now.
                $folder = $job->folder();
                if (isset($data['away'])) {
                    $data = ['phases' => [array_map(fn (string $path): array => [$path, "$folder/$path"], $data['away'])], 'phase' => 0] + $data;
                }
                if (isset($data['items'])) {
                    $there = new Files($server);
                    $now = array_values(array_filter($data['items'], fn (array $item): bool => $there->facts($item[0]) !== null));
                    $data = ['phases' => [array_map(fn (array $item): array => [$item[0], "$folder/$item[0]"], $now), array_map(fn (array $item): array => [$item[1], $item[0]], $data['items'])], 'phase' => 0] + $data;
                }
                $job->data = array_diff_key(array_filter($data, fn (mixed $x): bool => $x !== null), ['away' => 0, 'items' => 0]) + ['was_running' => $running];
                $job->save();

                return $job;
            });
            Work::next($job, 0);

            return ['job' => $job->shown()];
        });
    }

    /**
     * While the server is off its files can be changed: all or none of them. The new ones are written beside the old ones and only then change places.
     *
     * @param  array<string, mixed>  $wishes
     * @param  array<string, string>  $props
     */
    private function write(Request $request, Server $server, Host $host, World $world, Level $level, array $wishes, array $props): void
    {
        $changes = [];
        $level->change($wishes);
        foreach ($level->written() as $path => $bytes) {
            $changes["$world->folder/$path"] = $bytes;
        }
        // Where each dimension is a world of its own, difficulty and rules have to be told to all of them.
        $everywhere = array_intersect_key($wishes, ['difficulty' => 0, 'rules' => 0, 'hardcore' => 0]);
        foreach ($everywhere === [] ? [] : array_slice($world->folders, 1) as $folder) {
            if ($host->files->facts("$folder/level.dat") === null) {
                continue;
            }
            try {
                $beside = new Level(['level.dat' => $host->files->text("$folder/level.dat")]);
                $known = $beside->facts()['rules'];
                $beside->change(['rules' => array_intersect_key($everywhere['rules'] ?? [], $known)] + $everywhere);
            } catch (Damaged|Refused) {
                // It does not have what the main world has; it stays as it is.
                continue;
            }
            foreach ($beside->written() as $path => $bytes) {
                $changes["$folder/$path"] = $bytes;
            }
        }
        $apart = array_intersect_key($wishes, ['difficulty' => 0, 'rules' => 0, 'hardcore' => 0, 'mode' => 0]);
        foreach ($apart === [] ? [] : $world->others($host->files) as $raw) {
            try {
                $beside = new Level($raw);
                $beside->change(['rules' => array_intersect_key($apart['rules'] ?? [], $beside->facts()['rules'])] + $apart);
            } catch (Damaged|Refused) {
                continue;
            }
            foreach ($beside->written() as $path => $bytes) {
                if ($path !== 'level.dat') {
                    $changes["$world->folder/$path"] = $bytes;
                }
            }
        }
        $keep = Names::FOLDER.'/set-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3));
        $items = array_map(fn (string $path): array => [$path, "$keep/$path"], array_keys($changes));
        $swap = array_map(fn (string $path): array => [$path, "$keep/$path", "$keep/.new/$path"], array_keys($changes));
        $row = null;
        try {
            foreach ($swap as [$path, $old, $new]) {
                $host->files->folder(dirname($old));
                $host->files->folder(dirname($new));
                $host->files->write($new, $changes[$path]);
                // A full disk leaves half a file.
                throw_if($host->files->text($new) !== $changes[$path], Refused::class, 'disk');
            }
            // Written down first: should all of this end in the middle, the old files can be brought back on the page.
            $row = Kept::query()->create(['server_id' => $server->id, 'kind' => 'settings', 'world' => $world->folder, 'folder' => $keep, 'items' => $items, 'user_name' => $request->user()->username,
                'props' => array_map(fn (string $key): ?string => Properties::get($host->properties(), $key), array_combine(array_keys($props), array_keys($props)))]);
            throw_unless($host->off(), Refused::class, 'started');
            $host->files->swap($swap);
            if ($props !== []) {
                $host->setProperties($props);
            }
        } catch (Throwable $problem) {
            try {
                if ($row !== null) {
                    $host->files->unswap($items);
                }
                $row?->delete();
                if ($host->files->facts($keep) !== null) {
                    $host->files->remove($keep);
                }
                if ($host->files->facts(Names::FOLDER) !== null && $host->files->in(Names::FOLDER) === []) {
                    $host->files->remove(Names::FOLDER);
                }
            } catch (Throwable $worse) {
                // The entry stays, and with it the way back.
                report($worse);
            }
            throw $problem;
        }
        rescue(function () use ($host, $row, $items, $keep): void {
            $row->update(['seal' => Seal::of($host->files, $items)]);
            $host->files->remove("$keep/.new");
        });
    }

    /** server.properties has to say the same as the level.dat that comes back. @return array<string, string> */
    private function propsOf(Host $host, Kept $row): array
    {
        foreach ($row->items as [$path, $kept]) {
            if ($path === "$row->world/level.dat") {
                try {
                    $facts = (new Level(['level.dat' => $host->files->text($kept)]))->facts();
                } catch (Damaged) {
                    return [];
                }

                return array_filter(['difficulty' => $facts['difficulty'], 'gamemode' => $facts['mode'], 'hardcore' => $facts['hardcore'] ? 'true' : 'false'], fn (?string $x): bool => $x !== null);
            }
        }

        return [];
    }

    private function level(World $world, Files $files): Level
    {
        try {
            return new Level($world->read($files));
        } catch (Damaged) {
            throw new Refused('damaged');
        }
    }

    /** What level.dat says, read again only when it changed. @return array<string, mixed>|null */
    private function facts(Server $server, Host $host, World $world): ?array
    {
        $stamp = [$host->files->facts("$world->folder/level.dat")];
        if ($world->layout === 'new') {
            $stamp[] = $host->files->in("$world->folder/data/minecraft");
            $stamp[] = $host->files->in($world->folder.'/'.Level::PAPER.'data/minecraft');
            $stamp[] = $host->files->in($world->folder.'/'.Level::PAPER.'data/paper');
        }

        return Cache::remember("worldx:facts:$server->uuid:".hash('sha256', json_encode([$world->folder, $stamp])), 86400, fn (): array => [$world->facts($host->files)])[0];
    }

    /** @param array<string, array<string, mixed>|null> $facts @return array{version: string|null, data_version: int|null} */
    private function running(?string $version, array $facts): array
    {
        $same = $version === null ? null : array_find($facts, fn (?array $one): bool => $one !== null && $one['version'] === $version);

        return ['version' => $version, 'data_version' => $same['data_version'] ?? null];
    }

    private function world(Request $request, Host $host, bool $bedrock = false): World
    {
        $name = $request->input('world');
        abort_unless(is_string($name) && $name !== '' && strlen($name) <= 255, 422);
        $world = World::find($host->files, $name) ?? throw new Refused('gone');
        throw_if($world->layout === 'bedrock' && ! $bedrock, Refused::class, 'bedrock');

        return $world;
    }

    private function dimension(Request $request, World $world): string
    {
        $name = $request->input('dimension');
        abort_unless(is_string($name), 422);
        throw_unless(isset($world->dimensions[$name]), Refused::class, 'gone');

        return $name;
    }

    private function isActive(Host $host, World $world): bool
    {
        return in_array($world->folder, [$host->active(), 'worlds/'.$host->active()], true);
    }

    /**
     * The world in use always needs the server to be off. With plugins or mods every other one does, too: from outside nobody can tell which worlds they
     * hold open, and taking one away under them damages it. Without them the person decides.
     *
     * @return list<string>
     */
    private function stop(Host $host, bool $active, array $input): array
    {
        if ($active || ($input['stop'] ?? true)) {
            return ['stop'];
        }
        if (! $host->hasPlugins()) {
            return [];
        }
        throw_unless($host->off(), Refused::class, 'plugins');

        return ['stop'];
    }

    private function free(Host $host, string $name): void
    {
        $there = array_map(fn (string|int $one): string => strtolower((string) $one), array_keys($host->files->in('')));
        foreach (['', '_nether', '_the_end'] as $tail) {
            throw_if(in_array(strtolower($name.$tail), $there, true), Refused::class, 'exists', $name.$tail);
        }
    }

    /** @return list<array{0: string, 1: string}> */
    private function pairs(World $world, string $name): array
    {
        return array_map(fn (string $folder): array => [$folder, $name.substr($folder, strlen($world->folder))], $world->folders);
    }

    private function name(): Closure
    {
        return fn (string $field, mixed $value, Closure $fail) => (is_string($value) && Names::good($value)) || $fail((string) trans('validation.regex', ['attribute' => $field]));
    }

    /** Refuses when the plan of this server has no place for one more world. */
    private function room(Server $server): void
    {
        $most = (int) Allowed::limit($server, 'worlds', 0);
        throw_if($most > 0 && count(World::all(new Files($server))) >= $most, Refused::class, 'limit_worlds', (string) $most);
    }

    /** The largest archive in MB: the setting, or less when the plan says so. */
    private function largest(Server $server): int
    {
        return Rules::largest($server);
    }

    /** @return list<array<string, mixed>> */
    private function history(Server $server): array
    {
        return Job::query()->where('server_id', $server->id)->where('status', '!=', 'running')->latest('finished_at')->latest('id')->limit(20)->get()->map(fn (Job $job): array => $job->shown())->all();
    }

    private static function trash(Server $server): bool
    {
        return class_exists(\Trash\Bin::class) && class_exists(\Trash\Rules::class) && \Trash\Rules::covers($server);
    }

    /** @param array<string, string> $claims */
    private function token(NodeJwt $jwt, Server $server, User $user, JwtScope $scope, array $claims): string
    {
        return $jwt->issue($server->node, $scope, identifiedBy: $user->id.$server->uuid, expiresAt: CarbonImmutable::now()->addMinutes(15), user: $user, claims: $claims + ['server_uuid' => $server->uuid])->toString();
    }

    /** @return array<string, bool> */
    private function rights(Request $request, Server $server): array
    {
        $all = [];
        foreach (self::NEEDS as $what => $needs) {
            $all[$what] = $this->has($request, $server, ["ext.worlds.$what", ...$needs]);
        }

        return $all + ['power' => $this->has($request, $server, self::POWER), 'console' => $this->has($request, $server, ['control.console'])];
    }

    /** @param list<string> $keys */
    private function has(Request $request, Server $server, array $keys): bool
    {
        return array_all($keys, fn (string $key): bool => (bool) $request->user()->can($key, $server));
    }

    /** @param list<string> $more */
    private function may(Request $request, Server $server, string $what, array $more = []): void
    {
        $this->need($request, $server, ["ext.worlds.$what", ...self::NEEDS[$what], ...$more]);
    }

    /** @param list<string> $keys */
    private function need(Request $request, Server $server, array $keys): void
    {
        abort_unless($this->has($request, $server, $keys), 403);
    }

    /** @param Closure(): array<string, mixed> $do */
    private function answer(Closure $do): JsonResponse
    {
        try {
            return new JsonResponse($do());
        } catch (Refused $problem) {
            return new JsonResponse(['stop' => $problem->getMessage(), 'detail' => $problem->detail], $problem->getMessage() === 'gone' ? 404 : 409);
        } catch (DaemonConnectionException $problem) {
            report($problem);

            return new JsonResponse(['stop' => Files::full($problem) ? 'disk' : 'node', 'detail' => null], 409);
        }
    }
}
