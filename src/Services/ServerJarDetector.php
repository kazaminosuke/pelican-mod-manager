<?php

namespace Kazaminosuke\ModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Kazaminosuke\ModManager\Support\EffectiveEggVariableValues;
use Kazaminosuke\ModManager\Support\UpstreamHttp;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use Throwable;

/**
 * Optional second opinion on which server software a server runs: the
 * SHA-256 of its server JAR, looked up with MCJars' reverse hash lookup
 * (GET /api/v3/builds/{hash}). It never downloads a JAR from MCJars and
 * never runs anything; the server's own JAR is read from Wings only when
 * its size or modification time changed since the last check.
 *
 * Results are cached per server and per hash and only read on page
 * requests. EggProfileResolver uses a match when the egg itself could not
 * be identified exactly; a manual profile always wins.
 */
final class ServerJarDetector
{
    public const STATUS_MATCH = 'match';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_MISSING = 'missing';

    public const STATUS_TOO_LARGE = 'too_large';

    public const STATUS_UNAVAILABLE = 'unavailable';

    private const SERVER_KEY = 'mod-manager:server-jar:v1:';

    private const BUILD_KEY = 'mod-manager:mcjars-build:v1:';

    /** A JAR is checked at most this often, even when nothing else changed. */
    private const CHECK_INTERVAL_SECONDS = 600;

    /** Hashes MCJars does not know are asked about again after a day. */
    private const UNKNOWN_TTL_SECONDS = 86400;

    /** After an MCJars outage, a check is retried after this long. */
    private const RETRY_AFTER_SECONDS = 900;

    private const MATCH_TTL_SECONDS = 2592000;

    /** Server JARs are tens of megabytes; never stream an unexpected huge file. */
    private const MAX_JAR_BYTES = 268435456;

    private const JAR_VARIABLES = ['SERVER_JARFILE', 'SERVER_JAR_FILE', 'JARFILE'];

    /**
     * MCJars server types, mapped to what this plugin manages. Types with
     * no mod or plugin folder (limbo servers) are left out.
     *
     * @var array<string, array{project_type: string, loader: string|null, plugin_loader?: string}>
     */
    private const TYPES = [
        'VANILLA' => ['project_type' => 'datapack', 'loader' => null],
        'PAPER' => ['project_type' => 'plugin', 'loader' => 'paper'],
        'PUFFERFISH' => ['project_type' => 'plugin', 'loader' => 'paper'],
        'LEAVES' => ['project_type' => 'plugin', 'loader' => 'paper'],
        'LEAF' => ['project_type' => 'plugin', 'loader' => 'paper'],
        'ASPAPER' => ['project_type' => 'plugin', 'loader' => 'paper'],
        'SPIGOT' => ['project_type' => 'plugin', 'loader' => 'spigot'],
        'PURPUR' => ['project_type' => 'plugin', 'loader' => 'purpur'],
        'DIVINEMC' => ['project_type' => 'plugin', 'loader' => 'purpur'],
        'FOLIA' => ['project_type' => 'plugin', 'loader' => 'folia'],
        'CANVAS' => ['project_type' => 'plugin', 'loader' => 'folia'],
        'VELOCITY' => ['project_type' => 'plugin', 'loader' => 'velocity'],
        'VELOCITY_CTD' => ['project_type' => 'plugin', 'loader' => 'velocity'],
        'WATERFALL' => ['project_type' => 'plugin', 'loader' => 'waterfall'],
        'BUNGEECORD' => ['project_type' => 'plugin', 'loader' => 'bungeecord'],
        'SPONGE' => ['project_type' => 'plugin', 'loader' => 'sponge'],
        'FABRIC' => ['project_type' => 'mod', 'loader' => 'fabric'],
        'LEGACY_FABRIC' => ['project_type' => 'mod', 'loader' => 'legacy-fabric'],
        'QUILT' => ['project_type' => 'mod', 'loader' => 'quilt'],
        'FORGE' => ['project_type' => 'mod', 'loader' => 'forge'],
        'NEOFORGE' => ['project_type' => 'mod', 'loader' => 'neoforge'],
        'MOHIST' => ['project_type' => 'mod', 'loader' => 'forge', 'plugin_loader' => 'spigot'],
        'MAGMA' => ['project_type' => 'mod', 'loader' => 'forge', 'plugin_loader' => 'spigot'],
        'YOUER' => ['project_type' => 'mod', 'loader' => 'neoforge', 'plugin_loader' => 'spigot'],
        'ARCLIGHT' => ['project_type' => 'mod', 'loader' => 'forge', 'plugin_loader' => 'spigot'],
    ];

