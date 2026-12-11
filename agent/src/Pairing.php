<?php

namespace PiliAgent;

/**
 * Pairs this PC with a print station: trades the pairing code shown in PILI POS (Printers → Print stations)
 * for the station's key, and writes config.json. Nobody copies a key or edits a file.
 *
 * Settings already in config.json (ca_file, lan, timeouts…) are kept; only server_url and token change.
 */
final class Pairing
{
    /**
     * @param  callable(string $url, string $json, ?string $caFile): array{0: int, 1: string}|null  $post  for tests
     * @return string the print station's name
     */
    public static function pair(string $serverUrl, string $code, string $configPath, bool $allowInsecureHttp = false, ?callable $post = null): string
    {
        $url = rtrim(trim($serverUrl), '/');
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException("The server address must look like https://pos.example.com (got \"{$serverUrl}\").");
        }
        $local = in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true);
        if ($scheme === 'http' && ! $local && ! $allowInsecureHttp) {
            throw new \InvalidArgumentException('The server address must start with https://.');
        }

        $existing = is_file($configPath) ? (json_decode((string) file_get_contents($configPath), true) ?: []) : [];
        $caFile = $existing['ca_file'] ?? null;

        $body = json_encode(['code' => $code, 'hostname' => gethostname() ?: null], JSON_THROW_ON_ERROR);
        [$status, $response] = ($post ?? self::post(...))($url.'/api/pair', $body, $caFile);
        $data = json_decode($response, true);

        if ($status === 422 || $status === 429) {
            $message = $data['errors']['code'][0] ?? $data['message'] ?? 'The pairing code was refused.';
            throw new \RuntimeException($status === 429 ? 'Too many tries. Wait one minute and try again.' : $message);
        }
        if ($status !== 200 || ! is_array($data) || empty($data['token'])) {
            throw new \RuntimeException("The server did not accept the pairing (HTTP {$status}). Check the server address.");
        }

        $config = [
            ...$existing,
            'server_url' => $url,
            'token' => $data['token'],
            ...($scheme === 'http' && ! $local ? ['allow_insecure_http' => true] : []),
        ];
        $dir = dirname($configPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $tmp = $configPath.'.tmp';
        file_put_contents($tmp, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        if (is_file($configPath)) {
            unlink($configPath);
        }
        rename($tmp, $configPath);

        return (string) ($data['name'] ?? 'print station');
    }

    /** @return array{0: int, 1: string} */
    private static function post(string $url, string $json, ?string $caFile): array
    {
        $curl = curl_init($url);
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'User-Agent: PILI-Agent/'.Version::VERSION],
        ];
        if ($caFile !== null) {
            $options[CURLOPT_CAINFO] = $caFile;
        } elseif (defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($curl, $options);
        $response = curl_exec($curl);
        if ($response === false) {
            $error = curl_error($curl);
            throw new \RuntimeException("Cannot reach the server: {$error}. Check the internet connection and the server address.");
        }

        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $response];
    }
}
