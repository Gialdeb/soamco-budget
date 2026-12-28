<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecurringEntryPeriod extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'ended_at' => 'immutable_datetime', 'terms' => 'array', 'sequence_offset' => 'integer'];
    }

    public function recurringEntry(): BelongsTo
    {
        return $this->belongsTo(RecurringEntry::class);
    }

    /** Kinds whose terms and start date drive generation instead of the plan's own. */
    public const OWN_SCHEDULE_KINDS = ['reactivated', 'rescheduled'];

    public function hasOwnSchedule(): bool
    {
        return in_array($this->kind, self::OWN_SCHEDULE_KINDS, true);
    }
}