    /** @var array<string, array<string, mixed>|null> */
    private static array $stored = [];

    public function __construct(
        private readonly CacheRepository $cache,
        private readonly WingsRemoteFilesystem $files,
    ) {}

    public static function enabled(): bool
    {
        // The egg resolver also runs where no configuration is bound.
        return Container::getInstance()->bound('config')
            && (bool) config('pelican-mod-manager.mcjars_detection_enabled', false);
    }

    /**
     * The last stored result for this server, memoized for the request.
     * Never touches Wings or MCJars.
     *
     * @return array<string, mixed>|null
     */
    public function stored(Server $server): ?array
    {
        $uuid = (string) ($server->uuid ?? '');
        if ($uuid === '') {
            return null;
        }

        if (!array_key_exists($uuid, self::$stored)) {
            try {
                $value = $this->cache->get(self::SERVER_KEY.$uuid);
            } catch (Throwable) {
                $value = null;
            }
            self::$stored[$uuid] = is_array($value) ? $value : null;
        }

        return self::$stored[$uuid];
    }

    /**
     * What a matched JAR says the server is, or null when nothing matched.
     *
     * @return array{project_type: string, loader: string|null, plugin_loader: string|null, minecraft: string|null, type: string}|null
     */
    public function storedMatch(Server $server): ?array
    {
        $stored = $this->stored($server);
        $type = is_string($stored['type'] ?? null) ? $stored['type'] : null;
        if (($stored['status'] ?? null) !== self::STATUS_MATCH || $type === null || !isset(self::TYPES[$type])) {
            return null;
        }

        $mapped = self::TYPES[$type];
        $loader = $mapped['loader'];
        // One Arclight type covers its Forge, NeoForge and Fabric builds.
        if ($type === 'ARCLIGHT' && is_string($stored['name'] ?? null)) {
            $name = strtolower($stored['name']);
            $loader = str_contains($name, 'neoforge') ? 'neoforge' : (str_contains($name, 'fabric') ? 'fabric' : $loader);
        }

        return [
            'project_type' => $mapped['project_type'],
            'loader' => $loader,
            'plugin_loader' => $mapped['plugin_loader'] ?? null,
            'minecraft' => is_string($stored['minecraft'] ?? null) ? $stored['minecraft'] : null,
            'type' => $type,
        ];
    }

    /**
     * Re-check the server JAR when it changed. Runs in background jobs only;
     * any failure leaves the previous result in place.
     */
    public function refresh(Server $server, DaemonFileRepository $fileRepository, bool $force = false): void
    {
        $uuid = (string) ($server->uuid ?? '');
        if (!self::enabled() || $uuid === '') {
            return;
        }

        $previous = $this->stored($server) ?? [];
        $now = time();
        if (!$force && is_int($previous['checked_at'] ?? null) && $now - $previous['checked_at'] < self::CHECK_INTERVAL_SECONDS) {
            return;
        }

        $filename = $this->jarFilename($server);
        $listed = $this->files->findListedFile($fileRepository, $server, '', $filename);
        if ($listed === null) {
            $this->store($uuid, ['status' => self::STATUS_MISSING, 'filename' => $filename, 'checked_at' => $now]);

            return;
        }

        $size = $this->files->listedFileSize($listed);
        $modified = is_string($listed['modified'] ?? null) ? $listed['modified'] : null;
        $sameFile = ($previous['filename'] ?? null) === $filename
            && ($previous['size'] ?? null) === $size
            && ($previous['modified'] ?? null) === $modified
            && is_string($previous['sha256'] ?? null);

        if ($sameFile && !$this->needsLookup($previous, $now)) {
            $this->store($uuid, ['checked_at' => $now] + $previous);

            return;
        }

        if ($size === null || $size > self::MAX_JAR_BYTES) {
            $this->store($uuid, ['status' => self::STATUS_TOO_LARGE, 'filename' => $filename, 'size' => $size, 'modified' => $modified, 'checked_at' => $now]);

            return;
        }

        $sha256 = $sameFile ? $previous['sha256'] : $this->hashJar($fileRepository, $server, $filename);
        $lookup = $this->lookup($sha256);

        $this->store($uuid, [
            'filename' => $filename,
            'size' => $size,
            'modified' => $modified,
            'sha256' => $sha256,
            'checked_at' => $now,
            'looked_up_at' => $now,
        ] + $lookup);
    }

