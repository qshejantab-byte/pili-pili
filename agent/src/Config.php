<?php

namespace PiliAgent;

use PiliAgent\Lan\Network;

/** Agent settings from a JSON file (see agent/config.example.json). */
final readonly class Config
{
    public function __construct(
        public string $serverUrl,
        public string $token,
        public string $dataDir,
        public float $pollSeconds = 1.5,
        public int $heartbeatSeconds = 15,
        public float $connectTimeout = 3.0,
        public float $writeTimeout = 10.0,
        public ?string $caFile = null,
        public int $snapshotSeconds = 30,
        /** @var array{listen: string, tls_cert: ?string, tls_key: ?string, allowed_origins: list<string>, allowed_networks: list<string>} */
        public array $lan = [],
    ) {}

    public static function load(string $path): self
    {
        if (! is_file($path)) {
            throw new \RuntimeException("Config file not found: {$path}");
        }
        $c = json_decode((string) file_get_contents($path), true);
        if (! is_array($c)) {
            throw new \RuntimeException("Config file is not valid JSON: {$path}");
        }
        foreach (['server_url', 'token'] as $key) {
            if (empty($c[$key]) || ! is_string($c[$key])) {
                throw new \RuntimeException("Config: '{$key}' is required.");
            }
        }

        $url = rtrim($c['server_url'], '/');
        $host = (string) parse_url($url, PHP_URL_HOST);
        $scheme = (string) parse_url($url, PHP_URL_SCHEME);
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($scheme !== 'https' && ! ($scheme === 'http' && ($local || ! empty($c['allow_insecure_http'])))) {
            throw new \RuntimeException('Config: server_url must use https:// (http is only allowed for localhost or with allow_insecure_http).');
        }

        $dataDir = $c['data_dir'] ?? dirname($path).DIRECTORY_SEPARATOR.'data';
        $lan = self::lan($c['lan'] ?? [], $url);

        return new self(
            serverUrl: $url,
            token: $c['token'],
            dataDir: $dataDir,
            pollSeconds: max(0.5, (float) ($c['poll_seconds'] ?? 1.5)),
            heartbeatSeconds: max(5, (int) ($c['heartbeat_seconds'] ?? 15)),
            connectTimeout: max(0.5, (float) ($c['connect_timeout'] ?? 3.0)),
            writeTimeout: max(1.0, (float) ($c['write_timeout'] ?? 10.0)),
            caFile: $c['ca_file'] ?? null,
            snapshotSeconds: max(5, (int) ($c['snapshot_seconds'] ?? 30)),
            lan: $lan,
        );
    }

    /**
     * The venue network service (pili-agent lan). HTTPS is required as soon as it listens beyond this PC:
     * devices send PINs to it. Plain HTTP is only for 127.0.0.1 (or explicitly allowed for a test bench).
     */
    private static function lan(array $l, string $serverUrl): array
    {
        $listen = (string) ($l['listen'] ?? '127.0.0.1:8790');
        $host = trim((string) preg_replace('/:\d+$/', '', $listen), '[]');
        $cert = $l['tls_cert'] ?? null;
        $key = $l['tls_key'] ?? null;
        if ($cert !== null && (! is_file($cert) || ! is_file((string) $key))) {
            throw new \RuntimeException('Config: lan.tls_cert and lan.tls_key must be existing files.');
        }
        if ($cert === null && ! in_array($host, ['127.0.0.1', '::1', 'localhost'], true) && empty($l['allow_insecure_http'])) {
            throw new \RuntimeException('Config: lan.tls_cert and lan.tls_key are required to listen on the venue network (PINs are sent to it).');
        }
        $origin = parse_url($serverUrl, PHP_URL_SCHEME).'://'.parse_url($serverUrl, PHP_URL_HOST).(parse_url($serverUrl, PHP_URL_PORT) ? ':'.parse_url($serverUrl, PHP_URL_PORT) : '');

        return [
            'listen' => $listen, 'tls_cert' => $cert, 'tls_key' => $key,
            'allowed_origins' => array_values(array_map(fn ($o) => rtrim((string) $o, '/'), $l['allowed_origins'] ?? [$origin])),
            'allowed_networks' => array_values($l['allowed_networks'] ?? Network::DEFAULT_ALLOWED),
        ];
    }
}
