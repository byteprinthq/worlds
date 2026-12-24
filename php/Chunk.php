<?php

declare(strict_types=1);

namespace Worlds;

/** What one chunk tells: how long somebody was there, and what it looks like from above. Reads only the parts it needs, a full reading would take too long. */
final class Chunk
{
    /** Columns looked at along each side of a chunk: one of four blocks. */
    public const int SIDE = 4;

    private const array FIXED = [Nbt::BYTE => 1, Nbt::SHORT => 2, Nbt::INT => 4, Nbt::LONG => 8, Nbt::FLOAT => 4, Nbt::DOUBLE => 8];

    private const array ITEMS = [Nbt::BYTES => 1, Nbt::INTS => 4, Nbt::LONGS => 8];

    /**
     * Ticks somebody was near, or null when that is not written there. The words could also stand in a sign or a book, so the highest of all
     * numbers after them counts: it can only be too high, and then the chunk stays.
     */
    public static function inhabited(string $chunk): ?int
    {
        $most = null;
        $at = 0;
        while (($at = strpos($chunk, "\x04\x00\x0dInhabitedTime", $at)) !== false && $at + 24 <= strlen($chunk)) {
            $at += 16;
            $ticks = unpack('J', $chunk, $at)[1];
            $most = max($most ?? 0, $ticks < 0 ? PHP_INT_MAX : $ticks);
        }

        return $most;
    }

    /**
     * The upmost blocks, for chunks of 1.18 and later.
     *
     * @return list<array{0: string, 1: int}>|null name and height of SIDE by SIDE columns, row by row from north west
     */
    public static function above(string $chunk): ?array
    {
        $heights = self::heights($chunk);
        $low = self::int($chunk, 'yPos');
        $at = strpos($chunk, "\x09\x00\x08sections\x0a");
        if ($heights === null || $low === null || $at === false || strlen($chunk) < $at + 16) {
            return null;
        }
        $count = unpack('N', $chunk, $at + 12)[1];
        $at += 16;
        if ($count > 256) {
            return null;
        }
        $sections = [];
        for ($n = 0; $n < $count; $n++) {
            $y = $states = null;
            while (($type = ord($chunk[$at] ?? "\0")) !== 0) {
                $length = unpack('n', $chunk, $at + 1)[1];
                $name = substr($chunk, $at + 3, $length);
                $at += 3 + $length;
                if ($name === 'Y' && $type === Nbt::BYTE) {
                    $y = ord($chunk[$at]);
                    $y = $y > 127 ? $y - 256 : $y;
                } elseif ($name === 'block_states' && $type === Nbt::COMPOUND) {
                    $states = $at;
                }
                $at = self::skip($chunk, $type, $at);
            }
            $at++;
            if ($y !== null && $states !== null) {
                $sections[$y] = $states;
            }
        }
        $blocks = $known = [];
        $half = intdiv(16, self::SIDE) >> 1;
        for ($row = 0; $row < self::SIDE; $row++) {
            for ($column = 0; $column < self::SIDE; $column++) {
                $x = $column * 4 + $half;
                $z = $row * 4 + $half;
                $top = $heights[$z * 16 + $x] - 1 + $low * 16;
                $section = $top >> 4;
                if ($heights[$z * 16 + $x] === 0 || ! isset($sections[$section])) {
                    $blocks[] = ['', $top];

                    continue;
                }
                [$names, $data] = $known[$section] ??= self::states($chunk, $sections[$section]);
                $index = 0;
                if ($data !== null) {
                    $bits = max(4, strlen(decbin(count($names) - 1)));
                    $each = intdiv(64, $bits);
                    $place = (($top & 15) << 8) | ($z << 4) | $x;
                    $long = intdiv($place, $each);
                    if ($long < $data[1]) {
                        $index = (unpack('J', $chunk, $data[0] + $long * 8)[1] >> (($place % $each) * $bits)) & ((1 << $bits) - 1);
                    }
                }
                $blocks[] = [$names[$index] ?? '', $top];
            }
        }

        return $blocks;
    }

