<?php

namespace Tests\Unit;

use App\Services\AudioTranscriber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AudioTranscriberTest extends TestCase
{
    /**
     * Limit unggah OpenRouter dan sebagian besar provider kompatibel OpenAI.
     */
    private const int PROVIDER_MAX_BYTES = 25000000;

    #[Test]
    public function test_inline_threshold_is_below_provider_limit(): void
    {
        $this->assertLessThan(
            self::PROVIDER_MAX_BYTES,
            AudioTranscriber::INLINE_MAX_BYTES,
            'Ambang inline harus di bawah limit unggah provider, jika tidak berkas ditolak HTTP 413.',
        );
    }

    #[Test]
    public function test_inline_threshold_allows_reasonable_audio(): void
    {
        // 24 MB cukup untuk ~50 menit MP3 64 kbps atau ~6 menit WAV stereo.
        $this->assertGreaterThan(20 * 1000000, AudioTranscriber::INLINE_MAX_BYTES);
    }
}
