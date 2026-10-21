<?php

namespace App\Models;

use Database\Factories\MeetingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'title',
    'meeting_date',
    'location',
    'leader',
    'notetaker',
    'participants',
    'agenda',
    'start_time',
    'end_time',
    'duration',
    'audio_path',
    'audio_source_path',
    'follow_up',
    'transcript',
    'markdown',
    'pdf_path',
    'status',
    'error_message',
    'progress_note',
    'progress_percent',
])]
class Meeting extends Model
{
    /** @use HasFactory<MeetingFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meeting_date' => 'date:Y-m-d',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Admin sees every meeting; regular users only their own.
     */
    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->user_id === $user->id;
    }
}
