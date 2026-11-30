<?php

namespace PiliAgent;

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

        return new self(
            serverUrl: $url,
            token: $c['token'],
            dataDir: $dataDir,
            pollSeconds: max(0.5, (float) ($c['poll_seconds'] ?? 1.5)),
            heartbeatSeconds: max(5, (int) ($c['heartbeat_seconds'] ?? 15)),
            connectTimeout: max(0.5, (float) ($c['connect_timeout'] ?? 3.0)),
            writeTimeout: max(1.0, (float) ($c['write_timeout'] ?? 10.0)),
            caFile: $c['ca_file'] ?? null,
        );
    }
}
