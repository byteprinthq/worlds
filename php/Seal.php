<?php

declare(strict_types=1);

namespace Worlds;

/**
 * What was put away, written down in the database: names, sizes, times, and checksums of the few files that say what a world is. The folder .worlds can be
 * reached by SFTP, uploads and archives, so before something comes back it is held against this.
 */
final class Seal
{
    /** With more files only their number and size are written down. */
    private const int MOST = 20_000;

    /**
     * @param  list<array{0: string, 1: string}>  $items  where it was, where it lies now
     * @return array{files: int, bytes: int, list: array<string, array{0: int, 1: int}>|null, sums: array<string, string>}
     */
    public static function of(Files $files, array $items): array
    {
        $list = [];
        $sums = [];
        foreach (self::found($files, $items) as $path => [$size, $changed, $lies]) {
            $list[$path] = [$size, $changed];
            if (basename((string) $path) === 'level.dat' && count($sums) < 10 && $size < 4_000_000) {
                $sums[$path] = hash('sha256', $files->text($lies));
            }
        }

        return ['files' => count($list), 'bytes' => array_sum(array_column($list, 0)), 'list' => count($list) > self::MOST ? null : $list, 'sums' => $sums];
    }

    /**
     * What is not as it was put away: missing, new or changed files.
     *
     * @param  list<array{0: string, 1: string}>  $items
     * @param  array{files: int, bytes: int, list: array<string, array{0: int, 1: int}>|null, sums: array<string, string>}  $seal
     * @return list<string>
     */
    public static function broken(Files $files, array $items, array $seal): array
    {
        $now = self::found($files, $items);
        if ($seal['list'] === null) {
            return count($now) === $seal['files'] && array_sum(array_column($now, 0)) === $seal['bytes'] ? [] : [$items[0][0]];
        }
        $wrong = array_keys(array_diff_key($seal['list'], $now));
        foreach ($now as $path => [$size, $changed, $lies]) {
            $sum = $seal['sums'][$path] ?? null;
            if (($seal['list'][$path] ?? null) !== [$size, $changed] || ($sum !== null && $sum !== hash('sha256', $files->text($lies)))) {
                $wrong[] = $path;
            }
        }

        return array_map(strval(...), $wrong);
    }

    /** @param list<array{0: string, 1: string}> $items @return array<string, array{0: int, 1: int, 2: string}> by the place each file had */
    private static function found(Files $files, array $items): array
    {
        $all = [];
        foreach ($files->tree(array_column($items, 1)) as $at => $below) {
            foreach ($below as $rest => [$size, $changed]) {
                $all[$items[$at][0].$rest] = [$size, $changed, $items[$at][1].$rest];
            }
        }
        ksort($all);

        return $all;
    }
}
