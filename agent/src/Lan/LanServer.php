<?php

namespace PiliAgent\Lan;

use PiliAgent\Logger;
use PiliAgent\Offline\OfflineError;
use PiliAgent\Offline\OfflinePos;
use PiliAgent\Offline\OfflineStore;
use PiliAgent\Version;
use Throwable;

/**
 * The small HTTP(S) server venue devices use while the internet is down (pili-agent lan).
 * It listens on the venue network only, never on the internet.
 *
 * Security, in order, for every request:
 *   1. the caller's IP must be in allowed_networks (default: this PC and private LAN ranges);
 *   2. a browser Origin must be in allowed_origins (the POS web address), checked for CORS;
 *   3. the device must present its key (X-Pili-Device: <id>.<key>); the agent knows only its SHA-256 hash, from the cloud;
 *   4. staff sign in with username + PIN (checked against the bcrypt hash from the cloud, 5 tries then 15 minutes locked)
 *      and get a session token tied to that device; idle sessions end like in the cloud.
 * Bodies are limited to 64 KB and requests are answered one at a time (a venue has a handful of devices).
 */
final class LanServer
{
    private const MAX_BODY = 65_536;

    /** @var array<string, list<float>> recent sign-in attempts per IP */
    private array $attempts = [];

    /** @param array{listen: string, tls_cert: ?string, tls_key: ?string, allowed_origins: list<string>, allowed_networks: list<string>} $config */
    public function __construct(
        private readonly OfflinePos $pos,
        private readonly OfflineStore $store,
        private readonly array $config,
        private readonly Logger $log,
    ) {}

    /** Accepts connections until $stop() returns true. */
    public function listen(callable $stop): void
    {
        $tls = ! empty($this->config['tls_cert']);
        $context = stream_context_create($tls ? ['ssl' => [
            'local_cert' => $this->config['tls_cert'], 'local_pk' => $this->config['tls_key'], 'verify_peer' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
        ]] : []);
        $address = ($tls ? 'tls://' : 'tcp://').$this->config['listen'];
        $server = @stream_socket_server($address, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($server === false) {
            throw new \RuntimeException("Cannot listen on {$address}: {$error}");
        }
        $this->log->info("Venue network service listening on {$address}");

        while (! $stop()) {
            $client = @stream_socket_accept($server, 1, $peer);
            if ($client === false) {
                continue; // timeout (or a failed TLS handshake): check $stop and wait again
            }
            try {
                stream_set_timeout($client, 5);
                $response = $this->handleRaw($client, (string) $peer);
                fwrite($client, $response);
            } catch (Throwable $e) {
                $this->log->warning('LAN request error: '.$e->getMessage());
            } finally {
                fclose($client);
            }
        }
    }

    /** @param resource $client */
    private function handleRaw($client, string $peer): string
    {
        $head = '';
        while (! str_contains($head, "\r\n\r\n")) {
            $chunk = fread($client, 8192);
            if ($chunk === '' || $chunk === false || strlen($head) > 16_384) {
                return $this->http(400, [], ['code' => 'bad_request']);
            }
            $head .= $chunk;
        }
        [$head, $body] = explode("\r\n\r\n", $head, 2);
        $lines = explode("\r\n", $head);
        [$method, $target] = array_pad(explode(' ', array_shift($lines)), 2, '');
        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }
        $length = (int) ($headers['content-length'] ?? 0);
        if ($length > self::MAX_BODY) {
            return $this->http(413, [], ['code' => 'too_large']);
        }
        while (strlen($body) < $length) {
            $chunk = fread($client, $length - strlen($body));
            if ($chunk === '' || $chunk === false) {
                return $this->http(400, [], ['code' => 'bad_request']);
            }
            $body .= $chunk;
        }
        $ip = preg_replace('/:\d+$/', '', $peer);
        [$status, $extra, $data] = $this->handle($method, (string) parse_url($target, PHP_URL_PATH), $headers, $body, trim((string) $ip, '[]'));

        return $this->http($status, $extra, $data);
    }

