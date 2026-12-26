<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * One thing that is done to the worlds of a server, running or over.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $user_name
 * @property string $kind create, switch, rename, copy, pack, import, link, delete, reset, trim, back or look
 * @property string $world
 * @property string $status running, done, failed or cancelled
 * @property string $step
 * @property list<string> $steps
 * @property int $percent
 * @property int $tick
 * @property array<string, mixed> $data
 * @property string|null $note
 * @property string|null $detail
 * @property bool $cancel somebody wants it stopped; a column of its own, so that a running step does not write over it
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 */
final class Job extends Model
{
    /** An archive to download waits this long. */
    public const int PACK_HOURS = 24;

    protected $table = 'worldx_jobs';

    protected $guarded = [];

    protected $attributes = ['percent' => 0, 'tick' => 0, 'cancel' => false, 'data' => '{}'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'data' => 'array', 'cancel' => 'boolean', 'finished_at' => 'datetime'];
    }

    public static function runningOn(Server $server): ?self
    {
        return self::query()->where('server_id', $server->id)->where('status', 'running')->first();
    }

    public function server(): ?Server
    {
        return Server::query()->find($this->server_id);
    }

    public function user(): ?User
    {
        return User::query()->find($this->user_id);
    }

    /** Where this job keeps files on the server. */
    public function folder(): string
    {
        return Names::FOLDER.'/'.$this->id;
    }

    /** Until files are moved or settings changed nothing has happened that would have to be undone. */
    public function cancellable(): bool
    {
        return in_array($this->step, ['fetch', 'read', 'unpack', 'stop', 'copy', 'pack', 'look'], true);
    }

    public function ready(): bool
    {
        return $this->kind === 'pack' && $this->status === 'done' && isset($this->data['archive']) && $this->finished_at?->addHours(self::PACK_HOURS)->isFuture();
    }

    /** @return array<string, mixed> work that could not be put back; its folder may hold the only copy of something */
    public function stuck(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'world' => $this->world, 'part' => $this->data['part'] ?? null, 'why' => $this->data['why'] ?? null, 'detail' => $this->data['why_detail'] ?? null,
            // Nothing was moved: only an unfinished copy has to go.
            'half' => ($this->data['copying'] ?? false) && ! ($this->data['moving'] ?? false) && ! isset($this->data['props_before']),
            'by' => $this->user_name, 'at' => $this->finished_at?->toAtomString()];
    }

    /** @return array<string, mixed> what the page shows */
    public function shown(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'world' => $this->world, 'status' => $this->status, 'step' => $this->step, 'steps' => $this->steps, 'percent' => $this->percent,
            'note' => $this->note, 'detail' => $this->detail, 'by' => $this->user_name, 'at' => $this->created_at?->toAtomString(), 'finished' => $this->finished_at?->toAtomString(),
            'cancel' => $this->status === 'running' && $this->cancellable(), 'cancelling' => $this->cancel,
            'part' => $this->data['part'] ?? null, 'of' => $this->data['of'] ?? null, 'to' => $this->data['to'] ?? null, 'before' => $this->data['before'] ?? null, 'count' => $this->data['count'] ?? null,
            // A download: how far it is, and whether it waits for another one.
            'got' => $this->data['got'] ?? null, 'size' => $this->data['size'] ?? null, 'waiting' => $this->data['waiting'] ?? false,
            // Several worlds in one archive: which, and where the archive lies.
            'choose' => $this->note === 'choose' ? ['worlds' => $this->data['choices'], 'folder' => $this->data['sent'] ?? null, 'file' => basename((string) $this->data['from'])] : null,
            'archive' => $this->ready() ? ['size' => $this->data['size'] ?? null, 'until' => $this->finished_at->addHours(self::PACK_HOURS)->toAtomString()] : null,
        ];
    }
}
