<?php

namespace App\Services\Payments;

use App\Exceptions\PosConflict;
use App\Models\ReconciliationIncident;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Resolving a reconciliation incident records what a person found and did; it never changes money by itself.
 * Money is moved through the normal workflows (a reversal, a manual refund record, a new payment), and the
 * resolution note says which.
 */
final class Incidents
{
    public const RESOLUTIONS = ['refunded_outside', 'handled_in_pos', 'provider_corrected', 'no_action'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function resolve(User $actor, ReconciliationIncident $incident, string $resolution, string $note): ReconciliationIncident
    {
        return DB::transaction(function () use ($actor, $incident, $resolution, $note) {
            $incident = ReconciliationIncident::query()->lockForUpdate()->findOrFail($incident->id);
            if ($incident->status !== 'open') {
                throw PosConflict::because('incident_closed');
            }
            $incident->forceFill(['status' => 'resolved', 'resolution' => $resolution, 'resolution_note' => $note, 'resolved_by' => $actor->id, 'resolved_at' => now()])->save();
            $this->audit->record('payment.incident_resolved', $incident, ['status' => 'open'], ['status' => 'resolved', 'resolution' => $resolution, 'note' => $note],
                ['kind' => $incident->kind, 'payment_id' => $incident->payment_id], $actor);

            return $incident;
        });
    }
}
