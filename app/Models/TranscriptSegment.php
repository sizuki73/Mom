<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu segmen transkrip dengan posisi waktunya pada audio meeting.
 *
 * `start_ms`/`end_ms` nullable: transkrip dari provider yang tidak
 * mengembalikan timestamp tetap tersimpan sebagai satu segmen tanpa waktu.
 */
#[Fillable([
    'meeting_id',
    'run_id',
    'seq',
    'start_ms',
    'end_ms',
    'text',
    'speaker',
])]
class TranscriptSegment extends Model
{
    protected $table = 'meeting_transcript_segments';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'start_ms' => 'integer',
            'end_ms' => 'integer',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }
}
