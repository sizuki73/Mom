<?php

namespace Tests\Unit;

use App\Models\Meeting;
use App\Services\PromptBuilder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PromptBuilderTest extends TestCase
{
    private const SECTION_HEADINGS = [
        '## 1. IDENTITAS MEETING',
        '## 2. EXECUTIVE SUMMARY',
        '## 3. RINGKASAN PEMBAHASAN',
        '## 4. KEY DECISION / KEPUTUSAN RAPAT',
        '## 5. ACTION PLAN',
        '## 6. ANALISA MASALAH',
        '## 7. ROOT CAUSE ANALYSIS',
        '## 8. RISK ANALYSIS',
        '## 9. OPEN ISSUES',
        '## 10. DATA / INFORMASI YANG HARUS DILENGKAPI',
        '## 11. ANALISA KPI',
        '## 12. MANAGEMENT HIGHLIGHT',
        '## 13. AI MEETING ANALYSIS',
        '## 14. PRIORITY MATRIX',
        '## 15. FOLLOW-UP MEETING',
        '## 16. RINGKASAN OTOMATIS UNTUK WHATSAPP',
        '## 17. AI FOLLOW-UP CHECK',
    ];

    #[Test]
    public function contains_all_17_section_headings(): void
    {
        $prompt = PromptBuilder::build($this->meeting());

        foreach (self::SECTION_HEADINGS as $heading) {
            $this->assertStringContainsString($heading, $prompt, "Heading hilang: {$heading}");
        }
    }

    #[Test]
    public function contains_meeting_fields(): void
    {
        $prompt = PromptBuilder::build($this->meeting([
            'title' => 'Rapat Koordinasi Q3',
            'meeting_date' => '2026-09-30',
            'leader' => 'Budi Santoso',
        ]));

        $this->assertStringContainsString('Nama Meeting: Rapat Koordinasi Q3', $prompt);
        $this->assertStringContainsString('Pemimpin Meeting: Budi Santoso', $prompt);
        $this->assertStringContainsString('Hari/Tanggal: Rabu, 30 September 2026', $prompt);
    }

    #[Test]
    public function transcript_wrapped_in_triple_quotes(): void
    {
        $prompt = PromptBuilder::build($this->meeting([
            'transcript' => 'XYZZY-123 adalah potongan catatan unik.',
        ]));

        $this->assertStringContainsString(
            "\"\"\"\nXYZZY-123 adalah potongan catatan unik.\n\"\"\"",
            $prompt,
        );

        $empty = PromptBuilder::build($this->meeting(['transcript' => null]));

        $this->assertStringContainsString(
            "\"\"\"\n(transkrip belum tersedia)\n\"\"\"",
            $empty,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function meeting(array $overrides = []): Meeting
    {
        return new Meeting(array_merge([
            'title' => 'Rapat Bulanan Operasional',
            'meeting_date' => '2026-09-30',
            'location' => 'Ruang Rapat Utama',
            'leader' => 'Siti Rahayu',
            'notetaker' => 'Andi Wijaya',
            'participants' => 'Siti Rahayu, Andi Wijaya, Budi Santoso',
            'agenda' => 'Evaluasi kinerja kuartal',
            'start_time' => '09.00',
            'end_time' => '10.15',
            'duration' => '1 jam 15 menit',
            'transcript' => 'Pembukaan rapat oleh pemimpin meeting.',
        ], $overrides));
    }
}
