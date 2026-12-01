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

    /** @return array<string, mixed> the offline snapshot (users, devices, tables, menu prices, printers, open orders) */
    public function snapshot(): array;

    /**
     * Sends offline operations, oldest first. Returns one result per operation the cloud processed.
     *
     * @param  list<array<string, mixed>>  $operations
     * @param  array{pending: int, failed: int, oldest_date: ?string}  $stats
     * @return list<array{op_id: string, status: string, conflict?: ?string, message?: ?string}>
     */
    public function pushOperations(array $operations, array $stats): array;
}
