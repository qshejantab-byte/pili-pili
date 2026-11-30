<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class AuditLogger
{
    public function __construct(private readonly Request $request) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>|null  $context
     */
    public function record(
        string $action,
        ?Model $entity = null,
        ?array $before = null,
        ?array $after = null,
        ?array $context = null,
        ?User $actor = null,
    ): AuditLog {
        // Only staff are actors. Requests from the print service (an Agent) are recorded with no user.
        $requester = $this->request->user();
        $actor ??= $requester instanceof User ? $requester : null;
        if ($requester instanceof Agent) {
            $context = [...($context ?? []), 'agent_id' => $requester->getKey()];
        }

        return AuditLog::create([
            'user_id' => $actor?->getKey(),
            'action' => $action,
            'entity_type' => $entity ? Str::snake(class_basename($entity)) : null,
            'entity_id' => $entity?->getKey(),
            'before' => $before,
            'after' => $after,
            'context' => $context,
            'ip' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 250, ''),
        ]);
    }
}
