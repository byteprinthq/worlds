<?php

declare(strict_types=1);

namespace Worlds;

/** A colour for a block, seen from above. Our own simple choice by the words in its name, not the colours of the game. */
final class Colours
{
    /** Words in the name, first match counts. */
    private const array WORDS = [
        ['lava|fire|magma|shroomlight|glowstone', 226, 112, 44],
        ['water|kelp|seagrass|bubble_column|coral', 58, 104, 170],
        ['snow|quartz|white_|calcite|diorite|iron_block|bone', 226, 231, 232],
        ['ice', 156, 192, 226],
        ['leaves|vine|azalea', 66, 104, 52],
        ['cherry|pink_', 214, 148, 172],
        ['mycelium|purple_|amethyst|chorus|purpur|obsidian', 104, 84, 124],
        ['podzol|spruce|dark_oak|brown_|soul|mud', 96, 74, 54],
        ['grass|moss|fern|lily|cactus|sugar_cane|bamboo|melon|lime_|green_|wheat|carrots|potatoes', 108, 150, 76],
        ['crimson|nether|red_|mangrove|brick', 134, 62, 54],
        ['warped|cyan_|prismarine|oxidized', 58, 134, 130],
        ['sand|end_stone|birch|hay|yellow_|gold', 216, 202, 148],
        ['terracotta|orange_|acacia|copper', 170, 102, 66],
        ['blue_|lapis', 66, 82, 150],
        ['dirt|farmland|path|_log|_planks|oak|jungle|rooted', 136, 104, 72],
        ['basalt|deepslate|blackstone|black_|coal|bedrock|sculk', 66, 66, 72],
        ['clay|light_gray|andesite|cobble|stone|gravel|gray_|tuff|concrete|glass|ore', 128, 130, 132],
    ];

    private const int OTHER = 18;

    /** @var array<string, int> */
    private static array $known = [];

    /** 0: nothing there. Three neighbouring numbers are one colour in the shade, as it is and in the light. */
    public static function of(string $block, int $shade): int
    {
        if ($block === '' || str_ends_with($block, ':air') || str_ends_with($block, '_air')) {
            return 0;
        }

        return ((self::$known[$block] ??= self::find($block)) - 1) * 3 + 1 + $shade;
    }

    private static function find(string $block): int
    {
        $name = substr($block, (int) strpos($block, ':') + 1);
        foreach (self::WORDS as $n => [$words]) {
            if (preg_match("/$words/", $name)) {
                return $n + 1;
            }
        }

        return self::OTHER;
    }

    /** @return string three bytes for each number */
    public static function table(): string
    {
        $all = "\0\0\0";
        foreach ([...self::WORDS, ['', 150, 142, 132]] as [, $r, $g, $b]) {
            foreach ([0.82, 1.0, 1.12] as $light) {
                $all .= chr((int) min(255, $r * $light)).chr((int) min(255, $g * $light)).chr((int) min(255, $b * $light));
            }
        }

        return $all;
    }

    /** A picture with a table of colours; number 0 is not painted. @param list<string> $rows one byte for each point */
    public static function png(array $rows): string
    {
        $part = fn (string $name, string $data): string => pack('N', strlen($data)).$name.$data.pack('N', crc32($name.$data));

        return "\x89PNG\r\n\x1a\n".$part('IHDR', pack('NN', strlen($rows[0] ?? ''), count($rows))."\x08\x03\0\0\0")
            .$part('PLTE', self::table()).$part('tRNS', "\0").$part('IDAT', gzcompress("\0".implode("\0", $rows), 6)).$part('IEND', '');
    }
}
