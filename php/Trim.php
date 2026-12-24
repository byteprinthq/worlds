<?php

declare(strict_types=1);

namespace Worlds;

use Pterodactyl\Models\Server;

/**
 * Regions nobody needs. The game counts for each chunk how long somebody was near it, and that number decides, not the date of the file.
 * Everything there is a doubt about stays: chunks that could not be read, the regions around the spawn, and chunks that are kept loaded.
 */
final class Trim
{
    /** Longest stays that can be chosen, in ticks: nobody at all, one minute, five minutes. */
    public const array LIMITS = [0, 1200, 6000];

    /**
     * @param  list<int>|null  $spawn
     * @return array<string, array{0: int, 1: int}> regions that always stay
     */
    public static function safe(Files $files, World $world, string $dimension, ?array $spawn): array
    {
        [$x, $z] = $dimension === 'overworld' && $spawn !== null ? [$spawn[0] >> 9, $spawn[2] >> 9] : [0, 0];
        $safe = [];
        foreach ([-1, 0, 1] as $right) {
            foreach ([-1, 0, 1] as $down) {
                $safe[($x + $right).'.'.($z + $down)] = [$x + $right, $z + $down];
            }
        }
        $folder = $world->dimensions[$dimension];
        foreach (['data/chunks.dat', 'data/chunk_tickets.dat', 'data/minecraft/chunk_tickets.dat'] as $path) {
            if ($files->facts("$folder/$path") !== null) {
                foreach (self::tickets($files->text("$folder/$path")) as [$x, $z]) {
                    $safe[($x >> 5).'.'.($z >> 5)] = [$x >> 5, $z >> 5];
                }
            }
        }

        return $safe;
    }

    /**
     * Chunks that are kept loaded: farms run there without anybody near. When the file holds something we do not know, nothing is deleted at all.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function tickets(string $file): array
    {
        try {
            $data = Nbt::get(Nbt::read($file), 'data');
        } catch (Damaged) {
            throw new Refused('tickets');
        }
        if ($data === null || $data[0] !== Nbt::COMPOUND) {
            throw new Refused('tickets');
        }
        $all = [];
        foreach ($data[1] as $name => $tag) {
            $places = match (true) {
                $name === 'Forced' => Nbt::longs($tag),
                $tag[0] === Nbt::LIST && $tag[1][1] === [] => [],
                $name === 'tickets' && $tag[0] === Nbt::LIST && $tag[1][0] === Nbt::COMPOUND => array_map(fn (array $ticket): mixed => isset($ticket['chunk_pos']) ? ($ticket['chunk_pos'][0] === Nbt::LONG ? $ticket['chunk_pos'][1] : Nbt::ints($ticket['chunk_pos'])) : null, $tag[1][1]),
                default => null,
            };
            foreach ($places ?? [null] as $place) {
                $all[] = match (true) {
                    is_int($place) => [self::low($place), self::low($place >> 32)],
                    is_array($place) && count($place) === 2 => $place,
                    default => throw new Refused('tickets'),
                };
            }
        }

        return $all;
    }

    private static function low(int $x): int
    {
        $x &= 0xFFFFFFFF;

        return $x >= 0x80000000 ? $x - 0x100000000 : $x;
    }

    /** @param array<string, mixed> $safe @return list<Place> */
    public static function find(Server $server, string $world, string $dimension, int $limit, array $safe): array
    {
        return Place::of($server, $world, $dimension)->select(['id', 'x', 'z', 'size', 'changed', 'chunks', 'unsure', 'longest'])
            ->where('unsure', 0)->where('longest', '<=', $limit)->orderBy('x')->orderBy('z')->get()
            ->filter(fn (Place $place): bool => ! isset($safe["$place->x.$place->z"]))->values()->all();
    }
}
