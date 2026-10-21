<?php

namespace Tests\Feature\Meeting;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneMeetingAudioTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_converted_mp3_is_deleted_and_reference_is_cleared(): void
    {
        Storage::fake('local');

        $meeting = $this->meeting([
            'status' => 'done',
            'audio_path' => 'uploads/meetings/rapat-lama.mp3',
            'transcript' => 'Transkrip tetap ada.',
            'markdown' => '# Notulen tetap ada',
            'pdf_path' => 'pdfs/mom-1.pdf',
        ]);
        $this->oldFile('uploads/meetings/rapat-lama.mp3');

        $this->artisan('mom:prune-meeting-audio')->assertSuccessful();

        Storage::disk('local')->assertMissing('uploads/meetings/rapat-lama.mp3');
        $meeting->refresh();

        $this->assertNull($meeting->audio_path);
        $this->assertSame('Transkrip tetap ada.', $meeting->transcript);
        $this->assertSame('# Notulen tetap ada', $meeting->markdown);
        $this->assertSame('pdfs/mom-1.pdf', $meeting->pdf_path);
    }

    public function test_recent_mp3_is_kept(): void
    {
        Storage::fake('local');

        $meeting = $this->meeting([
            'status' => 'done',
            'audio_path' => 'uploads/meetings/rapat-baru.mp3',
        ]);
        Storage::disk('local')->put('uploads/meetings/rapat-baru.mp3', 'mp3');

        $this->artisan('mom:prune-meeting-audio')->assertSuccessful();

        Storage::disk('local')->assertExists('uploads/meetings/rapat-baru.mp3');
        $this->assertSame('uploads/meetings/rapat-baru.mp3', $meeting->refresh()->audio_path);
    }

    public function test_old_mp3_of_meeting_still_processing_is_kept(): void
    {
        Storage::fake('local');

        $meeting = $this->meeting([
            'status' => 'transcribing',
            'audio_path' => 'uploads/meetings/sedang-diproses.mp3',
        ]);
        $this->oldFile('uploads/meetings/sedang-diproses.mp3');

        $this->artisan('mom:prune-meeting-audio')->assertSuccessful();

        Storage::disk('local')->assertExists('uploads/meetings/sedang-diproses.mp3');
        $this->assertSame('uploads/meetings/sedang-diproses.mp3', $meeting->refresh()->audio_path);
    }

    public function test_old_unreferenced_mp3_is_removed(): void
    {
        Storage::fake('local');
        $this->oldFile('uploads/meetings/yatim.mp3');

        $this->artisan('mom:prune-meeting-audio')->assertSuccessful();

        Storage::disk('local')->assertMissing('uploads/meetings/yatim.mp3');
    }

    public function test_old_wav_is_not_touched_by_mp3_retention(): void
    {
        Storage::fake('local');
        $this->oldFile('uploads/meetings/sumber.wav');

        $this->artisan('mom:prune-meeting-audio')->assertSuccessful();

        Storage::disk('local')->assertExists('uploads/meetings/sumber.wav');
    }

    public function test_dry_run_does_not_delete_old_mp3(): void
    {
        Storage::fake('local');
        $meeting = $this->meeting([
            'status' => 'done',
            'audio_path' => 'uploads/meetings/rapat-lama.mp3',
        ]);
        $this->oldFile('uploads/meetings/rapat-lama.mp3');

        $this->artisan('mom:prune-meeting-audio', ['--dry-run' => true])->assertSuccessful();

        Storage::disk('local')->assertExists('uploads/meetings/rapat-lama.mp3');
        $this->assertSame('uploads/meetings/rapat-lama.mp3', $meeting->refresh()->audio_path);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function meeting(array $attributes): Meeting
    {
        return Meeting::factory()
            ->for(User::factory()->create())
            ->create($attributes);
    }

    private function oldFile(string $path): void
    {
        Storage::disk('local')->put($path, 'audio');
        touch(
            Storage::disk('local')->path($path),
            now()->subDays(120)->getTimestamp(),
        );
    }
}
