<?php

namespace PiliAgent\Cloud;

use PiliAgent\Version;

/**
 * HTTPS client for the cloud API (curl). The agent only makes outbound requests; nothing listens on the LAN.
 * TLS certificates are verified. Without a CA file, the Windows certificate store is used.
 */
final class HttpCloudClient implements CloudClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly ?string $caFile = null,
        private readonly int $timeout = 10,
    ) {}

    public function heartbeat(array $report): array
    {
        return $this->request('POST', '/api/agent/heartbeat', $report);
    }

    public function lease(int $max): array
    {
        return $this->request('POST', '/api/agent/jobs/lease', ['max' => $max])['jobs'] ?? [];
    }

    public function ack(int $jobId, array $body): array
    {
        return $this->request('POST', "/api/agent/jobs/{$jobId}/ack", $body);
    }

    public function snapshot(): array
    {
        return $this->request('GET', '/api/agent/sync/snapshot', null);
    }

    public function pushOperations(array $operations, array $stats): array
    {
        return $this->request('POST', '/api/agent/sync/operations', ['operations' => $operations, ...$stats])['results'] ?? [];
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body): array
    {
        $curl = curl_init(rtrim($this->baseUrl, '/').$path);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Bearer '.$this->token,
                'User-Agent: PiliAgent/'.Version::VERSION,
            ],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
        }
        if ($this->caFile) {
            $options[CURLOPT_CAINFO] = $this->caFile;
        } elseif (defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($curl, $options);

        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);

        if ($raw === false) {
            throw new CloudException("network: {$error}");
        }
        $data = json_decode((string) $raw, true);
        if ($status >= 400) {
            throw new CloudException(
                is_array($data) && isset($data['message']) ? (string) $data['message'] : "HTTP {$status}",
                $status,
                is_array($data) ? ($data['code'] ?? null) : null,
            );
        }
        if (! is_array($data)) {
            throw new CloudException("invalid response (HTTP {$status})", $status >= 200 && $status < 300 ? 502 : $status);
        }

        return $data;
    }
}
