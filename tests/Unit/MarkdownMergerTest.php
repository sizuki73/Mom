<?php

namespace Tests\Unit;

use App\Services\MarkdownMerger;
use PHPUnit\Framework\TestCase;

class MarkdownMergerTest extends TestCase
{
    public function test_empty_base_returns_continuation_unchanged(): void
    {
        $this->assertSame('# Hasil', MarkdownMerger::merge('', '# Hasil'));
    }

    public function test_empty_continuation_returns_base_unchanged(): void
    {
        $this->assertSame('# Hasil', MarkdownMerger::merge('# Hasil', ''));
    }

    public function test_continuation_is_appended_to_base(): void
    {
        $base = "## 1. IDENTITAS\nDeskripsi rapat.\n\n## 2. RINGKASAN\n";
        $continuation = "Ringkasan singkat.\n\n## 3. KEPUTUSAN\n";

        $this->assertSame($base.$continuation, MarkdownMerger::merge($base, $continuation));
    }

    public function test_duplicated_tail_is_removed_once(): void
    {
        $base = "## 3. ACTION PLAN\n- Mendeploy modul billing\n";
        $continuation = "## 3. ACTION PLAN\n- Mendeploy modul billing\n- Menutup laporan\n";

        $merged = MarkdownMerger::merge($base, $continuation);

        $this->assertSame(1, substr_count($merged, '## 3. ACTION PLAN'));
        $this->assertSame(1, substr_count($merged, '- Mendeploy modul billing'));
        $this->assertStringContainsString('- Menutup laporan', $merged);
    }

    public function test_restart_from_beginning_replaces_old_document(): void
    {
        $base = "# MINUTES OF MEETING\n\n## 1. IDENTITAS\nRapat lama.\n";
        $continuation = "# MINUTES OF MEETING\n\n## 1. IDENTITAS\nRapat baru.\n\n## 2. RINGKASAN\nBaru.\n";

        $merged = MarkdownMerger::merge($base, $continuation);

        $this->assertSame(1, substr_count($merged, '# MINUTES OF MEETING'));
        $this->assertStringContainsString('Rapat baru.', $merged);
        $this->assertStringNotContainsString('Rapat lama.', $merged);
    }

    public function test_short_coincidental_suffix_is_not_treated_as_overlap(): void
    {
        $base = "Ringkasan rapat.\n";
        $continuation = "Ringkasan rapat kedua.\n";

        $merged = MarkdownMerger::merge($base, $continuation);

        $this->assertSame($base.$continuation, $merged);
    }

    public function test_short_base_is_appended_not_treated_as_restart(): void
    {
        $base = "# MOU\n\nIsi.\n";
        $continuation = "# MOU\n\nIsi baru.\n";

        $merged = MarkdownMerger::merge($base, $continuation);

        $this->assertSame($base.$continuation, $merged);
    }

    public function test_overlap_inside_a_line_is_not_removed(): void
    {
        $base = "Kabar semanales sudah dibagikan\n";
        $continuation = "Kabar mingguan juga dikirim\n";

        $merged = MarkdownMerger::merge($base, $continuation);

        $this->assertSame($base.$continuation, $merged);
    }
}