    /**
     * The whole request handling, without sockets (tests call this directly).
     *
     * @param  array<string, string>  $headers  lower-case names
     * @return array{0: int, 1: array<string, string>, 2: mixed}
     */
    public function handle(string $method, string $path, array $headers, string $body, string $ip): array
    {
        if (! Network::allowed($ip, $this->config['allowed_networks'])) {
            return [403, [], ['code' => 'network_not_allowed', 'message' => 'This device is not on the venue network.']];
        }
        $origin = $headers['origin'] ?? null;
        $cors = [];
        if ($origin !== null) {
            if (! in_array(rtrim($origin, '/'), $this->config['allowed_origins'], true)) {
                return [403, [], ['code' => 'origin_not_allowed', 'message' => 'This web address may not use the venue agent.']];
            }
            $cors = [
                'Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin',
                'Access-Control-Allow-Headers' => 'Authorization, Content-Type, X-Pili-Device, Accept-Language',
                'Access-Control-Allow-Methods' => 'GET, POST, PATCH, OPTIONS', 'Access-Control-Max-Age' => '600',
                // Chrome asks before a public web page talks to a device on the local network.
                'Access-Control-Allow-Private-Network' => 'true',
            ];
        }
        if ($method === 'OPTIONS') {
            return [204, $cors, null];
        }

        try {
            $input = $body === '' ? [] : json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (! is_array($input)) {
                throw new OfflineError('invalid', 'The request body must be a JSON object.', 422);
            }
            [$status, $data] = $this->route($method, $path, $headers, $input, $ip);

            return [$status, $cors, $data];
        } catch (OfflineError $e) {
            return [$e->status, $cors, ['code' => $e->codeName, 'message' => $e->getMessage(), ...($e->field ? ['errors' => [$e->field => [$e->getMessage()]]] : [])]];
        } catch (\JsonException) {
            return [422, $cors, ['code' => 'invalid', 'message' => 'The request body is not valid JSON.']];
        } catch (Throwable $e) {
            $this->log->error('LAN handler error: '.$e->getMessage());

            return [500, $cors, ['code' => 'agent_error', 'message' => 'The venue agent could not do this. Try again.']];
        }
    }

