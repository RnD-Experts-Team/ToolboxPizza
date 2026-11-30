<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One thing on the calendar: a plain event, a task, or a reminder (`type`).
 *
 * A task also has a CalendarTask row and one CalendarTaskAssignment per store;
 * a reminder also has a CalendarReminder row. CalendarEventController creates
 * them together, so `type = task` always means the task row exists.
 *
 * `scope` — who it is for: `custom` the chosen stores, `public` every store
 * there was when it was made, `private` only its creator (no stores), `people`
 * the chosen people (CalendarEventPerson, no stores).
 */
class CalendarEvent extends Model
{
    public const TYPES = ['event', 'task', 'reminder'];

    public const SCOPES = ['custom', 'public', 'private', 'people'];

    protected $fillable = [
        'type', 'title', 'description', 'category', 'calendar_type_id', 'priority', 'scope',
        'date', 'start_time', 'end_time', 'link', 'created_by', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function task(): HasOne
    {
        return $this->hasOne(CalendarTask::class);
    }

    public function reminder(): HasOne
    {
        return $this->hasOne(CalendarReminder::class);
    }

    /** The stores it shows in (events and tasks). */
    public function stores(): HasMany
    {
        return $this->hasMany(CalendarEventStore::class);
    }

    /** Its "Type" from the list — a deleted one too, so old events keep the name. */
    public function calendarType(): BelongsTo
    {
        return $this->belongsTo(CalendarType::class)->withTrashed();
    }

    /** What the calendar shows as its type: the list's name, else an older event's free text. */
    public function typeName(): ?string
    {
        return $this->calendar_type_id ? $this->calendarType?->name : $this->category;
    }

    /** The people it is for (scope = people). */
    public function people(): HasMany
    {
        return $this->hasMany(CalendarEventPerson::class);
    }

    public function isForPeople(): bool
    {
        return $this->scope === 'people';
    }

    /** The creator, or one of its people. */
    public function involves(int $userId): bool
    {
        return (int) $this->created_by === $userId
            || ($this->isForPeople() && $this->people()->where('user_id', $userId)->exists());
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isPrivate(): bool
    {
        return $this->scope === 'private';
    }
}
