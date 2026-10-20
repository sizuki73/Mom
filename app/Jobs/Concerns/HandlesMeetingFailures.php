<?php

namespace App\Jobs\Concerns;

use App\Exceptions\NineRouterException;
use App\Models\Meeting;
use App\Services\ProviderErrorClassifier;
use Closure;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

trait HandlesMeetingFailures
{
    /**
     * Jalankan inti job dengan backup exception: kegagalan koneksi dan error
     * HTTP transient dilempar kembali (biar queue mencoba ulang), error
     * permanen langsung menandai meeting failed.
     *
     * @param  Closure(Meeting): void  $callback
     */
    protected function runPipeline(Meeting $meeting, Closure $callback): void
    {
        try {
            $callback($meeting);
        } catch (GuzzleConnectException|ConnectionException $e) {
            throw $e;
        } catch (NineRouterException $e) {
            if ($this->isConnectionFailure($e) || $this->isTransientFailure($e)) {
                throw $e;
            }

            $meeting->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        } catch (\RuntimeException $e) {
            $meeting->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Exception koneksi (termasuk yang sudah dibungkus NineRouterClient).
     * Pesan koneksi memakai pola `Koneksi ke {label} gagal — periksa Base URL & API Key.`
     * sehingga cocok untuk label provider apa pun.
     */
    protected function isConnectionFailure(Throwable $exception): bool
    {
        $message = $exception->getMessage();

        if (str_starts_with($message, 'Koneksi ke ') && str_ends_with($message, 'periksa Base URL & API Key.')) {
            return true;
        }

        for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if ($previous instanceof GuzzleConnectException || $previous instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }

    /**
     * Error HTTP transient (429, 5xx, dan sejenisnya) layak dicoba ulang.
     * Lihat docs/adr/0004-klasifikasi-error-dan-kebijakan-retry.md.
     */
    protected function isTransientFailure(Throwable $exception): bool
    {
        if (! $exception instanceof NineRouterException) {
            return false;
        }

        return ProviderErrorClassifier::isTransient($exception->status);
    }

    /**
     * Callback bila job gagal total (percobaan retry habis / exception tak tertangani).
     * Pesan selalu dalam bahasa Indonesia agar mudah dipahami pengguna.
     */
    public function failed(?Throwable $e): void
    {
        Meeting::query()->whereKey($this->meetingId)->update([
            'status' => 'failed',
            'error_message' => $this->finalFailureMessage($e),
        ]);
    }

    private function finalFailureMessage(?Throwable $e): string
    {
        if ($e === null) {
            return 'Proses gagal total — coba lagi.';
        }

        if ($this->isConnectionFailure($e)) {
            return 'Koneksi ke layanan AI gagal terus-menerus — periksa jaringan, Base URL & API Key, lalu coba lagi.';
        }

        if ($this->isTransientFailure($e)) {
            return 'Layanan AI sedang bermasalah atau membatasi permintaan — beberapa percobaan sudah dicoba, coba lagi beberapa saat lagi.';
        }

        if (str_contains(strtolower($e->getMessage()), 'timed out')) {
            return 'Proses melebihi batas waktu 2 jam — audio mungkin terlalu panjang, potong file lalu coba lagi.';
        }

        if ($e instanceof NineRouterException) {
            return $e->getMessage();
        }

        if ($e instanceof \RuntimeException) {
            return $e->getMessage();
        }

        return 'Proses gagal total — coba lagi.';
    }
}