    /**
     * Whether a JAR that did not change still needs another MCJars lookup:
     * an unknown hash may be added later, and an outage is retried.
     *
     * @param array<string, mixed> $previous
     */
    private function needsLookup(array $previous, int $now): bool
    {
        $lookedUpAt = is_int($previous['looked_up_at'] ?? null) ? $previous['looked_up_at'] : 0;

        return match ($previous['status'] ?? null) {
            self::STATUS_MATCH => false,
            self::STATUS_UNKNOWN => $now - $lookedUpAt >= self::UNKNOWN_TTL_SECONDS,
            default => $now - $lookedUpAt >= self::RETRY_AFTER_SECONDS,
        };
    }

    private function jarFilename(Server $server): string
    {
        foreach (EffectiveEggVariableValues::read($server, self::JAR_VARIABLES) as $value) {
            $value = is_string($value) ? trim($value) : '';
            // A plain file name in the server root, nothing that walks paths.
            if (preg_match('/^[A-Za-z0-9._+\-]{1,128}\.jar$/D', $value) === 1 && !str_starts_with($value, '.')) {
                return $value;
            }
        }

        return 'server.jar';
    }

    private function hashJar(DaemonFileRepository $fileRepository, Server $server, string $filename): string
    {
        $stream = $this->files->readStream($fileRepository, $server, $filename);
        $context = hash_init('sha256');
        $read = 0;

        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(1048576);
                if ($chunk === '') {
                    break;
                }
                $read += strlen($chunk);
                if ($read > self::MAX_JAR_BYTES) {
                    throw new \RuntimeException('The server JAR is larger than expected.');
                }
                hash_update($context, $chunk);
            }
        } finally {
            $stream->close();
        }

        return hash_final($context);
    }

    /** @return array<string, mixed> */
    private function lookup(string $sha256): array
    {
        $key = self::BUILD_KEY.$sha256;
        try {
            $cached = $this->cache->get($key);
        } catch (Throwable) {
            $cached = null;
        }
        if (is_array($cached)) {
            return $cached;
        }

        $baseUrl = rtrim((string) config('pelican-mod-manager.mcjars_api_url', 'https://mcjars.app'), '/');

        try {
            $response = UpstreamHttp::json(['User-Agent' => 'pelican-mod-manager (https://github.com/kazaminosuke/pelican-mod-manager)'])
                ->withoutRedirecting()
                ->timeout(10)
                ->connectTimeout(3)
                ->get($baseUrl.'/api/v3/builds/'.$sha256);
        } catch (Throwable) {
            return ['status' => self::STATUS_UNAVAILABLE];
        }

        if ($response->status() === 404) {
            $result = ['status' => self::STATUS_UNKNOWN];
            $this->remember($key, $result, self::UNKNOWN_TTL_SECONDS);

            return $result;
        }

        $build = $response->successful() ? $response->json('build') : null;
        $type = is_array($build) && is_string($build['type'] ?? null) ? strtoupper($build['type']) : null;
        if ($type === null) {
            return ['status' => self::STATUS_UNAVAILABLE];
        }

        $result = [
            'status' => self::STATUS_MATCH,
            'type' => $type,
            'name' => is_string($build['name'] ?? null) ? $build['name'] : null,
            'minecraft' => is_string($build['version_id'] ?? null) && preg_match('/^[0-9A-Za-z._+\-]{1,32}$/D', $build['version_id']) === 1
                ? $build['version_id']
                : null,
        ];
        $this->remember($key, $result, self::MATCH_TTL_SECONDS);

        return $result;
    }

    /** @param array<string, mixed> $value */
    private function remember(string $key, array $value, int $ttl): void
    {
        try {
            $this->cache->put($key, $value, $ttl);
        } catch (Throwable) {
            // A cache outage only means the next check asks again.
        }
    }

    /** @param array<string, mixed> $value */
    private function store(string $uuid, array $value): void
    {
        self::$stored[$uuid] = $value;
        try {
            $this->cache->forever(self::SERVER_KEY.$uuid, $value);
        } catch (Throwable) {
            // Detection is advisory; the egg-based result still stands.
        }
    }

    public static function clearRequestState(): void
    {
        self::$stored = [];
    }
}
