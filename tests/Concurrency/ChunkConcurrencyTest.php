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
 * Verifikasi concurrency memakai MySQL sungguhan dan dua proses worker nyata.
 *
 * Suite utama memakai SQLite `:memory:` (satu koneksi, tanpa locking) dan
 * `QUEUE_CONNECTION=sync` (job berjalan inline), sehingga race antar worker
 * tidak bisa dibuktikan di sana.
 *
 * Test ini dilewati kecuali dijalankan dengan:
 *   MOE_CONCURRENCY=1 php artisan test --testsuite=Concurrency
 *
 * Butuh: MySQL lokal dengan hak membuat database, dan ekstensi PCNTL/proc_open.
 */
class ChunkConcurrencyTest extends TestCase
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
            $this->markTestSkipped('Set MOE_CONCURRENCY=1 untuk menjalankan verifikasi concurrency.');
        }

        $this->useVerifyDatabase();
        $this->migrateVerifyDatabase();
        $this->startMockProvider();
    }

    protected function tearDown(): void
    {
        self::stopWorkers();
        self::stopMockProvider();

        parent::tearDown();
    }

    /**
     * Jaring pengaman: proses worker/mock tidak boleh yatim bila test
     * dihentikan di tengah jalan.
     */
    public static function tearDownAfterClass(): void
    {
        self::stopWorkers();
        self::stopMockProvider();

        parent::tearDownAfterClass();
    }

    #[Test]
    public function test_duplicate_dispatch_produces_one_stt_call_per_chunk(): void
    {
        $run = $this->seedRun(3);

        // Setiap chunk didispatch dua kali + finalizer didispatch dua kali.
        foreach ($run['chunks'] as $index) {
            TranscribeMeetingChunk::dispatch($run['run_id'], $index);
            TranscribeMeetingChunk::dispatch($run['run_id'], $index);
        }

        FinalizeMeetingTranscript::dispatch($run['run_id']);
        FinalizeMeetingTranscript::dispatch($run['run_id']);

        $this->runWorkers(2);
        $this->waitForEmptyQueue();
        $this->waitForChunksSettled($run['run_id']);
        $this->waitForRunSettled($run['run_id']);

        $this->assertSame(3, $this->providerCallCount(), 'Setiap chunk hanya boleh diproses STT satu kali.');

        $chunks = TranscriptionChunk::where('run_id', $run['run_id'])->orderBy('chunk_index')->get();

        $this->assertCount(3, $chunks, 'Tidak boleh ada baris chunk ganda.');
        $this->assertSame([1, 2, 3], $chunks->pluck('chunk_index')->all());

        $expected = $chunks->pluck('transcript')->implode("\n");

        $meeting = Meeting::find($run['meeting_id']);

        $this->assertSame($expected, $meeting->transcript, 'Transcript harus tersusun menurut urutan chunk.');
        $this->assertSame('draft', $meeting->status);
        $this->assertSame(TranscriptionRun::STATUS_SUCCEEDED, TranscriptionRun::where('run_id', $run['run_id'])->value('status'));
    }

    #[Test]
    public function test_two_workers_never_claim_the_same_chunk(): void
    {
        $run = $this->seedRun(6);

        foreach ($run['chunks'] as $index) {
            TranscribeMeetingChunk::dispatch($run['run_id'], $index);
        }

        $this->runWorkers(2);
        $this->waitForEmptyQueue();
        $this->waitForChunksSettled($run['run_id']);
        $this->waitForRunSettled($run['run_id']);

        $this->assertSame(6, $this->providerCallCount());

        $chunks = TranscriptionChunk::where('run_id', $run['run_id'])->get();

        $this->assertSame(6, $chunks->count());

        foreach ($chunks as $chunk) {
            $this->assertSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunk->status);
            $this->assertSame(1, $chunk->attempts, 'Klaim harus berhasil tepat satu kali per chunk.');
        }
    }

    #[Test]
    public function test_killed_worker_leaves_recoverable_claim(): void
    {
        $run = $this->seedRun(1);

        // Mock provider menunda respons supaya worker bisa dibunuh saat request berjalan.
        file_put_contents($this->providerDir().'/slow', '10');

        TranscribeMeetingChunk::dispatch($run['run_id'], 1);

        $this->runWorkers(1);

        // Tunggu sampai provider menerima request, lalu bunuh worker mendadak.
        $this->waitForProviderCalls(1, 15);
        self::stopWorkers();

        $chunk = TranscriptionChunk::where('run_id', $run['run_id'])->firstOrFail();

        $this->assertSame(
            TranscriptionChunk::STATUS_PROCESSING,
            $chunk->status,
            'Worker yang mati meninggalkan klaim menggantung.',
        );
        $this->assertNull($chunk->transcript, 'Tidak ada hasil yang tersimpan sebelum worker mati.');
        $this->assertNotNull($chunk->claimed_at);

        @unlink($this->providerDir().'/slow');

        // Recovery menemukan klaim basi dan menjadwalkannya ulang.
        TranscriptionChunk::where('id', $chunk->id)->update(['claimed_at' => now()->subHours(2)]);

        $this->artisan('mom:recover-transcriptions', ['--stale-minutes' => 60])->assertSuccessful();

        $chunk->refresh();

        $this->assertSame(TranscriptionChunk::STATUS_PENDING, $chunk->status);
        $this->assertNull($chunk->claimed_at);

        $this->runWorkers(1);
        $this->waitForEmptyQueue();
        $this->waitForChunksSettled($run['run_id']);

        $chunk->refresh();

        $this->assertSame(TranscriptionChunk::STATUS_SUCCEEDED, $chunk->status);
        $this->assertNotNull($chunk->transcript);
        $this->assertSame(2, $chunk->attempts, 'Percobaan kedua dihitung pada klaim ulang.');
        $this->assertSame(
            2,
            $this->providerCallCount(),
            'Biaya provider terduplikasi setelah worker mati — risiko yang diakui pada ADR 0004.',
        );
    }

    /**
     * Tunggu sampai run mencapai status terminal (finalizer selesai).
     */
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

        $port = 21500 + (int) (getmypid() % 500);

        $descriptors = [1 => ['file', $this->providerDir().'/provider.log', 'a'], 2 => ['file', $this->providerDir().'/provider.log', 'a']];

        // Perintah berupa array agar proses php.exe yang langsung dijalankan
        // (bukan lewat cmd.exe) sehingga bisa dimatikan dengan rapi.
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

    /**
     * Matikan proses beserta turunannya (Windows killing cmd.exe tidak
     * menghentikan php.exe di bawahnya).
     */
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

    private function providerCallCount(): int
    {
        $file = $this->providerDir().'/counter.txt';

        if (! is_file($file)) {
            return 0;
        }

        return (int) file_get_contents($file);
    }

    private function waitForProviderCalls(int $expected, int $timeoutSeconds): void
    {
        $deadline = time() + $timeoutSeconds;

        while (time() < $deadline) {
            if ($this->providerCallCount() >= $expected) {
                return;
            }

            usleep(100_000);
        }

        $this->fail("Mock provider tidak menerima {$expected} panggilan dalam {$timeoutSeconds} detik.");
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
                1 => ['file', $this->providerDir()."/worker-{$i}.log", 'a'],
                2 => ['file', $this->providerDir()."/worker-{$i}.log", 'a'],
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

        // Beri waktu workerclaim pekerjaan.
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
     * Tunggu sampai tidak ada job yang masih tersedia.
     *
     * Job yang di-reserve worker yang mati tetap ada di tabel sampai
     * `retry_after` lapse; itu perilaku Laravel yang disengaja dan tidak
     * dihitung sebagai pekerjaan tertunda.
     */
    private function waitForEmptyQueue(int $timeoutSeconds = 60): void
    {
        $deadline = time() + $timeoutSeconds;

        while (time() < $deadline) {
            $available = DB::table('jobs')->whereNull('reserved_at')->count();

            if ($available === 0) {
                return;
            }

            usleep(200_000);
        }

        $this->fail('Antrean tidak kosong dalam batas waktu.');
    }

    /**
     * Tunggu sampai seluruh chunk sebuah run berada pada status terminal.
     */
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
}
