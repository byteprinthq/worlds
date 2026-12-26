<?php

declare(strict_types=1);

namespace Worlds;

use CurlHandle;
use CurlMultiHandle;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Pterodactyl\Models\Server;
use Throwable;

/**
 * Loads an archive from an address straight onto the server: what comes in goes on to the node at once, so the panel needs no space
 * for it. Runs as a process of its own (FetchCommand), because a large world takes longer than the queue of the panel may be held.
 * The job asks every few seconds how far it is; the address is never written anywhere.
 *
 * Why not the remote download of the node: it writes the whole address, with the keys in it, into the node's log.
 */
final class Fetch
{
    /** Downloads at once, on the whole panel. */
    public const int AT_ONCE = 2;

    private const int HOPS = 5;

    /** Seconds until the answer has begun, then without a byte, then for everything. */
    private const int ANSWER = 30;

    private const int SILENT = 60;

    private const int LONGEST = 3600;

    /** After this many seconds the average has to be at least so many bytes a second. */
    private const int PATIENCE = 120;

    private const int SLOW = 16_000;

    /** A download that has not said anything for this long is not running any more. */
    public const int STALE = 30;

    private CurlMultiHandle $multi;

    private ?CurlHandle $source = null;

    private string $buffer = '';

    private ?int $result = null;

    private int $status = 0;

    /** @var array<string, string> of the last answer */
    private array $headers = [];

    private bool $headed = false;

    /** The connection did not go to the address that was checked. */
    private bool $astray = false;

    private int $received = 0;

    private int $sent = 0;

    private int $size = 0;

    private float $began;

    private float $heard;

    private float $told = 0;

    private float $asked = 0;

    /** When the node last took something. */
    private float $taken = 0;

    private ?string $trouble = null;

    private ?string $detail = null;

    public function __construct(private readonly Job $job, private readonly Server $server)
    {
        $this->multi = curl_multi_init();
        $this->began = $this->heard = microtime(true);
    }

    /** @return array<string, mixed>|null what the running download said last */
    public static function state(int $job): ?array
    {
        return Cache::get("worldx:fetch:$job");
    }

    /** Whether one more may start. */
    public static function room(): bool
    {
        $running = 0;
        foreach (Job::query()->where('kind', 'link')->where('status', 'running')->where('step', 'fetch')->get() as $job) {
            $state = self::state($job->id);
            $running += isset($job->data['launched']) && $state !== null && ! $state['done'] && $state['trouble'] === null && $state['alive'] > time() - self::STALE ? 1 : 0;
        }

        return $running < self::AT_ONCE;
    }

    /** Starts the process and returns at once. It does not end when the queue worker ends. */
    public static function launch(int $job): void
    {
        if (! function_exists('exec')) {
            throw new Refused('fetch_start');
        }
        Cache::put("worldx:fetch:$job", ['alive' => time(), 'got' => 0, 'size' => 0, 'done' => false, 'file' => null, 'trouble' => null, 'detail' => null], 86400);
        $php = PHP_BINARY !== '' && str_contains(basename(PHP_BINARY), 'fpm') === false ? PHP_BINARY : (string) (new \Symfony\Component\Process\PhpExecutableFinder)->find(false);
        exec(sprintf('%s -d memory_limit=256M %s worlds:fetch %d </dev/null >/dev/null 2>&1 &', escapeshellarg($php), escapeshellarg(base_path('artisan')), $job));
    }

    public function run(string $url): void
    {
        $path = null;
        try {
            $path = $this->open($url);
            $this->store($path);
            $this->check();
            $this->say(done: true, file: $path);
        } catch (Refused $problem) {
            $this->fail($path, $problem->getMessage(), $problem->detail);
        } catch (Throwable $problem) {
            // Only what kind it was: a message of curl can hold the address.
            Log::warning('Worlds: a download failed', ['job' => $this->job->id, 'kind' => $problem::class, 'at' => basename($problem->getFile()).':'.$problem->getLine()]);
            $this->fail($path, 'fetch_broken', null);
        } finally {
            $this->close();
        }
    }

