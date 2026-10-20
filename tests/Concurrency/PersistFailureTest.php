<?php

namespace Tests\Concurrency;

use App\Jobs\FinalizeMeetingTranscript;
use App\Jobs\TranscribeMeetingChunk;
use App\Models\AiSetting;
use App\Models\Meeting;
use App\Models\TranscriptionChunk;
use App\Models\TranscriptionRun;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Verifikasi perilaku saat persist gagal di tengah jalan.
 *
 * Skenario:
 * 1. Penyimpanan chunk ke database gagal → chunk tidak boleh dianggap sukses,
 *    dan retry harus memulihkannya.
 * 2. Penyimpanan transcript meeting gagal → transcript tidak boleh tertulis
 *    sebagian; finalizer harus idempoten saat dijalankan ulang.
 * 3. Penyimpanan file chunk gagal (disk penuh) → job harus gagal dengan pesan
 *    yang jelas, bukan diam-diam.
 *
 * Memerlukan MySQL sungguhan karena memakai trigger untuk menyimulasikan
 * kegagalan write. Jalankan dengan MOE_CONCURRENCY=1.
 */
class PersistFailureTest extends TestCase
{
    private const string VERIFY_DATABASE = 'mom_app_concurrency';

    private static string $providerBase = '';

    /** @var resource|null */
    private static $providerProcess = null;

    /** @var array<int, resource> */
    private static array $workerProcesses = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (trim((string) getenv('MOE_CONCURRENCY')) !== '1') {
            $this->markTestSkipped('Set MOE_CONCURRENCY=1 untuk menjalankan verifikasi kegagalan persist.');
        }

