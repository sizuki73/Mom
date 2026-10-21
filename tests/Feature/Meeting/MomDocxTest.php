<?php

namespace Tests\Feature\Meeting;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class MomDocxTest extends TestCase
{
    use RefreshDatabase;

    private const MARKDOWN = <<<'MD'
# MINUTES OF MEETING

## 1. IDENTITAS MEETING

| Informasi | Detail |
|---|---|
| Agenda | 1. Presentasi laporan<br>2. Pembahasan HPP & margin |
| Catatan | R&D <script>alert('x')</script> ![gambar](image.png) |

- Poin **penting** & kritikal
- Nilai `a < b` dan `x > y`

1. Langkah pertama
2. Langkah kedua

> Kutipan rapat
MD;

    public function test_docx_download_requires_authentication(): void
    {
        $meeting = Meeting::factory()->create(['markdown' => self::MARKDOWN]);

        $this->get('/mom/'.$meeting->id.'/docx')->assertRedirect('/login');
    }

    public function test_docx_download_produces_valid_word_file_for_tricky_markdown(): void
    {
        $user = User::factory()->create();
        $meeting = Meeting::factory()->create([
            'user_id' => $user->id,
            'markdown' => self::MARKDOWN,
            'status' => 'done',
        ]);

        $response = $this->actingAs($user)->get('/mom/'.$meeting->id.'/docx');

        $response->assertOk();
        $this->assertStringContainsString(
            'wordprocessingml',
            (string) $response->headers->get('content-type')
        );
        $this->assertStringContainsString('.docx', (string) $response->headers->get('content-disposition'));

        $path = $response->baseResponse->getFile()->getPathname();

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path) === true, 'DOCX harus berupa arsip ZIP yang valid.');

            $required = ['[Content_Types].xml', '_rels/.rels', 'word/document.xml'];
            foreach ($required as $part) {
                $this->assertNotFalse($zip->getFromName($part), "Bagian {$part} wajib ada.");
            }

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                if (! preg_match('/\.(xml|rels)$/i', $name)) {
                    continue;
                }

                $previous = libxml_use_internal_errors(true);
                libxml_clear_errors();
                $document = new \DOMDocument;
                $loaded = $document->loadXML((string) $zip->getFromIndex($index), LIBXML_NONET);
                $errors = libxml_get_errors();
                libxml_clear_errors();
                libxml_use_internal_errors($previous);

                $this->assertTrue($loaded, "Bagian {$name} harus dapat di-parse sebagai XML.");
                $this->assertSame([], $errors, "Bagian {$name} tidak boleh memiliki error XML.");
            }

            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            $this->assertStringNotContainsString('<br', $xml, 'Tag <br> mentah tidak boleh masuk ke XML Word.');
            $this->assertStringContainsString('R&amp;D', $xml, 'Ampersand harus di-escape.');
            $this->assertStringNotContainsString('<script>', $xml, 'Tag HTML berbahaya harus dibuang.');
            $this->assertStringNotContainsString('image.png', $xml, 'Referensi gambar tidak boleh ikut.');
            $this->assertStringContainsString('<w:tbl>', $xml, 'Tabel markdown harus dikonversi menjadi tabel Word.');
            $this->assertStringContainsString('MINUTES OF MEETING', $xml);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_docx_filename_uses_meeting_name_and_meeting_date(): void
    {
        $user = User::factory()->create();
        $meeting = Meeting::factory()->create([
            'user_id' => $user->id,
            'title' => 'Annual Plan 2026',
            'meeting_date' => '2026-10-21',
            'markdown' => self::MARKDOWN,
            'status' => 'done',
        ]);

        $response = $this->actingAs($user)->get('/mom/'.$meeting->id.'/docx');

        $response->assertOk();
        $this->assertStringContainsString(
            'Annual Plan 2026-21102026.docx',
            (string) $response->headers->get('content-disposition')
        );

        $path = $response->baseResponse->getFile()->getPathname();
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function test_docx_filename_falls_back_to_mom_when_title_is_empty(): void
    {
        $user = User::factory()->create();
        $meeting = Meeting::factory()->create([
            'user_id' => $user->id,
            'title' => '',
            'meeting_date' => '2026-10-21',
            'markdown' => self::MARKDOWN,
            'status' => 'done',
        ]);

        $response = $this->actingAs($user)->get('/mom/'.$meeting->id.'/docx');

        $response->assertOk();
        $this->assertStringContainsString(
            'MoM-21102026.docx',
            (string) $response->headers->get('content-disposition')
        );

        $path = $response->baseResponse->getFile()->getPathname();
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function test_docx_download_returns_404_when_markdown_is_empty(): void
    {
        $user = User::factory()->create();
        $meeting = Meeting::factory()->create([
            'user_id' => $user->id,
            'markdown' => null,
            'status' => 'draft',
        ]);

        $this->actingAs($user)->get('/mom/'.$meeting->id.'/docx')->assertNotFound();
    }

    public function test_docx_download_is_forbidden_for_other_users(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $meeting = Meeting::factory()->create([
            'user_id' => $owner->id,
            'markdown' => self::MARKDOWN,
            'status' => 'done',
        ]);

        $this->actingAs($other)->get('/mom/'.$meeting->id.'/docx')->assertNotFound();
    }
}