    /** @return array{0: int, 1: mixed} */
    private function route(string $method, string $path, array $headers, array $in, string $ip): array
    {
        $key = '[A-Za-z0-9-]{1,40}';
        if ($method === 'GET' && $path === '/v1/health') {
            $device = $this->device($headers, false);

            return [200, $device === null ? ['ok' => true, 'service' => 'pili-agent'] : $this->health()];
        }

        $device = $this->device($headers, true);
        if ($method === 'POST' && $path === '/v1/login') {
            $this->throttleLogin($ip);
            $username = $this->str($in, 'username', 60);
            $pin = $this->str($in, 'pin', 12);

            return [200, $this->pos->login($username, $pin, $device['id'])];
        }

        $token = preg_match('/^Bearer\s+([a-f0-9]{64})$/', $headers['authorization'] ?? '', $m) ? $m[1] : '';
        $idle = (int) $this->pos->snapshot()['settings']['idle_timeout_minutes'];
        $session = $token !== '' ? $this->store->session($token, $idle) : null;
        if ($session === null || $session['device_id'] !== $device['id']) {
            throw new OfflineError('unauthenticated', 'Please sign in again.', 401);
        }
        $user = $this->pos->user($session['user_id']);
        $d = $device['id'];

        return match (true) {
            $method === 'POST' && $path === '/v1/logout' => [200, $this->logout($token)],
            $method === 'GET' && $path === '/v1/me' => [200, $this->pos->publicUser($user)],
            $method === 'GET' && $path === '/v1/status' => [200, $this->status()],
            $method === 'GET' && $path === '/v1/tables' => [200, ['data' => $this->pos->tables($user), 'business_date' => $this->pos->businessDate()]],
            $method === 'GET' && $path === '/v1/menu' => [200, ['data' => $this->pos->menu()]],
            $method === 'GET' && $path === '/v1/stock' => [200, $this->pos->stock($user)],
            $method === 'GET' && $path === '/v1/void-reasons' => [200, ['data' => $this->pos->voidReasons()]],
            $method === 'GET' && (bool) preg_match("#^/v1/orders/({$key})$#", $path, $m) => [200, $this->pos->order($user, $m[1])],
            $method === 'POST' && (bool) preg_match('#^/v1/tables/(\d+)/order$#', $path, $m) => [201, $this->pos->openOrder($user, $d, (int) $m[1], $this->uuid($in))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/lines$#", $path, $m) => [201, $this->pos->addLine($user, $d, $m[1], $this->int($in, 'item_id'), $this->int($in, 'qty'), $this->note($in), $this->uuid($in))],
            $method === 'PATCH' && (bool) preg_match("#^/v1/orders/({$key})/lines/({$key})$#", $path, $m) => [200, $this->pos->updateLine($user, $d, $m[1], $m[2], $this->lineChanges($in), $this->uuid($in))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/lines/({$key})/remove$#", $path, $m) => [200, $this->pos->removeLine($user, $d, $m[1], $m[2], $this->uuid($in))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/send$#", $path, $m) => [201, $this->pos->send($user, $d, $m[1], $this->uuid($in), $this->text($in, 'note', 200))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/lines/({$key})/void$#", $path, $m) => [201, $this->pos->voidSent($user, $d, $m[1], $m[2], [
                'qty' => $this->int($in, 'qty'), 'void_reason_id' => is_int($in['void_reason_id'] ?? null) ? $in['void_reason_id'] : null,
                'reason_text' => $this->text($in, 'reason_text', 80), 'note' => $this->text($in, 'note', 255), 'disposition' => $this->text($in, 'disposition', 20),
            ], $this->uuid($in))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/transfer$#", $path, $m) => [200, $this->pos->transfer($user, $d, $m[1], $this->int($in, 'table_id'), (string) $this->text($in, 'reason', 255), $this->uuid($in))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/bill$#", $path, $m) => [201, $this->pos->bill($user, $d, $m[1], $this->uuid($in))],
            $method === 'POST' && (bool) preg_match("#^/v1/orders/({$key})/bills/({$key})/cash$#", $path, $m) => [201, $this->pos->cash($user, $d, $m[1], $m[2], $this->int($in, 'amount'), $this->int($in, 'tendered'), $this->uuid($in))],
            default => throw new OfflineError('not_available_offline', 'This is not available while the internet is down.', 404),
        };
    }

    /** @return array{id: int, name: string}|null */
    private function device(array $headers, bool $required): ?array
    {
        if (preg_match('/^(\d+)\.([A-Za-z0-9]{20,100})$/', $headers['x-pili-device'] ?? '', $m)) {
            $hash = hash('sha256', $m[2]);
            foreach ($this->store->snapshot()['devices'] ?? [] as $device) {
                if ($device['id'] === (int) $m[1] && hash_equals($device['key_hash'], $hash)) {
                    return ['id' => $device['id'], 'name' => $device['name']];
                }
            }
        }
        if ($required) {
            throw new OfflineError('device_unknown', 'This device is not registered for offline use. Sign in once while online.', 401);
        }

        return null;
    }

    private function logout(string $token): array
    {
        $this->store->endSession($token);

        return ['ok' => true];
    }

