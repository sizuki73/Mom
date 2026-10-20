<?php

/*
 * Mock provider OpenAI-compatible untuk verifikasi concurrency.
 *
 * - `POST /v1/audio/transcriptions` → menambah penghitung pada file counter,
 *   lalu membalas {"text": "Bagian N"}.
 * - Bila file `slow` ada di direktori yang sama, server menunda respons
 *   beberapa detik sehingga worker bisa dibunuh saat permintaan berjalan.
 * - `GET /v1/models` → daftar model dummy.
 *
 * Dipakai oleh tests/Concurrency/ChunkConcurrencyTest.php.
 */

$dir = __DIR__;
$counterFile = $dir.'/counter.txt';
$slowFile = $dir.'/slow';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/v1/audio/transcriptions') {
    $handle = fopen($counterFile, 'c+');
    flock($handle, LOCK_EX);
    $count = (int) stream_get_contents($handle);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, (string) ($count + 1));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    if (is_file($slowFile)) {
        usleep((int) (file_get_contents($slowFile) ?: 5) * 1000 * 1000);
    }

    header('Content-Type: application/json');
    echo json_encode(['text' => 'Bagian '.($count + 1)]);

    return true;
}

if ($path === '/v1/models') {
    header('Content-Type: application/json');
    echo json_encode(['data' => [['id' => 'mock-model', 'object' => 'model']]]);

    return true;
}

http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['error' => ['message' => 'not found']]);

return true;
