<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Unit kerja STT: satu segmen audio dalam satu run.
 *
 * Chunk adalah unit kerja, bukan arsip audio. Identitas chunk adalah pasangan
 * (run_id, chunk_index). Lihat docs/adr/0002-identitas-run-chunk-dan-state.md.
 */
#[Fillable([
    'run_id',
    'chunk_index',
    'status',
    'attempts',
    'claimed_at',
    'path',
    'transcript',
    'error_message',
    'started_at',
    'finished_at',
])]
class TranscriptionChunk extends Model
{
    public const string STATUS_PENDING = 'pending';

    public const string STATUS_PROCESSING = 'processing';

    public const string STATUS_SUCCEEDED = 'succeeded';

    public const string STATUS_FAILED = 'failed';

    protected $table = 'meeting_transcription_chunks';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'claimed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'attempts' => 'integer',
            'chunk_index' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(TranscriptionRun::class, 'run_id', 'run_id');
    }
}
