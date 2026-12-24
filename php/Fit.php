<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\Server;

/**
 * Whether the software of a server reads a world as it is arranged. Since Minecraft 26.1 Paper keeps the settings, rules and weather
 * inside each dimension, the others once for the world (https://docs.papermc.io/paper/migration/). Paper reads the others' way and
 * rearranges the files; the others do not read Paper's way and stop. Before that, Paper kept the Nether and End beside the world.
 *
 * The extension Versions has the same rule in its World.php. Neither needs the other: change both.
 */
final class Fit
{
    public const array SHARED = ['game_rules', 'scheduled_events', 'wandering_trader', 'weather', 'world_gen_settings'];

    public const string INSIDE = 'dimensions/minecraft/overworld/data/minecraft';

    public const string OUTSIDE = 'data/minecraft';

    /**
     * What the server ran last: 'paper' (Paper, Purpur, Folia), 'plain' (Vanilla, Fabric, Quilt, Forge, NeoForge), or null where
     * it cannot be told, and so also when the server file is newer than that start.
     */
    public static function software(Server $server, Files $files): ?string
    {
        $log = $files->facts('logs/latest.log');
        if ($log === null || $log['size'] === 0) {
            return null;
        }
        $jar = $server->variables->firstWhere('env_variable', 'SERVER_JARFILE');
        $jar = (string) ($jar->server_value ?? $jar->default_value ?? 'server.jar');
        $jar = $jar === '' ? 'server.jar' : $jar;
        $since = $files->facts($jar)['changed'] ?? 0;
        if ($since > $log['changed']) {
            return null;
        }

        // The head of a log says it, and only grows. Two long logs look the same by their size, so the file they were started from counts too.
        return Cache::remember("worldx:software:$server->uuid:".hash('sha256', "$jar|$since|".min($log['size'], 131_072)), 3600, fn (): array => [self::named($files->head('logs/latest.log', 131_072))])[0];
    }

    public static function named(string $log): ?string
    {
        return match (true) {
            preg_match('/This server is running (Paper|Purpur|Folia) version/', $log) === 1 => 'paper',
            // Another of that family, or a mix of both worlds: nobody can say.
            str_contains($log, 'This server is running ') => null,
            preg_match('/Loading Minecraft \S+ with (Fabric|Quilt) Loader|ModLauncher running/', $log) === 1,
            str_contains($log, 'Starting minecraft server version') => 'plain',
            default => null,
        };
    }

    /** @return 'paper'|'plain'|null how the files of a world since 26.1 are arranged; null: an older world, or none that can be read */
    public static function layout(Files $files, World $world): ?string
    {
        return match (true) {
            $world->layout !== 'new' => null,
            isset($files->in("$world->folder/".self::INSIDE)['world_gen_settings.dat']) => 'paper',
            isset($files->in("$world->folder/".self::OUTSIDE)['world_gen_settings.dat']) => 'plain',
            default => null,
        };
    }

    /**
     * carry: a copy is kept and the files are arranged. keep: the software arranges them itself, so a copy is kept first. apart: the
     * Nether and End are not found. unknown: the software cannot be told, and it matters. Null: it fits.
     *
     * @return 'carry'|'keep'|'apart'|'unknown'|null
     */
    public static function of(Files $files, World $world, ?string $software): ?string
    {
        if ($world->layout === 'split') {
            return $software === 'plain' ? 'apart' : null;
        }
        $layout = self::layout($files, $world);

        return match (true) {
            $layout === null => null,
            $software === null => 'unknown',
            $software === 'plain' && $layout === 'paper' => 'carry',
            $software === 'paper' && $layout === 'plain' => 'keep',
            default => null,
        };
    }
}