    /** Follows the address to the file and looks at its first bytes. @return string where it goes on the server */
    private function open(string $url): string
    {
        for ($hop = 0; ; $hop++) {
            $address = Address::read($url);
            $this->ask($address);
            $this->until(fn (): bool => $this->headed, self::ANSWER);
            if (in_array($this->status, [301, 302, 303, 307, 308], true) && isset($this->headers['location'])) {
                if ($hop >= self::HOPS) {
                    throw new Refused('fetch_steps');
                }
                try {
                    $url = (string) UriResolver::resolve(new Uri($url), new Uri($this->headers['location']));
                } catch (InvalidArgumentException) {
                    throw new Refused('fetch_name');
                }
                $this->close();

                continue;
            }
            break;
        }
        $html = str_contains(strtolower($this->headers['content-type'] ?? ''), 'text/html');
        if ($this->status !== 200) {
            // Sites that guard their pages answer a stranger with "not allowed" and a page.
            throw $html && in_array($this->status, [401, 403, 429, 503], true) ? new Refused('fetch_page', $address->host) : new Refused('fetch_status', (string) $this->status);
        }
        if ($html) {
            throw new Refused('fetch_page', $address->host);
        }
        $length = $this->headers['content-length'] ?? '';
        if (preg_match('/^\d{1,15}$/D', $length) !== 1 || (int) $length < 22) {
            throw new Refused('fetch_size');
        }
        $this->size = (int) $length;
        $this->until(fn (): bool => strlen($this->buffer) >= min(512, $this->size), self::ANSWER);
        $kind = Entries::kind($this->buffer) ?? throw (str_starts_with(ltrim(substr($this->buffer, 0, 512), "\xef\xbb\xbf \r\n\t"), '<') ? new Refused('fetch_page', $address->host) : new Refused('fetch_kind'));
        $this->room_for();

        return $this->job->data['sent'].($kind === 'zip' ? '/world.zip' : '/world.tar.gz');
    }

    /** The limits of the owner and the plan, and the space on the server, before anything travels. */
    private function room_for(): void
    {
        $most = Rules::largest($this->server);
        if ($this->size > $most * 1024 * 1024) {
            throw new Refused('large', (string) $most);
        }
        // The archive and what comes out of it, which is rarely smaller.
        if ($this->server->disk > 0 && (new Host($this->server))->used() + 2 * $this->size > $this->server->disk * 1024 * 1024) {
            throw new Refused('disk');
        }
    }

