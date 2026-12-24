<?php

declare(strict_types=1);

namespace Worlds;

use Node\Program;
use Throwable;

/** How large a world is, and where it is large. */
final class Sizes
{
    /** A region file nobody wrote to for so many days is called old. */
    public const int OLD_DAYS = 182;

    /** Folders asked for at most. A world with more of them gets "at least". */
    private const int WALK = 200;

    private const array KINDS = ['region', 'entities', 'poi'];

    /** @return array{total: int, whole: bool, dimensions: array<string, array{size: int, regions: int, old: int, old_size: int}>, players: int} */
    public static function of(Files $files, World $world, ?object $server = null): array
    {
        $dimensions = [];
        $known = 0;
        $seen = [];
        foreach ($world->dimensions as $name => $folder) {
            $facts = ['size' => 0, 'regions' => 0, 'old' => 0, 'old_size' => 0];
            foreach ($world->layout === 'bedrock' ? [] : self::KINDS as $kind) {
                $seen["$folder/$kind"] = true;
                foreach ($files->in("$folder/$kind") as $file => $one) {
                    $facts['size'] += $one['size'];
                    if ($kind === 'region' && Place::named((string) $file) !== null) {
                        $facts['regions']++;
                        if ($one['changed'] < time() - self::OLD_DAYS * 86400) {
                            $facts['old']++;
                            $facts['old_size'] += $one['size'];
                        }
                    }
                }
            }
            $known += $facts['size'];
            $dimensions[$name] = $facts;
        }
        $players = 0;
        if (($total = self::asked($server, $world)) !== null) {
            $whole = true;
        } else {
            [$rest, $whole] = self::walk($files, $world->folders, $seen);
            $total = $known + $rest;
        }
        foreach ($world->part('players', $files) as $folder) {
            foreach ([$folder, "$folder/data"] as $one) {
                $players += count(array_filter(array_keys($files->in($one)), fn (string|int $name): bool => preg_match('/^[0-9a-f-]{36}\.dat$/', (string) $name) === 1));
            }
        }

        return ['total' => $total, 'whole' => $whole, 'dimensions' => $dimensions, 'players' => $players];
    }

    /** The extension Node counts a folder in one go, when it is there. */
    private static function asked(?object $server, World $world): ?int
    {
        if ($server === null || ! class_exists(Program::class)) {
            return null;
        }
        try {
            $program = Program::of($server);
            if ($program->whyNot('sizes')) {
                return null;
            }
            $total = 0;
            foreach ($world->folders as $folder) {
                $found = $program->sizes($folder, seconds: 10);
                if ($found['early']) {
                    return null;
                }
                $total += $found['size'];
            }

            return $total;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<string> $todo @param array<string, true> $seen @return array{0: int, 1: bool} */
    private static function walk(Files $files, array $todo, array $seen): array
    {
        $size = $asked = 0;
        while ($todo !== [] && $asked < self::WALK) {
            $folder = array_shift($todo);
            $asked++;
            foreach ($files->in($folder) as $name => $one) {
                if (! $one['folder']) {
                    $size += $one['size'];
                } elseif (! isset($seen["$folder/$name"])) {
                    $todo[] = "$folder/$name";
                }
            }
        }

        return [$size, $todo === []];
    }
}
