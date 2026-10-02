<?php

namespace App\Jobs\Concerns;

use App\Exceptions\NineRouterException;
use App\Models\Meeting;
use App\Services\NineRouterClient;
use Closure;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

trait HandlesMeetingFailures
{
    /**
     * Jalankan inti job dengan backup exception: kegagalan koneksi di-rethrow
     * (biar retry), error HTTP 9Router langsung menandai meeting failed.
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
            if ($this->isConnectionFailure($e)) {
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
     */
    protected function isConnectionFailure(Throwable $exception): bool
    {
        if ($exception->getMessage() === NineRouterClient::CONNECTION_ERROR) {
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
     * Callback bila job gagal total (percobaan retry habis / exception tak tertangani).
     */
    public function failed(?Throwable $e): void
    {
        Meeting::query()->whereKey($this->meetingId)->update([
            'status' => 'failed',
            'error_message' => 'Proses gagal total — coba lagi.',
        ]);
    }
}
