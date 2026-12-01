<?php

namespace Tests\Agent;

use PiliAgent\Cloud\CloudClient;
use PiliAgent\Cloud\CloudException;

/** A scripted cloud: hands out the queued lease answers, records results and heartbeats. */
final class FakeCloud implements CloudClient
{
    /** @var list<list<array<string, mixed>>> */
    public array $toLease = [];

    /** @var list<array{int, array<string, mixed>}> */
    public array $acks = [];

    /** @var list<array<string, mixed>> */
    public array $heartbeats = [];

    /** @var list<array<string, mixed>> */
    public array $printers = [];

    public int $ackFailures = 0;

    public bool $refuseAcks = false;

    public function heartbeat(array $report): array
    {
        $this->heartbeats[] = $report;

        return ['printers' => $this->printers];
    }

    public function lease(int $max): array
    {
        return array_shift($this->toLease) ?? [];
    }

    /** @var array<string, mixed>|null */
    public ?array $snapshotData = null;

    /** @var list<list<array<string, mixed>>> every batch of offline operations received */
    public array $pushed = [];

    /** @var (callable(array): array)|null decides the answer for one operation (default: applied) */
    public $answer = null;

    public bool $offline = false;

    public function snapshot(): array
    {
        if ($this->offline || $this->snapshotData === null) {
            throw new CloudException('network: could not resolve host');
        }

        return $this->snapshotData;
    }

    public function pushOperations(array $operations, array $stats): array
    {
        if ($this->offline) {
            throw new CloudException('network: could not resolve host');
        }
        $this->pushed[] = $operations;

        return array_map(fn ($op) => $this->answer ? ($this->answer)($op) : ['op_id' => $op['op_id'], 'status' => 'applied'], $operations);
    }

    public function ack(int $jobId, array $body): array
    {
        if ($this->ackFailures > 0) {
            $this->ackFailures--;
            throw new CloudException('network: connection reset');
        }
        if ($this->refuseAcks) {
            throw new CloudException('lease lost', 409, 'lease_lost');
        }
        $this->acks[] = [$jobId, $body];

        return ['status' => $body['result']];
    }
}
