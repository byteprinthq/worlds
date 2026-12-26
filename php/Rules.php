<?php

declare(strict_types=1);

namespace Worlds;

use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettingDefinition as Setting;

/** What the owner of the panel decided. */
final class Rules
{
    private const array DEFAULTS = ['archive' => 2048, 'unpacked' => 10240, 'days' => 14, 'map' => true, 'regions' => 2000, 'links' => true];

    /** @return list<Setting> */
    public static function form(): array
    {
        $make = fn (string $key, array $rules): Setting => Setting::make($key, $key, self::DEFAULTS[$key], $rules)->label((string) trans("ext-worlds::settings.$key"))->help((string) trans("ext-worlds::settings.{$key}_help"));

        return [
            $make('archive', ['integer', 'between:1,100000'])->field('number'),
            $make('unpacked', ['integer', 'between:1,1000000'])->field('number'),
            $make('days', ['integer', 'between:0,3650'])->field('number'),
            $make('map', ['boolean'])->field('toggle'),
            $make('regions', ['integer', 'between:1,20000'])->field('number'),
            $make('links', ['boolean'])->field('toggle'),
        ];
    }

    public static function number(string $key): int
    {
        return (int) (Extensions::settings('worlds')->get($key, self::DEFAULTS[$key]) ?? self::DEFAULTS[$key]);
    }

    /** The largest archive in MB for this server: the setting, or less when the plan says so. */
    public static function largest(Server $server): int
    {
        $plan = (int) Allowed::limit($server, 'upload', 0);

        return $plan > 0 ? min($plan, self::number('archive')) : self::number('archive');
    }

    /** Whether worlds may be fetched from a link. */
    public static function links(): bool
    {
        return (bool) (Extensions::settings('worlds')->get('links', true) ?? true);
    }

    public static function map(): bool
    {
        return (bool) (Extensions::settings('worlds')->get('map', true) ?? true);
    }
}
