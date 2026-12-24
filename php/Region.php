<?php

declare(strict_types=1);

namespace Worlds;

use Throwable;

/** One region file: 32 by 32 chunks. */
final class Region
{
    /** Points along one side of its picture. */
    public const int SIDE = 32 * Chunk::SIDE;

    public const int NONE = 0xFFFFFFFE;

    public const int UNSURE = 0xFFFFFFFF;

    private const int LARGEST_CHUNK = 16_000_000;

    /**
     * @return array{chunks: int, unsure: int, longest: int, times: string, picture: string|null} longest: most ticks somebody was in one chunk;
     *                                                                                             times: 1024 numbers; picture: SIDE rows of SIDE bytes
     */
    public static function look(string $path, bool $picture = true): array
    {
        $file = fopen($path, 'rb');
        $size = filesize($path);
        $head = $size >= 8192 ? fread($file, 4096) : '';
        $chunks = $unsure = $longest = 0;
        $times = [];
        $blocks = [];
        for ($n = 0; $n < 1024; $n++) {
            $place = $head === '' ? 0 : unpack('N', $head, $n * 4)[1];
            if ($place === 0) {
                $times[] = self::NONE;

                continue;
            }
            $chunks++;
            $ticks = null;
            try {
                $chunk = self::chunk($file, ($place >> 8) * 4096, $size);
                $ticks = $chunk === null ? null : Chunk::inhabited($chunk);
                if ($picture && $chunk !== null && ($above = Chunk::above($chunk)) !== null) {
                    $blocks[$n] = $above;
                }
            } catch (Throwable) {
                // Broken, half written or packed in a way we do not read: nothing is claimed about it.
            }
            $unsure += $ticks === null ? 1 : 0;
            $longest = max($longest, $ticks ?? 0);
            $times[] = $ticks === null ? self::UNSURE : min($ticks, self::NONE - 1);
        }
        fclose($file);
        // A file that is too short for its own head is damaged, not empty.
        if ($head === '' && $size > 0) {
            $unsure = max(1, $unsure);
        }

        return ['chunks' => $chunks, 'unsure' => $unsure, 'longest' => $longest, 'times' => pack('N*', ...$times), 'picture' => $blocks === [] ? null : self::paint($blocks)];
    }

    /** @param resource $file */
    private static function chunk($file, int $at, int $size): ?string
    {
        if ($at < 8192 || $at + 5 > $size) {
            return null;
        }
        fseek($file, $at);
        ['length' => $length, 'way' => $way] = unpack('Nlength/Cway', fread($file, 5));
        // 1 gzip, 2 zlib, 3 as it is. 4 is LZ4, and 128 on top means a file of its own.
        if ($length < 2 || $length > self::LARGEST_CHUNK || $at + 4 + $length > $size || $way < 1 || $way > 3) {
            return null;
        }

        return Nbt::open(fread($file, $length - 1), self::LARGEST_CHUNK);
    }

    /** @param array<int, list<array{0: string, 1: int}>> $chunks */
    private static function paint(array $chunks): string
    {
        $heights = $names = [];
        foreach ($chunks as $n => $blocks) {
            $x = ($n % 32) * Chunk::SIDE;
            $z = intdiv($n, 32) * Chunk::SIDE;
            foreach ($blocks as $m => [$name, $height]) {
                $point = ($z + intdiv($m, Chunk::SIDE)) * self::SIDE + $x + $m % Chunk::SIDE;
                $heights[$point] = $height;
                $names[$point] = $name;
            }
        }
        $picture = str_repeat("\0", self::SIDE * self::SIDE);
        foreach ($names as $point => $name) {
            // Light comes from the north west: what is higher than its neighbour there is lighter.
            $up = $heights[$point] <=> ($heights[$point - self::SIDE] ?? $heights[$point]);
            $picture[$point] = chr(Colours::of($name, $up + 1));
        }

        return $picture;
    }
}
