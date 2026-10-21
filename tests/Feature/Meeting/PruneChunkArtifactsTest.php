<?php

namespace Tests\Feature\Meeting;

use App\Models\Meeting;
use App\Models\TranscriptionRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PruneChunkArtifactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_orphan_directory_without_run_is_removed(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('chunks/orphan-run/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertMissing('chunks/orphan-run');
    }

    public function test_directory_of_succeeded_run_is_removed(): void
    {
        Storage::fake('local');
        $run = $this->createRun('succeeded');
        Storage::disk('local')->put('chunks/'.$run->run_id.'/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertMissing('chunks/'.$run->run_id);
    }

    public function test_directory_of_superseded_run_is_removed(): void
    {
        Storage::fake('local');
        $run = $this->createRun('superseded');
        Storage::disk('local')->put('chunks/'.$run->run_id.'/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertMissing('chunks/'.$run->run_id);
    }

    public function test_directory_of_failed_run_is_kept_until_threshold(): void
    {
        Storage::fake('local');
        $run = $this->createRun('failed');
        Storage::disk('local')->put('chunks/'.$run->run_id.'/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertExists('chunks/'.$run->run_id);
    }

    public function test_directory_of_old_failed_run_is_removed(): void
    {
        Storage::fake('local');
        $run = $this->createRun('failed');
        Storage::disk('local')->put('chunks/'.$run->run_id.'/seg_001.mp3', 'seg');

        TranscriptionRun::where('run_id', $run->run_id)
            ->update(['updated_at' => now()->subDays(30)]);

        $this->artisan('mom:prune-chunk-artifacts', ['--older-than-days' => 7])->assertSuccessful();

        Storage::disk('local')->assertMissing('chunks/'.$run->run_id);
    }

    public function test_directory_of_active_run_is_never_removed(): void
    {
        Storage::fake('local');

        foreach (['pending', 'processing'] as $status) {
            $run = $this->createRun($status);
            Storage::disk('local')->put('chunks/'.$run->run_id.'/seg_001.mp3', 'seg');
        }

        $this->artisan('mom:prune-chunk-artifacts', ['--older-than-days' => 0])->assertSuccessful();

        foreach (['pending', 'processing'] as $status) {
            $run = TranscriptionRun::where('status', $status)->firstOrFail();
            Storage::disk('local')->assertExists('chunks/'.$run->run_id);
        }
    }

    public function test_dry_run_does_not_delete_anything(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('chunks/orphan-run/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts', ['--dry-run' => true])->assertSuccessful();

        Storage::disk('local')->assertExists('chunks/orphan-run');
    }

    public function test_stale_staging_upload_is_removed_but_fresh_is_kept(): void
    {
        Storage::fake('local');
        $stale = 'uploads/staging/1-lama.part';
        $fresh = 'uploads/staging/1-baru.part';
        Storage::disk('local')->put($stale, 'x');
        Storage::disk('local')->put($fresh, 'x');
        touch(Storage::disk('local')->path($stale), now()->subHours(48)->getTimestamp());

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertMissing($stale);
        Storage::disk('local')->assertExists($fresh);
    }

    public function test_dry_run_keeps_stale_staging_upload(): void
    {
        Storage::fake('local');
        $stale = 'uploads/staging/1-lama.part';
        Storage::disk('local')->put($stale, 'x');
        touch(Storage::disk('local')->path($stale), now()->subHours(48)->getTimestamp());

        $this->artisan('mom:prune-chunk-artifacts', ['--dry-run' => true])->assertSuccessful();

        Storage::disk('local')->assertExists($stale);
    }

    public function test_command_is_idempotent(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('chunks/orphan-run/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();
        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertMissing('chunks/orphan-run');
    }

    public function test_limit_stops_processing_after_max_directories(): void
    {
        Storage::fake('local');

        for ($i = 1; $i <= 3; $i++) {
            Storage::disk('local')->put("chunks/orphan-{$i}/seg_001.mp3", 'seg');
        }

        $this->artisan('mom:prune-chunk-artifacts', ['--limit' => 1])->assertSuccessful();

        $remaining = 0;

        foreach (Storage::disk('local')->directories('chunks') as $directory) {
            $remaining++;
        }

        $this->assertSame(2, $remaining, 'Hanya satu direktori yang boleh diproses per eksekusi.');
    }

    public function test_files_outside_chunks_are_not_touched(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('uploads/meetings/keep.mp3', 'audio');
        Storage::disk('local')->put('pdfs/mom-1.pdf', '%PDF');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        Storage::disk('local')->assertExists('uploads/meetings/keep.mp3');
        Storage::disk('local')->assertExists('pdfs/mom-1.pdf');
    }

    public function test_run_rows_are_never_deleted(): void
    {
        Storage::fake('local');
        $run = $this->createRun('succeeded');
        Storage::disk('local')->put('chunks/'.$run->run_id.'/seg_001.mp3', 'seg');

        $this->artisan('mom:prune-chunk-artifacts')->assertSuccessful();

        $this->assertDatabaseHas('meeting_transcription_runs', ['run_id' => $run->run_id]);
    }

    private function createRun(string $status): TranscriptionRun
    {
        $user = User::first() ?? User::factory()->create();
        $meeting = Meeting::factory()->for($user)->create();

        return TranscriptionRun::create([
            'run_id' => (string) Str::uuid(),
            'meeting_id' => $meeting->id,
            'status' => $status,
            'follow_up' => 'none',
            'total_chunks' => 1,
            'completed_chunks' => 0,
        ]);
    }
}
