<?php

namespace App\Services;

/**
 * Klasifikasi error provider menjadi transient (layak dicoba ulang) atau
 * permanent (percobaan ulang tidak akan membantu).
 *
 * Aturan ini mengikat keputusan pada
 * docs/adr/0004-klasifikasi-error-dan-kebijakan-retry.md.
 */
class ProviderErrorClassifier
{
    /**
     * Status HTTP yang transient: server menolak atau gagal sementara sehingga
     * percobaan berikutnya berpeluang berhasil.
     *
     * @var list<int>
     */
    public const array TRANSIENT_STATUSES = [408, 425, 429, 500, 502, 503, 504];

    /**
     * @param  int|null  $status  Status HTTP, null bila galat tidak menyertainya.
     */
    public static function isTransient(?int $status): bool
    {
        if ($status === null) {
            return false;
        }

        return in_array($status, self::TRANSIENT_STATUSES, true);
    }
}
