<?php

namespace Tests\Feature\Meeting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MomPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_mom_page_contains_layout_landmarks(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('class="layout"', false)
            ->assertSee('id="generateBtn"', false)
            ->assertSee('id="docBody"', false)
            ->assertSee('id="settingsOverlay"', false)
            ->assertSee('id="historyOverlay"', false)
            ->assertSee('class="topbar"', false)
            ->assertSee('id="transkrip"', false);
    }

    public function test_mom_page_version_stamps_mom_js_to_avoid_stale_cache(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()->assertSee('js/mom.js?v=', false);
    }

    public function test_mom_page_requires_auth(): void
    {
        $response = $this->get('/mom');

        $response->assertRedirect('/login');
    }

    public function test_mom_page_loads_dom_purify_before_mom_js(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()->assertSee('js/vendor/purify.min.js', false);

        $content = (string) $response->getContent();
        $purify = strpos($content, 'js/vendor/purify.min.js');
        $momJs = strpos($content, 'js/mom.js');

        $this->assertNotFalse($purify, 'Tag script purify.min.js tidak ditemukan.');
        $this->assertNotFalse($momJs, 'Tag script mom.js tidak ditemukan.');
        $this->assertLessThan($momJs, $purify, 'DOMPurify harus dimuat sebelum mom.js.');
    }

    public function test_admin_sees_manajemen_user_link_in_topbar(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->get('/mom');

        $response->assertOk()
            ->assertSee(route('admin.users.index'), false)
            ->assertSee('Manajemen User', false);
    }

    public function test_regular_user_does_not_see_manajemen_user_link(): void
    {
        $user = User::factory()->create(['role' => 'user']);

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertDontSee('Manajemen User', false)
            ->assertDontSee(route('admin.users.index'), false);
    }

    public function test_mom_page_contains_transcribe_progress_bar_under_button(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('id="transcribeProgress"', false)
            ->assertSee('id="transcribeFill"', false)
            ->assertSee('id="transcribePct"', false)
            ->assertSee('class="tp-track"', false);

        $content = (string) $response->getContent();
        $btn = strpos($content, 'id="transcribeAudioBtn"');
        $bar = strpos($content, 'id="transcribeProgress"');

        $this->assertNotFalse($btn, 'Tombol transcribe tidak ditemukan.');
        $this->assertNotFalse($bar, 'Elemen progress bar tidak ditemukan.');
        $this->assertGreaterThan($btn, $bar, 'Bar harus berada setelah tombol Transkrip File Audio.');
    }

    public function test_mom_page_contains_rec_live_height_toggle_with_persisted_choice(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('id="recLive" data-lines="15"', false)
            ->assertSee('id="recLiveTools"', false)
            ->assertSee('data-lines="15"', false)
            ->assertSee('data-lines="30"', false)
            ->assertSee('data-lines="0"', false);

        $content = (string) $response->getContent();
        $live = strpos($content, 'id="recLive"');
        $tools = strpos($content, 'id="recLiveTools"');

        $this->assertNotFalse($live, 'Box transkrip live tidak ditemukan.');
        $this->assertNotFalse($tools, 'Toggle tinggi transkrip live tidak ditemukan.');
        $this->assertGreaterThan($live, $tools, 'Toggle harus berada setelah box transkrip live.');

        $momJs = (string) file_get_contents(base_path('public/js/mom.js'));
        $this->assertStringContainsString('localStorage.setItem(REC_LIVE_LINES_KEY', $momJs, 'Pilihan tinggi transkrip harus disimpan ke localStorage.');
    }

    public function test_mom_page_appends_final_recording_to_transcript_without_manual_append_button(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('id="recDiscardBtn"', false)
            ->assertDontSee('id="recAppendBtn"', false);

        $content = (string) $response->getContent();
        preg_match('/<div class="recorder-actions" id="recActions".*?<\/div>/s', $content, $m);
        $this->assertNotEmpty($m, 'Baris aksi rekaman tidak ditemukan.');
        $this->assertSame(1, substr_count($m[0], '<button'), 'Baris aksi rekaman hanya boleh berisi tombol urungkan (tanpa append manual).');

        $momJs = (string) file_get_contents(base_path('public/js/mom.js'));
        $this->assertStringContainsString('appendTranscriptLive(t)', $momJs, 'Hasil final rekaman harus otomatis masuk ke kolom transkrip.');
        $this->assertStringContainsString('els.transkrip.scrollTop = els.transkrip.scrollHeight', $momJs, 'Kolom transkrip harus di-scroll ke bawah setelah hasil rekaman masuk.');
        $this->assertStringContainsString('undoAutoTranscript()', $momJs, 'Hasil rekaman otomatis harus bisa diurungkan.');
        $this->assertStringContainsString("t.trim() + '\\n'", $momJs, 'Tiap hasil final dipisah baris baru per giliran bicara.');

        $momCss = (string) file_get_contents(base_path('public/css/mom.css'));
        $this->assertStringContainsString('white-space: pre-line', $momCss, 'Kotak transkrip live harus ikut menampilkan baris baru per giliran bicara.');
    }

    public function test_whatsapp_button_sends_section_16_summary(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk();

        $momJs = (string) file_get_contents(base_path('public/js/mom.js'));

        $this->assertStringContainsString('extractMomSection(rawMarkdown, 16)', $momJs, 'Tombol WhatsApp harus mengirim isi bagian 16.');
        $this->assertStringContainsString('function markdownToPlain', $momJs, 'Isi bagian harus dirapikan jadi teks siap kirim.');
        $this->assertStringNotContainsString('PDF menyusul dilampirkan manual', $momJs, 'Pesan generik lama tidak boleh terkirim lagi.');

        // Bagian 16 wajib ada di SOP prompt agar selalu tersedia pada hasil generate.
        $this->assertStringContainsString(
            '## 16. RINGKASAN OTOMATIS UNTUK WHATSAPP',
            (string) file_get_contents(base_path('app/Services/PromptBuilder.php'))
        );
    }

    public function test_copy_whatsapp_summary_button_sits_next_to_whatsapp_button(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/mom');

        $response->assertOk()
            ->assertSee('id="copyWaBtn"', false)
            ->assertSee('id="whatsappBtn"', false);

        $content = (string) $response->getContent();
        $copy = strpos($content, 'id="copyWaBtn"');
        $wa = strpos($content, 'id="whatsappBtn"');

        $this->assertNotFalse($copy, 'Tombol salin ringkasan tidak ditemukan.');
        $this->assertNotFalse($wa, 'Tombol WhatsApp tidak ditemukan.');
        $this->assertLessThan($wa, $copy, 'Tombol salin harus bersebelahan dan mendahului tombol WhatsApp.');

        $momJs = (string) file_get_contents(base_path('public/js/mom.js'));

        $this->assertStringContainsString("getElementById('copyWaBtn')", $momJs, 'Handler tombol salin harus ada di mom.js.');
        $this->assertStringContainsString('navigator.clipboard.writeText(summary)', $momJs, 'Tombol salin harus menyalin teks yang sama ke clipboard.');
        $this->assertSame(2, substr_count($momJs, 'requireWhatsappSummary();'), 'Kedua tombol harus memakai ringkasan bagian 16 yang sama.');
    }
}