    /** What the device shows in its connection panel. */
    private function health(): array
    {
        $snap = $this->store->snapshot();
        $okAt = (float) ($this->store->get('cloud_ok_at') ?? 0);

        return [
            'ok' => true, 'service' => 'pili-agent', 'version' => Version::VERSION,
            'venue' => $snap['settings']['venue_name'] ?? null,
            'snapshot_at' => $this->iso((float) ($this->store->get('snapshot_at') ?? 0)), 'valid_until' => $snap['valid_until'] ?? null,
            'cloud_reachable' => $okAt > microtime(true) - 75, 'cloud_ok_at' => $this->iso($okAt),
            'last_sync_at' => $this->iso((float) ($this->store->get('last_sync_at') ?? 0)),
            'pending' => $this->store->pendingCount(), 'failed' => $this->store->failedCount(),
            'jobs' => $this->store->jobCounts(),
            'printers' => array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name'], 'active' => $p['active']], $snap['printers'] ?? []),
        ];
    }

    private function status(): array
    {
        return [...$this->health(), 'operations' => $this->store->recentOperations(), 'local_jobs' => $this->store->recentJobs()];
    }

    private function iso(float $t): ?string
    {
        return $t > 0 ? date(DATE_ATOM, (int) $t) : null;
    }

    private function throttleLogin(string $ip): void
    {
        $now = microtime(true);
        $this->attempts[$ip] = array_values(array_filter($this->attempts[$ip] ?? [], fn ($t) => $t > $now - 60));
        if (count($this->attempts[$ip]) >= 20) {
            throw new OfflineError('too_many_requests', 'Too many sign-in attempts. Wait a minute.', 429);
        }
        $this->attempts[$ip][] = $now;
    }

    private function str(array $in, string $field, int $max): string
    {
        $value = $in[$field] ?? null;
        if (! is_string($value) || $value === '' || mb_strlen($value) > $max) {
            throw new OfflineError('invalid', "The {$field} field is required.", 422, $field);
        }

        return $value;
    }

    private function int(array $in, string $field): int
    {
        $value = $in[$field] ?? null;
        if (! is_int($value)) {
            throw new OfflineError('invalid', "The {$field} field must be a whole number.", 422, $field);
        }

        return $value;
    }

    private function note(array $in): ?string
    {
        $note = $in['note'] ?? null;
        if ($note !== null && (! is_string($note) || mb_strlen($note) > 120)) {
            throw new OfflineError('invalid', 'The note may have at most 120 characters.', 422, 'note');
        }

        return $note === null || trim($note) === '' ? null : trim($note);
    }

    /** An optional text field: null when absent or empty, refused when too long or not text. */
    private function text(array $in, string $field, int $max): ?string
    {
        $value = $in[$field] ?? null;
        if ($value !== null && (! is_string($value) || mb_strlen($value) > $max)) {
            throw new OfflineError('invalid', "The {$field} field may have at most {$max} characters.", 422, $field);
        }

        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /** Only the fields sent are changed. */
    private function lineChanges(array $in): array
    {
        $changes = [];
        if (array_key_exists('qty', $in)) {
            $changes['qty'] = $this->int($in, 'qty');
        }
        if (array_key_exists('note', $in)) {
            $changes['note'] = $this->note($in);
        }

        return $changes;
    }

    private function uuid(array $in): string
    {
        $uuid = $in['uuid'] ?? null;
        if (! is_string($uuid) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
            throw new OfflineError('invalid', 'A request id (uuid) is required.', 422, 'uuid');
        }

        return $uuid;
    }

    private function http(int $status, array $headers, mixed $data): string
    {
        $body = $data === null ? '' : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $reason = [200 => 'OK', 201 => 'Created', 204 => 'No Content', 400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
            409 => 'Conflict', 413 => 'Payload Too Large', 422 => 'Unprocessable Content', 423 => 'Locked', 429 => 'Too Many Requests', 500 => 'Server Error', 503 => 'Service Unavailable'][$status] ?? 'Status';
        $headers += ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => (string) strlen($body), 'Connection' => 'close'];
        $out = "HTTP/1.1 {$status} {$reason}\r\n";
        foreach ($headers as $name => $value) {
            $out .= "{$name}: {$value}\r\n";
        }

        return $out."\r\n".$body;
    }
}
