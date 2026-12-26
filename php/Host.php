<?php

declare(strict_types=1);

namespace Worlds;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Throwable;

/** The server the worlds are on: whether it runs, which world it uses and which version it is. */
final class Host
{
    public const string PROPERTIES = 'server.properties';

    public readonly Files $files;

    private ?string $properties = null;

    public function __construct(public readonly Server $server)
    {
        $this->files = new Files($server);
    }

    public function state(): string
    {
        return (string) (json_decode((string) json_encode(Daemon::server($this->server)->details()), true)['state'] ?? 'offline');
    }

    /** Bytes the server uses on its node. */
    public function used(): int
    {
        return (int) (json_decode((string) json_encode(Daemon::server($this->server)->details()), true)['utilization']['disk_bytes'] ?? 0);
    }

    public function off(): bool
    {
        return $this->state() === 'offline';
    }

    public function properties(): string
    {
        return $this->properties ??= $this->files->facts(self::PROPERTIES) === null ? '' : $this->files->text(self::PROPERTIES);
    }

    /** @param array<string, string|null> $values */
    public function setProperties(array $values): void
    {
        $before = $this->properties();
        $after = Properties::set($before, $values);
        if ($after === $before) {
            return;
        }
        try {
            $this->files->write(self::PROPERTIES, $after);
            // A disk that got full while writing leaves half a file.
            throw_if($this->files->text(self::PROPERTIES) !== $after, Refused::class, 'disk');
        } catch (Throwable $problem) {
            rescue(fn () => $this->files->write(self::PROPERTIES, $before));
            throw $problem;
        }
        $this->properties = $after;
    }

    /** The folder of the world the server uses, whether it is there already or not. */
    public function active(): string
    {
        $name = Properties::get($this->properties(), 'level-name');

        return $name === null || $name === '' ? 'world' : $name;
    }

    /** The version of its last start. While the server begins a new log, what the one before said still holds. */
    public function version(): ?string
    {
        $version = $this->logged();
        $key = 'worldx:ran:'.$this->server->uuid;
        if ($version === null) {
            return Cache::get($key);
        }
        Cache::put($key, $version, 86400 * 90);

        return $version;
    }

    /** Out of the first lines of its log. */
    private function logged(): ?string
    {
        $log = $this->files->facts('logs/latest.log');
        if ($log === null || $log['size'] === 0) {
            return null;
        }
        // A log only grows, so its beginning is read once for each start. An early look may have been too early.
        $key = 'worldx:version:'.$this->server->uuid;
        $kept = Cache::get($key);
        if (is_array($kept) && $kept['size'] <= $log['size'] && $kept['size'] > 0 && $kept['changed'] > $log['changed'] - 60) {
            return $kept['version'];
        }
        $version = self::versionIn($this->files->head('logs/latest.log', 131_072));
        if ($version !== null) {
            Cache::put($key, ['size' => $log['size'], 'changed' => $log['changed'], 'version' => $version], 3600);
        }

        return $version;
    }

    public static function versionIn(string $log): ?string
    {
        return preg_match('/Starting minecraft server version ([\w.+-]+(?: [A-Za-z-]+ ?\d+)?)/', $log, $part) ? trim($part[1]) : null;
    }

    /** Jars that could have further worlds open while the server runs. Which plugins do, nobody can tell from outside. */
    public function hasPlugins(): bool
    {
        foreach (['plugins', 'mods'] as $folder) {
            foreach (array_keys($this->files->in($folder)) as $name) {
                if (str_ends_with(strtolower((string) $name), '.jar')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a world was last used by an older or a newer version than the server. A newer one can be damaged by the server.
     *
     * @param  array{version: string|null, data_version: int|null}  $world
     * @param  array{version: string|null, data_version: int|null}  $server
     * @return 'same'|'older'|'newer'|'unknown'
     */
    public static function compare(array $world, array $server): string
    {
        if ($world['data_version'] !== null && $server['data_version'] !== null) {
            return [-1 => 'older', 0 => 'same', 1 => 'newer'][$world['data_version'] <=> $server['data_version']];
        }
        if ($world['version'] === null || $server['version'] === null) {
            return 'unknown';
        }
        if ($world['version'] === $server['version']) {
            return 'same';
        }
        // Snapshots have names that cannot be put in order.
        $plain = '/^\d+(\.\d+){1,2}$/D';
        if (! preg_match($plain, $world['version']) || ! preg_match($plain, $server['version'])) {
            return 'unknown';
        }

        return version_compare($world['version'], $server['version']) > 0 ? 'newer' : 'older';
    }
}
