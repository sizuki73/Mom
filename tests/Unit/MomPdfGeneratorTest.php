<?php

namespace Tests\Unit;

use App\Models\Meeting;
use App\Services\MomPdfGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MomPdfGeneratorTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function generates_pdf_with_percent_header(): void
    {
        Storage::fake('local');

        $meeting = Meeting::factory()->create([
            'markdown' => <<<'MD'
# MINUTES OF MEETING

## 1. IDENTITAS MEETING

| Informasi | Detail |
| --- | --- |
| Nama Meeting | Rapat Koordinasi Q3 |
| Hari/Tanggal | Rabu, 30 September 2026 |
| Waktu | 09.00 - 10.15 (1 jam 15 menit) |
| Lokasi/Media | Ruang Rapat Utama |
| Pemimpin Meeting | Siti Rahayu |
| Notulen | Andi Wijaya |
| Peserta | Siti Rahayu, Andi Wijaya, Budi Santoso |
| Agenda | Evaluasi kinerja kuartal dan anggaran Q4 |

## 2. EXECUTIVE SUMMARY

- Kinerja operasional kuartal ini stabil dengan peningkatan produktivitas 8 persen.
- Masalah terbesar masih pada keterlambatan pengiriman ke pelanggan regional.
- Keputusan terpenting: penambahan dua staf operasional dan revisi jadwal pengiriman.
- Target Q4 adalah peningkatan revenue 12 persen dibanding kuartal sebelumnya.

## 3. RINGKASAN PEMBAHASAN

Pembahasan difokuskan pada evaluasi kinerja operasional, Finance, dan HR.
Setiap topik memiliki kesimpulan dan tindak lanjut yang ditugaskan kepada PIC terkait.
MD,
        ]);

        $path = (new MomPdfGenerator)->generate($meeting);

        $this->assertSame("pdfs/mom-{$meeting->id}.pdf", $path);

        $pdf = Storage::get($path);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2048, strlen($pdf), 'PDF harus lebih besar dari 2 KB');
    }

    #[Test]
    public function renders_tables_from_gfm_markdown(): void
    {
        Storage::fake('local');

        $meeting = Meeting::factory()->create([
            'markdown' => <<<'MD'
# MINUTES OF MEETING

## 4. KEY DECISION / KEPUTUSAN RAPAT

| No | Keputusan | Status |
| --- | --- | --- |
| 1 | Menyetujui anggaran Q4 2026 | Final |
| 2 | Penambahan dua staf operasional | Menunggu Approval |

> Catatan: ~~tunda pelaksanaan~~ **disetujui** rapat ini.
MD,
        ]);

        $path = (new MomPdfGenerator)->generate($meeting);

        $this->assertSame("pdfs/mom-{$meeting->id}.pdf", $path);

        $pdf = Storage::get($path);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2048, strlen($pdf), 'PDF harus lebih besar dari 2 KB');
    }
}
