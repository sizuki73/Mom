<?php

namespace App\Services;

/**
 * Menggabungkan potongan Markdown yang sudah ada dengan kelanjutan dari model.
 *
 * Kegunaannya: saat generation dilanjutkan (mis. setelah percobaan gagal),
 * model menerima potongan lama sebagai konteks dan diminta melanjutkan dari
 * ujungnya. Model bisa melanjutkan dengan benar, tetapi kadang mengulang
 * bagian terakhir atau menulis ulang seluruh dokumen. Service ini memastikan
 * hasil akhir tetap satu dokumen utuh tanpa bagian yang terduplikasi.
 */
class MarkdownMerger
{
    /** Panjang minimum tumpang-tindih yang dianggap pengulangan, bukan kebetulan. */
    private const MIN_OVERLAP = 8;

    /** Batas pencarian tumpang-tindih agar biaya tetap kecil pada dokumen besar. */
    private const MAX_OVERLAP = 2000;

    /** Panjang awalan yang dipakai untuk mendeteksi model mengulang dari awal. */
    private const RESTART_PROBE = 40;

    /** Panjang minimum base agar deteksi restart punya cukup sinyal. */
    private const MIN_RESTART_BASE = 20;

    /**
     * @param  string  $base  Markdown yang sudah tersimpan.
     * @param  string  $continuation  Kelanjutan yang baru diterima dari model.
     */
    public static function merge(string $base, string $continuation): string
    {
        if ($base === '') {
            return $continuation;
        }

        if ($continuation === '') {
            return $base;
        }

        if (self::isRestartFromBeginning($base, $continuation)) {
            return $continuation;
        }

        $overlap = self::overlapLength($base, $continuation);

        return $overlap > 0
            ? $base.mb_substr($continuation, $overlap)
            : $base.$continuation;
    }

    /**
     * Model yang mengulang dari awal menghasilkan dokumen baru yang utuh,
     * bukan kelanjutan. Dalam kasus ini dokumen lama dibuang, bukan digabung.
     */
    private static function isRestartFromBeginning(string $base, string $continuation): bool
    {
        if (mb_strlen($base) < self::MIN_RESTART_BASE) {
            return false;
        }

        $probe = min(self::RESTART_PROBE, mb_strlen($base));

        if ($probe === 0) {
            return false;
        }

        return str_starts_with($continuation, mb_substr($base, 0, $probe));
    }

    /**
     * Panjang bagian akhir $base yang sama dengan bagian awal $continuation.
     * Hanya hitungan yang dimulai pada batas baris yang dianggap pengulangan.
     */
    private static function overlapLength(string $base, string $continuation): int
    {
        $max = min(mb_strlen($base), mb_strlen($continuation), self::MAX_OVERLAP);

        for ($length = $max; $length >= self::MIN_OVERLAP; $length--) {
            if (mb_substr($base, -$length) !== mb_substr($continuation, 0, $length)) {
                continue;
            }

            $start = mb_strlen($base) - $length;

            if ($start === 0 || mb_substr($base, $start - 1, 1) === "\n") {
                return $length;
            }
        }

        return 0;
    }
}