    /** @return list<int>|null */
    private static function heights(string $chunk): ?array
    {
        foreach (['MOTION_BLOCKING', 'WORLD_SURFACE'] as $name) {
            $key = "\x0c".pack('n', strlen($name)).$name;
            $at = strpos($chunk, $key);
            if ($at === false || strlen($chunk) < $at + strlen($key) + 4) {
                continue;
            }
            $at += strlen($key);
            $count = unpack('N', $chunk, $at)[1];
            for ($bits = 5; $bits < 13; $bits++) {
                $each = intdiv(64, $bits);
                if ((int) ceil(256 / $each) !== $count || strlen($chunk) < $at + 4 + $count * 8) {
                    continue;
                }
                $all = [];
                foreach (unpack("J$count", $chunk, $at + 4) as $long) {
                    for ($n = 0; $n < $each && count($all) < 256; $n++) {
                        $all[] = ($long >> ($n * $bits)) & ((1 << $bits) - 1);
                    }
                }

                return $all;
            }
        }

        return null;
    }

    private static function int(string $chunk, string $name): ?int
    {
        $key = "\x03".pack('n', strlen($name)).$name;
        $at = strpos($chunk, $key);
        if ($at === false || strlen($chunk) < $at + strlen($key) + 4) {
            return null;
        }
        $x = unpack('N', $chunk, $at + strlen($key))[1];

        return $x >= 0x80000000 ? $x - 0x100000000 : $x;
    }

    /** @return array{0: list<string>, 1: array{0: int, 1: int}|null} the names, and where the numbers lie and how many there are */
    private static function states(string $chunk, int $at): array
    {
        $names = [];
        $data = null;
        while (($type = ord($chunk[$at])) !== 0) {
            $length = unpack('n', $chunk, $at + 1)[1];
            $name = substr($chunk, $at + 3, $length);
            $at += 3 + $length;
            if ($name === 'data' && $type === Nbt::LONGS) {
                $data = [$at + 4, unpack('N', $chunk, $at)[1]];
            } elseif ($name === 'palette' && $type === Nbt::LIST && ord($chunk[$at]) === Nbt::COMPOUND) {
                $count = unpack('N', $chunk, $at + 1)[1];
                $here = $at + 5;
                for ($n = 0; $n < $count; $n++) {
                    $names[$n] = '';
                    while (($inner = ord($chunk[$here])) !== 0) {
                        $long = unpack('n', $chunk, $here + 1)[1];
                        $what = substr($chunk, $here + 3, $long);
                        $here += 3 + $long;
                        if ($what === 'Name' && $inner === Nbt::STRING) {
                            $names[$n] = substr($chunk, $here + 2, unpack('n', $chunk, $here)[1]);
                        }
                        $here = self::skip($chunk, $inner, $here);
                    }
                    $here++;
                }
            }
            $at = self::skip($chunk, $type, $at);
        }

        return [$names, $data];
    }

    /** Where the tag that starts here ends. */
    private static function skip(string $chunk, int $type, int $at, int $deep = 0): int
    {
        if (isset(self::FIXED[$type])) {
            return $at + self::FIXED[$type];
        }
        if ($deep > 40 || $at + 2 > strlen($chunk)) {
            throw new Damaged('A chunk is broken.');
        }
        if ($type === Nbt::STRING) {
            return $at + 2 + unpack('n', $chunk, $at)[1];
        }
        if (isset(self::ITEMS[$type])) {
            return $at + 4 + self::ITEMS[$type] * unpack('N', $chunk, $at)[1];
        }
        if ($type === Nbt::LIST) {
            $of = ord($chunk[$at]);
            $count = unpack('N', $chunk, $at + 1)[1];
            $at += 5;
            if ($of === 0) {
                return $at;
            }
            if (isset(self::FIXED[$of])) {
                return $at + $count * self::FIXED[$of];
            }
            while ($count-- > 0) {
                $at = self::skip($chunk, $of, $at, $deep + 1);
            }

            return $at;
        }
        if ($type !== Nbt::COMPOUND) {
            throw new Damaged('A chunk is broken.');
        }
        while (($next = ord($chunk[$at] ?? throw new Damaged('A chunk is broken.'))) !== 0) {
            $at = self::skip($chunk, $next, $at + 3 + unpack('n', $chunk, $at + 1)[1], $deep + 1);
        }

        return $at + 1;
    }
}
