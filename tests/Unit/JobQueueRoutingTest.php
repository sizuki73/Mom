<?php

namespace Tests\Unit;

use App\Jobs\GenerateMeetingMinutes;
use App\Jobs\TranscribeMeetingAudio;
use PHPUnit\Framework\TestCase;

class JobQueueRoutingTest extends TestCase
{
    public function test_transkripsi_audio_masuk_antrean_transcribe(): void
    {
        $job = new TranscribeMeetingAudio(1);

        $this->assertSame('transcribe', $job->queue);
        $this->assertSame(7200, $job->timeout);
    }

    public function test_generate_mom_masuk_antrean_generate(): void
    {
        $job = new GenerateMeetingMinutes(1);

        $this->assertSame('generate', $job->queue);
        $this->assertSame(7200, $job->timeout);
    }
}
