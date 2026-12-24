<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Database\Eloquent\Model;

/**
 * Files that can be brought back.
 *
 * @property int $id
 * @property int $server_id
 * @property string $kind delete, reset, trim, settings or back
 * @property string $world
 * @property string|null $part
 * @property string $folder
 * @property list<array{0: string, 1: string}> $items where it was, where it lies now
 * @property array<string, mixed>|null $seal what was put away, see Seal
 * @property array<string, string|null>|null $props what server.properties said before
 * @property string $user_name
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Kept extends Model
{
    public const null UPDATED_AT = null;

    protected $table = 'worldx_kept';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['items' => 'array', 'seal' => 'array', 'props' => 'array', 'created_at' => 'datetime'];
    }

    /** A region has up to three files. People count regions. */
    private function count(): int
    {
        return $this->kind === 'trim' ? count(array_unique(array_map(fn (array $one): string => basename($one[0]), $this->items))) : count($this->items);
    }

    /** @return array<string, mixed> */
    public function shown(int $days): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'world' => $this->world, 'part' => $this->part, 'count' => $this->count(), 'by' => $this->user_name,
            'at' => $this->created_at->toAtomString(), 'until' => $days > 0 ? $this->created_at->addDays($days)->toAtomString() : null,
        ];
    }
}
