<?php

declare(strict_types=1);

namespace Worlds;

use CurlHandle;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An address a person typed, or one a server sent us on to. The panel connects to public addresses only: nothing of its own network,
 * of the machine itself or of a cloud's inner services, whatever name leads there. The name is looked up once, here, and the
 * connection is made to the address that was checked.
 */
final readonly class Address
{
    /** Pages of well-known map sites. What lies there is a page to read, not a file; it is said at once and nothing is asked. */
    private const array PAGES = [
        'planetminecraft.com' => '~^/(project|projects|texture-pack|skin|data-pack)(/|$)~i',
        'curseforge.com' => '~^/minecraft/~i',
        'minecraftmaps.com' => '~^/(?!.*\.(zip|tar\.gz|tgz)$)~i',
        'minecraft-maps.com' => '~^/(?!.*\.(zip|tar\.gz|tgz)$)~i',
        'mediafire.com' => '~^/(file|folder|view)/~i',
        'mega.nz' => '~^/~',
        'drive.google.com' => '~^/(file|open|drive)~i',
        '9minecraft.net' => '~^/(?!.*\.(zip|tar\.gz|tgz)$)~i',
    ];

    private function __construct(public string $url, public string $scheme, public string $host, public int $port) {}

    /** What can be said about an address without asking anybody. */
    public static function read(string $url): self
    {
        $url = trim($url);
        $parts = preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 ? false : parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim(trim((string) ($parts['host'] ?? ''), '[]'), '.'));
        if ($parts === false || strlen($url) > 2000 || ! in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new Refused('fetch_address');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port !== 80 && $port !== 443 && $port < 1024) {
            throw new Refused('fetch_port', (string) $port);
        }
        // Only a full name or a plain address: not "localhost", not 2130706433, not 0x7f.1.
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            if (preg_match('/^(?=.{4,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+(?:[a-z][a-z0-9-]{0,61}[a-z0-9]|xn--[a-z0-9-]+)$/D', $host) !== 1) {
                throw new Refused(preg_match('/^(localhost|0x[0-9a-f.]+|[0-9.]+)$/', $host) === 1 ? 'fetch_inside' : 'fetch_name');
            }
        } elseif (! self::open($host)) {
            throw new Refused('fetch_inside');
        }
        $path = (string) ($parts['path'] ?? '/');
        foreach (self::PAGES as $site => $pattern) {
            if (($host === $site || str_ends_with($host, ".$site")) && preg_match($pattern, $path === '' ? '/' : $path) === 1) {
                throw new Refused('fetch_page', $host);
            }
        }

        // What curl gets is written anew from the parts that were checked, never the words that came in: curl pins the address only for
        // the host exactly as it was checked, and looks up "example.com." or "Example.com" written another way by itself.
        $authority = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[$host]" : $host;
        $path = preg_replace_callback('/[^\x21-\x7e]+/', fn (array $found): string => rawurlencode($found[0]), '/'.ltrim($path, '/'));
        $query = isset($parts['query']) ? '?'.preg_replace_callback('/[^\x21-\x7e]+/', fn (array $found): string => rawurlencode($found[0]), $parts['query']) : '';

        return new self("$scheme://$authority:$port$path$query", $scheme, $host, $port);
    }

    /**
     * What curl needs to connect to the checked address and nowhere else.
     *
     * @return array<int, mixed>
     */
    public function pin(string $ip): array
    {
        return [
            CURLOPT_URL => $this->url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Both in brackets when they are of the newer kind: curl refuses the entry otherwise, and with it the whole download.
            CURLOPT_RESOLVE => [(str_contains($this->host, ':') ? "[$this->host]" : $this->host).":$this->port:".(str_contains($ip, ':') ? "[$ip]" : $ip)],
            CURLOPT_PROXY => '',
        ];
    }

    /** Whether the connection of this handle really goes where it was pinned. */
    public static function went(CurlHandle $handle, string $ip): bool
    {
        $went = @inet_pton((string) curl_getinfo($handle, CURLINFO_PRIMARY_IP));

        return $went !== false && $went === @inet_pton($ip);
    }

    /** The address to connect to, checked. */
    public function resolve(): string
    {
        $all = filter_var($this->host, FILTER_VALIDATE_IP) !== false ? [$this->host] : self::look($this->host);
        if ($all === []) {
            throw new Refused('fetch_name');
        }
        $ours = self::ours();
        foreach ($all as $one) {
            // One bad address among good ones is a trick, not a mistake.
            if (! self::open($one) || in_array(inet_pton($one), $ours, true)) {
                throw new Refused('fetch_inside');
            }
        }

        // The older kind first: many machines have no way out over the newer one.
        return array_find($all, fn (string $one): bool => ! str_contains($one, ':')) ?? $all[0];
    }

    /** @return list<string> */
    private static function look(string $host): array
    {
        $all = gethostbynamel($host) ?: [];
        try {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $row) {
                $all[] = (string) ($row['ipv6'] ?? '');
            }
        } catch (Throwable) {
            // No answer about the newer kind: the older one counts.
        }

        return array_values(array_unique(array_filter($all)));
    }

    public static function open(string $ip): bool
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 16) {
            // Only what is handed out to the public (2000::/3), and of that nothing that leads back into the older kind or is for examples.
            return (ord($bytes[0]) & 0xE0) === 0x20 && ! self::in($bytes, ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', '2620:4f:8000::/48']);
        }

        return ! self::in($bytes, ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24', '192.88.99.0/24', '192.168.0.0/16', '192.175.48.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3', '168.63.129.16/32']);
    }

    /** @param list<string> $nets */
    private static function in(string $bytes, array $nets): bool
    {
        foreach ($nets as $net) {
            [$start, $bits] = explode('/', $net);
            $start = (string) inet_pton($start);
            $whole = intdiv((int) $bits, 8);
            $mask = 0xFF << (8 - (int) $bits % 8) & 0xFF;
            if (strlen($start) === strlen($bytes) && strncmp($start, $bytes, $whole) === 0 && ($mask === 0 || (ord($start[$whole] ?? "\0") & $mask) === (ord($bytes[$whole] ?? "\0") & $mask))) {
                return true;
            }
        }

        return false;
    }

    /** The panel and its nodes by their public addresses: from the inside they may answer where they do not outside. @return list<string> */
    private static function ours(): array
    {
        $names = [parse_url((string) config('app.url'), PHP_URL_HOST) ?: '', ...DB::table('nodes')->pluck('fqdn')->all(), ...DB::table('database_hosts')->pluck('host')->all()];
        foreach (net_get_interfaces() ?: [] as $one) {
            array_push($names, ...array_column($one['unicast'] ?? [], 'address'));
        }
        $all = [];
        foreach (array_unique(array_filter($names)) as $name) {
            foreach (filter_var($name, FILTER_VALIDATE_IP) !== false ? [$name] : self::look((string) $name) as $ip) {
                $all[] = (string) @inet_pton($ip);
            }
        }

        return array_values(array_filter($all));
    }
}
