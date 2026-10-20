<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu upaya mentranskripsi satu file audio untuk satu meeting.
 *
 * Identitas run adalah `run_id` (UUID v4) yang juga menjadi nama direktori
 * chunk di storage. Lihat docs/adr/0002-identitas-run-chunk-dan-state.md.
 */
#[Fillable([
    'run_id',
    'meeting_id',
    'status',
    'follow_up',
    'source_audio_path',
    'total_chunks',
    'completed_chunks',
    'error_message',
    'started_at',
    'finished_at',
])]
class TranscriptionRun extends Model
{
    public const string STATUS_PENDING = 'pending';

    public const string STATUS_PROCESSING = 'processing';

    public const string STATUS_SUCCEEDED = 'succeeded';

    public const string STATUS_FAILED = 'failed';

    public const string STATUS_SUPERSEDED = 'superseded';

    /** Lanjut ke generasi MoM setelah transkripsi selesai. */
    public const string FOLLOW_UP_NONE = 'none';

    public const string FOLLOW_UP_GENERATE = 'generate';

    protected $table = 'meeting_transcription_runs';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'total_chunks' => 'integer',
            'completed_chunks' => 'integer',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(TranscriptionChunk::class, 'run_id', 'run_id');
    }
}