        $this->useVerifyDatabase();
        $this->migrateVerifyDatabase();
        $this->startMockProvider();
    }

    protected function tearDown(): void
    {
        $this->dropTriggers();
        self::stopWorkers();
        self::stopMockProvider();

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::stopWorkers();
        self::stopMockProvider();

        parent::tearDownAfterClass();
    }

    #[Test]
    public function test_chunk_persist_failure_keeps_chunk_unsuccessful(): void
    {
        $run = $this->seedRun(1);

        // Penyimpanan hasil chunk ke database gagal.
        $this->addFailingTrigger('meeting_transcription_chunks', 'succeeded', 'chunk_persist_boom');

        $thrown = null;

        try {
            (new TranscribeMeetingChunk($run['run_id'], 1))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull(
            $thrown,
            'Kegagalan persist harus dilempar agar job dicoba ulang oleh queue.',
        );

        $chunk = TranscriptionChunk::where('run_id', $run['run_id'])->firstOrFail();

        $this->assertNotSame(
            TranscriptionChunk::STATUS_SUCCEEDED,
            $chunk->status,
            'Chunk tidak boleh berstatus sukses bila transkripnya gagal disimpan.',
        );
        $this->assertNull($chunk->transcript);
        $this->assertSame(
            TranscriptionChunk::STATUS_PENDING,
            $chunk->status,
            'Klaim harus dilepas agar chunk dapat dicoba ulang.',
        );

        $meeting = Meeting::find($run['meeting_id']);

        $this->assertNotSame('done', $meeting->status);
        $this->assertNotSame('draft', $meeting->status);
    }

    #[Test]
    public function test_chunk_recovers_after_persist_failure_is_fixed(): void
    {
        $run = $this->seedRun(1);

        $this->addFailingTrigger('meeting_transcription_chunks', 'succeeded', 'chunk_persist_boom');

        try {
            (new TranscribeMeetingChunk($run['run_id'], 1))->handle();
        } catch (\Throwable) {
            // Kegagalan persist diharapkan.
        }

        $chunk = TranscriptionChunk::where('run_id', $run['run_id'])->firstOrFail();

        $this->assertNotSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunk->status);

        // Kegagalan diperbaiki: piece yang sama dicoba ulang.
        $this->dropTriggers();

        TranscribeMeetingChunk::dispatch($run['run_id'], 1);

        $this->runWorkers(1);
        $this->waitForChunksSettled($run['run_id']);
        $this->waitForRunSettled($run['run_id']);

        $chunk->refresh();

        $this->assertSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunk->status);
        $this->assertNotNull($chunk->transcript);

        $meeting = Meeting::find($run['meeting_id']);

        $this->assertSame('draft', $meeting->status);
        $this->assertSame($chunk->transcript, $meeting->transcript);
    }

    #[Test]
    public function test_finalizer_persist_failure_leaves_no_partial_transcript(): void
    {
        $run = $this->seedRun(1);

        TranscriptionChunk::where('run_id', $run['run_id'])
            ->where('chunk_index', 1)
            ->update([
                'status' => TranscriptionChunk::STATUS_SUCCEEDED,
                'transcript' => 'Transkrip lengkap',
            ]);

        // Penyimpanan transcript ke tabel meetings gagal.
        $this->addFailingTrigger('meetings', 'draft', 'meeting_persist_boom');

        $thrown = null;

        try {
            (new FinalizeMeetingTranscript($run['run_id']))->handle();
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull(
            $thrown,
            'Kegagalan persist harus dilempar agar job dicoba ulang oleh queue.',
        );

        $meeting = Meeting::find($run['meeting_id']);

        $this->assertNull(
            $meeting->transcript,
            'Transcript tidak boleh tertulis sebagian saat penyimpanan gagal.',
        );

        $runModel = TranscriptionRun::where('run_id', $run['run_id'])->firstOrFail();

        $this->assertNotSame(
            TranscriptionRun::STATUS_SUCCEEDED,
            $runModel->status,
            'Run tidak boleh sukses bila transcript meeting gagal disimpan.',
        );

        // Finalizer dijalankan ulang setelah kegagalan diperbaiki.
        $this->dropTriggers();

        (new FinalizeMeetingTranscript($run['run_id']))->handle();

        $meeting->refresh();
        $runModel->refresh();

        $this->assertSame('Transkrip lengkap', $meeting->transcript);
        $this->assertSame('draft', $meeting->status);
        $this->assertSame(TranscriptionRun::STATUS_SUCCEEDED, $runModel->status);
    }

    #[Test]
    public function test_missing_chunk_file_fails_with_clear_message(): void
    {
        $run = $this->seedRun(1);

        $chunk = TranscriptionChunk::where('run_id', $run['run_id'])->firstOrFail();

        // Berkas chunk dihapus (mis. storage penuh atau sweep keliru).
        Storage::disk('local')->delete((string) $chunk->path);

        $job = new TranscribeMeetingChunk($run['run_id'], 1);
        $job->handle();

        $chunk->refresh();

        $this->assertSame(TranscriptionChunk::STATUS_FAILED, $chunk->status);
        $this->assertStringContainsString(
            'tidak ditemukan',
            (string) $chunk->error_message,
            'Pesan harus menjelaskan bahwa berkas bagian audio hilang.',
        );
    }

    /**
     * @return array{run_id: string, meeting_id: int, chunks: list<int>}
     */
    private function seedRun(int $chunkCount): array
    {
        $user = User::factory()->create();

        AiSetting::forUser($user)->update([
            'provider_chat' => 'kustom',
            'base_url' => self::$providerBase.'/v1',
            'stt_base_url' => self::$providerBase.'/v1',
            'api_key' => 'sk-test-1234ABCD',
            'stt_api_key' => 'sk-test-1234ABCD',
            'chat_model' => 'mock-model',
            'stt_model' => 'mock-model',
        ]);

        $meeting = Meeting::factory()->for($user)->create([
            'transcript' => null,
            'status' => 'queued',
        ]);

        $runId = (string) Str::uuid();

        TranscriptionRun::create([
            'run_id' => $runId,
            'meeting_id' => $meeting->id,
            'status' => TranscriptionRun::STATUS_PROCESSING,
            'follow_up' => TranscriptionRun::FOLLOW_UP_NONE,
            'total_chunks' => $chunkCount,
            'completed_chunks' => 0,
        ]);

        $indexes = [];

        for ($index = 1; $index <= $chunkCount; $index++) {
            $relative = "chunks/{$runId}/seg_{$index}.mp3";
            Storage::disk('local')->put($relative, 'seg-'.$index);

            TranscriptionChunk::create([
                'run_id' => $runId,
                'chunk_index' => $index,
                'status' => TranscriptionChunk::STATUS_PENDING,
                'path' => $relative,
            ]);

            $indexes[] = $index;
        }

        return ['run_id' => $runId, 'meeting_id' => $meeting->id, 'chunks' => $indexes];
    }

    /**
     * Trigger yang membuat UPDATE ke status tertentu gagal.
     */
    private function addFailingTrigger(string $table, string $failingStatus, string $name): void
    {
        $sql = sprintf(
            "CREATE TRIGGER %s BEFORE UPDATE ON %s FOR EACH ROW BEGIN IF NEW.status = '%s' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated persist failure'; END IF; END",
            $name,
            $table,
            $failingStatus,
        );

        DB::unprepared($sql);
    }

    private function dropTriggers(): void
    {
        foreach (['chunk_persist_boom', 'meeting_persist_boom'] as $trigger) {
            try {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            } catch (\Throwable) {
                // Trigger mungkin tidak pernah dibuat.
            }
        }
    }

    private function useVerifyDatabase(): void
    {
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => '3306',
            'database.connections.mysql.database' => self::VERIFY_DATABASE,
            'database.connections.mysql.username' => 'root',
            'database.connections.mysql.password' => '',
            'queue.default' => 'database',
        ]);

        DB::purge();
    }

    private function migrateVerifyDatabase(): void
    {
        $this->artisan('migrate:fresh', ['--database' => 'mysql', '--force' => true])->run();

        DB::purge();
    }

    private function providerDir(): string
    {
        return __DIR__.'/support';
    }

    private function startMockProvider(): void
    {
        @unlink($this->providerDir().'/counter.txt');
        @unlink($this->providerDir().'/slow');

        $port = 22000 + (int) (getmypid() % 500);

        $descriptors = [1 => ['file', $this->providerDir().'/provider.log', 'a'], 2 => ['file', $this->providerDir().'/provider.log', 'a']];

        self::$providerProcess = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $this->providerDir().'/mock-provider.php'],
            $descriptors,
            $pipes,
            base_path(),
            $this->workerEnv(),
        );

        self::$providerBase = "http://127.0.0.1:{$port}";

        $this->waitForProviderReady();
    }

    private static function stopMockProvider(): void
    {
        self::terminateProcess(self::$providerProcess);
        self::$providerProcess = null;
    }

    private static function terminateProcess(mixed $process): void
    {
        if (! is_resource($process)) {
            return;
        }

        $status = proc_get_status($process);

        if (DIRECTORY_SEPARATOR === '\\' && ($status['pid'] ?? 0) > 0) {
            @exec('taskkill /F /T /PID '.(int) $status['pid'].' 2>nul');
        }

        @proc_terminate($process);
        @proc_close($process);
    }

    private function waitForProviderReady(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', (int) parse_url(self::$providerBase, PHP_URL_PORT), $errno, $errstr, 0.2);

            if (is_resource($socket)) {
                fclose($socket);

                return;
            }

            usleep(100_000);
        }

        $this->fail('Mock provider tidak siap.');
    }

    /**
     * @return array<string, string>
     */
    private function workerEnv(): array
    {
        $env = getenv();

        $env['DB_CONNECTION'] = 'mysql';
        $env['DB_DATABASE'] = self::VERIFY_DATABASE;
        $env['DB_HOST'] = '127.0.0.1';
        $env['DB_PORT'] = '3306';
        $env['DB_USERNAME'] = 'root';
        $env['DB_PASSWORD'] = '';
        $env['QUEUE_CONNECTION'] = 'database';
        $env['APP_ENV'] = 'local';

        return $env;
    }

    private function runWorkers(int $count): void
    {
        self::stopWorkers();

        for ($i = 0; $i < $count; $i++) {
            $descriptors = [
                1 => ['file', $this->providerDir()."/persist-worker-{$i}.log", 'a'],
                2 => ['file', $this->providerDir()."/persist-worker-{$i}.log", 'a'],
            ];

            $process = proc_open(
                [
                    PHP_BINARY, 'artisan', 'queue:work', 'database',
                    '--queue=transcribe', '--tries=3', '--timeout=60', '--sleep=1', '--no-interaction',
                ],
                $descriptors,
                $pipes,
                base_path(),
                $this->workerEnv(),
            );

            if (is_resource($process)) {
                self::$workerProcesses[] = $process;
            }
        }

        usleep(800_000);
    }

    private static function stopWorkers(): void
    {
        foreach (self::$workerProcesses as $process) {
            self::terminateProcess($process);
        }

        self::$workerProcesses = [];
    }

    /**
     * Tunggu sampai worker selesai memproses antrean (tidak ada job available).
     */
    private function waitForWorkerIdle(int $timeoutSeconds = 60): void
    {
        $deadline = time() + $timeoutSeconds;

        while (time() < $deadline) {
            $available = DB::table('jobs')->whereNull('reserved_at')->count();

            if ($available === 0) {
                usleep(500_000);

                if (DB::table('jobs')->whereNull('reserved_at')->count() === 0) {
                    return;
                }
            }

            usleep(200_000);
        }
    }

    private function waitForChunksSettled(string $runId, int $timeoutSeconds = 60): void
    {
        $deadline = time() + $timeoutSeconds;

        while (time() < $deadline) {
            $pending = TranscriptionChunk::query()
                ->where('run_id', $runId)
                ->whereIn('status', [
                    TranscriptionChunk::STATUS_PENDING,
                    TranscriptionChunk::STATUS_PROCESSING,
                ])
                ->count();

            if ($pending === 0) {
                return;
            }

            usleep(200_000);
        }

        $this->fail('Chunk tidak mencapai status terminal dalam batas waktu.');
    }

    private function waitForRunSettled(string $runId, int $timeoutSeconds = 60): void
    {
        $deadline = time() + $timeoutSeconds;

        while (time() < $deadline) {
            $status = TranscriptionRun::query()->where('run_id', $runId)->value('status');

            if (in_array($status, [
                TranscriptionRun::STATUS_SUCCEEDED,
                TranscriptionRun::STATUS_FAILED,
                TranscriptionRun::STATUS_SUPERSEDED,
            ], true)) {
                return;
            }

            usleep(200_000);
        }

        $this->fail('Run tidak mencapai status terminal dalam batas waktu.');
    }
}
