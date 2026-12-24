<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Pterodactyl\Models\Server;

/**
 * What was read out of one region file.
 *
 * @property string $world
 * @property string $dimension
 * @property int $x
 * @property int $z
 * @property int $size
 * @property int $changed
 * @property int $chunks
 * @property int $unsure
 * @property int $longest
 * @property string|null $picture
 */
final class Place extends Model
{
    public $timestamps = false;

    protected $table = 'worldx_regions';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['x' => 'integer', 'z' => 'integer', 'size' => 'integer', 'changed' => 'integer', 'chunks' => 'integer', 'unsure' => 'integer', 'longest' => 'integer'];
    }

    /** @return Builder<self> */
    public static function of(Server $server, string $world, ?string $dimension = null): Builder
    {
        return self::query()->where('server_id', $server->id)->where('world', $world)->when($dimension !== null, fn (Builder $query) => $query->where('dimension', $dimension));
    }

    /** @return array{0: int, 1: int}|null */
    public static function named(string $file): ?array
    {
        return preg_match('/^r\.(-?\d{1,6})\.(-?\d{1,6})\.mca$/D', $file, $part) ? [(int) $part[1], (int) $part[2]] : null;
    }
}
