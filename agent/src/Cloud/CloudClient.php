<?php

namespace PiliAgent\Cloud;

/** The agent's only link to the cloud API: outbound calls, authenticated with the agent token. */
interface CloudClient
{
    /**
     * @param  array<string, mixed>  $report
     * @return array{printers: list<array<string, mixed>>, poll_seconds?: float, heartbeat_seconds?: int}
     */
    public function heartbeat(array $report): array;

    /** @return list<array{id: int, printer_id: int, lease_token: string, lease_until: string, attempt: int, payload: array<string, mixed>, printer: array<string, mixed>, rerouted_from: ?string}> */
    public function lease(int $max): array;

    /**
     * @param  array{lease_token: string, result: string, error?: ?string, retryable?: bool}  $body
     * @return array<string, mixed>
     */
    public function ack(int $jobId, array $body): array;
}