    private function ask(Address $address): void
    {
        $ip = $address->resolve();
        $this->status = 0;
        $this->headers = [];
        $this->headed = false;
        $this->buffer = '';
        $this->result = null;
        $this->received = 0;
        $this->astray = false;
        $handle = curl_init();
        // The name is not looked up a second time, so it cannot change its mind in between.
        curl_setopt_array($handle, $address->pin($ip) + [
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'Byteprint-Worlds/1.1',
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line) use ($ip): int {
                // Looked at before anything of the answer is kept: should the pin ever not hold, nothing of it is used.
                if (! Address::went($handle, $ip)) {
                    $this->astray = true;

                    return 0;
                }
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $found) === 1) {
                    $this->status = (int) $found[1];
                    $this->headers = [];
                } elseif (trim($line) === '') {
                    $this->headed = $this->status >= 200;
                } elseif (str_contains($line, ':') && count($this->headers) < 100) {
                    [$name, $value] = explode(':', $line, 2);
                    $this->headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function (CurlHandle $handle, string $more): int {
                $this->buffer .= $more;
                $this->received += strlen($more);
                $this->heard = microtime(true);

                return strlen($more);
            },
        ]);
        $this->source = $handle;
        $this->heard = microtime(true);
        curl_multi_add_handle($this->multi, $handle);
    }

    /** Lets the source send until something is true. */
    private function until(\Closure $there, int $seconds): void
    {
        $since = microtime(true);
        while (true) {
            $this->turn();
            if ($there()) {
                return;
            }
            if ($this->result !== null) {
                throw $this->broken();
            }
            if (microtime(true) - $since > $seconds) {
                throw new Refused('fetch_silent');
            }
        }
    }

    private function turn(): void
    {
        curl_multi_exec($this->multi, $running);
        while (($done = curl_multi_info_read($this->multi)) !== false) {
            $this->result = $done['result'];
        }
        if ($this->result === null && $this->buffer === '') {
            curl_multi_select($this->multi, 0.2);
            curl_multi_exec($this->multi, $running);
            while (($done = curl_multi_info_read($this->multi)) !== false) {
                $this->result = $done['result'];
            }
        }
        $this->watch();
    }

    private function broken(): Refused
    {
        return new Refused(match (true) {
            $this->astray => 'fetch_inside',
            in_array($this->result, [35, 51, 58, 59, 60, 77, 83], true) => 'fetch_secure',
            $this->result === CURLE_COULDNT_CONNECT, $this->result === CURLE_OPERATION_TIMEDOUT => 'fetch_silent',
            default => 'fetch_broken',
        });
    }

    /** Sends what comes in on to the node. */
    private function store(string $path): void
    {
        $node = $this->server->node;
        $handle = curl_init($node->getConnectionAddress()."/api/servers/{$this->server->uuid}/files/write?file=".rawurlencode('/'.$path));
        curl_setopt_array($handle, [
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILESIZE => $this->size,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$node->getDecryptedKey(), 'Content-Type: application/octet-stream', 'Accept: application/json', 'Expect:'],
            CURLOPT_SSL_VERIFYPEER => App::isProduction(),
            CURLOPT_SSL_VERIFYHOST => App::isProduction() ? 2 : 0,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::LONGEST + 60,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOPROGRESS => false,
            // Called also while the node takes nothing: then this is where the job hears that the download lives, and where it ends.
            CURLOPT_PROGRESSFUNCTION => function (): int {
                if ($this->trouble === null) {
                    try {
                        $this->watch();
                        if ($this->buffer !== '' && microtime(true) - $this->taken > self::SILENT) {
                            throw new Refused('fetch_node');
                        }
                    } catch (Refused $problem) {
                        $this->trouble = $problem->getMessage();
                        $this->detail = $problem->detail;
                    }
                }

                return $this->trouble === null ? 0 : 1;
            },
            CURLOPT_READFUNCTION => function (CurlHandle $handle, $stream, int $length): string {
                try {
                    while ($this->buffer === '' && $this->sent < $this->size) {
                        $this->turn();
                        if ($this->buffer === '' && $this->result !== null) {
                            throw $this->broken();
                        }
                    }
                    $this->watch();
                } catch (Refused $problem) {
                    // Nothing may be thrown through curl: it is remembered, and the next look at the progress ends the sending.
                    $this->trouble = $problem->getMessage();
                    $this->detail = $problem->detail;

                    return '';
                }
                $piece = substr($this->buffer, 0, min($length, $this->size - $this->sent));
                $this->buffer = substr($this->buffer, strlen($piece));
                $this->sent += strlen($piece);
                $this->taken = microtime(true);

                return $piece;
            },
        ]);
        $this->taken = microtime(true);
        $answer = (string) curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($this->trouble !== null) {
            throw new Refused($this->trouble, $this->detail);
        }
        if (preg_match('/disk space|not enough space|no space left/i', $answer) === 1) {
            throw new Refused('disk');
        }
        if ($this->sent < $this->size) {
            throw new Refused($code === 0 ? 'fetch_broken' : 'fetch_node');
        }
        if ($code < 200 || $code > 299) {
            throw new Refused('fetch_node');
        }
    }

    /** What was promised has to be there in full. */
    private function check(): void
    {
        if ($this->received !== $this->size) {
            throw new Refused('fetch_broken');
        }
    }

    /** The limits of time, whether somebody stopped it, and a word to the job. */
    private function watch(): void
    {
        $now = microtime(true);
        // Only while we wait for the source; a node that is slow is not the source being quiet.
        if ($this->result === null && $this->buffer === '' && $now - $this->heard > self::SILENT) {
            throw new Refused('fetch_silent');
        }
        if ($now - $this->began > self::LONGEST) {
            throw new Refused('fetch_long');
        }
        if ($this->result === null && $this->size > 0 && $now - $this->began > self::PATIENCE && $this->received / ($now - $this->began) < self::SLOW) {
            throw new Refused('fetch_slow');
        }
        if ($now - $this->asked > 1.5) {
            $this->asked = $now;
            // Cancelled, given up as lost, or the server was deleted and its jobs with it.
            if (! Job::query()->whereKey($this->job->id)->where('status', 'running')->where('step', 'fetch')->where('cancel', false)->exists()) {
                throw new Refused('cancelled');
            }
        }
        if ($now - $this->told > 1) {
            $this->say();
        }
    }

    private function say(bool $done = false, ?string $file = null, ?string $trouble = null, ?string $detail = null): void
    {
        $this->told = microtime(true);
        Cache::put("worldx:fetch:{$this->job->id}", ['alive' => time(), 'got' => $this->sent, 'size' => $this->size, 'done' => $done, 'file' => $file, 'trouble' => $trouble, 'detail' => $detail], 86400);
    }

    private function fail(?string $path, string $why, ?string $detail): void
    {
        // A part of an archive is of no use to anybody.
        rescue(function () use ($path): void {
            $files = new Files($this->server);
            if ($path !== null && $files->facts($path) !== null) {
                $files->remove($path);
            }
            $folder = $this->job->data['sent'];
            if ($files->facts($folder) !== null && $files->in($folder) === []) {
                $files->remove($folder);
            }
        }, report: false);
        $this->say(trouble: $why, detail: $detail);
    }

    private function close(): void
    {
        if ($this->source !== null) {
            curl_multi_remove_handle($this->multi, $this->source);
            $this->source = null;
        }
    }
}
