<?php

declare(strict_types=1);

namespace Worlds;

/** Names of worlds and what may be sent to the console. */
final class Names
{
    /** Where this extension keeps things on a server. */
    public const string FOLDER = '.worlds';

    /** Folders of a server that are never a world. */
    private const array TAKEN = ['plugins', 'mods', 'config', 'logs', 'libraries', 'versions', 'cache', 'crash-reports', 'worlds', 'dimensions', 'datapacks', 'resourcepacks', 'bundler', 'debug', 'defaultconfigs', 'kubejs', 'scripts', 'world-containers'];

    /** A name a new world can have. Simple letters only: it becomes a folder, and server.properties reads others wrongly. */
    public static function good(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_](?:[A-Za-z0-9_ -]{0,46}[A-Za-z0-9_])?$/D', $name) === 1
            && ! in_array(strtolower($name), self::TAKEN, true)
            && ! preg_match('/_(nether|the_end)$/i', $name);
    }

    public static function maybeWorld(string $folder): bool
    {
        return $folder !== '' && $folder[0] !== '.' && ! in_array(strtolower($folder), self::TAKEN, true);
    }

    /** A game rule as the game names it: doDaylightCycle, or minecraft:advance_time. */
    public static function rule(string $name): bool
    {
        return preg_match('/^(?:[a-z0-9_.-]{1,40}:)?[A-Za-z0-9_.\/-]{1,64}$/D', $name) === 1;
    }

    /** A seed is a number or any short text. No line breaks: it goes into server.properties. */
    public static function seed(string $seed): bool
    {
        return preg_match('/^[^\x00-\x1f\x7f]{0,100}$/Du', $seed) === 1;
    }
}
