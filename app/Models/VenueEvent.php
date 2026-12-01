<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An event (a match night, a concert…) during which its price rules apply. Times are venue wall-clock time. */
#[Fillable(['name', 'starts_at', 'ends_at', 'note', 'active', 'created_by'])]
class VenueEvent extends Model
{
    protected $table = 'events';

    protected $hidden = ['updated_at'];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'active' => 'boolean'];
    }

    public function rules(): HasMany
    {
        return $this->hasMany(PriceRule::class, 'event_id');
    }

    /** Half-open: the event covers starts_at ≤ t < ends_at. */
    public function covers(CarbonInterface $local): bool
    {
        return $this->active && $local->gte($this->starts_at) && $local->lt($this->ends_at);
    }

    public function status(CarbonInterface $now): string
    {
        return match (true) {
            ! $this->active => 'disabled',
            $now->lt($this->starts_at) => 'upcoming',
            $now->gte($this->ends_at) => 'ended',
            default => 'live',
        };
    }
}
