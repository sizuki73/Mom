<?php

namespace Tests\Feature\Settings;

use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

/**
 * Kontrak kolom pencarian model pada menu Pengaturan AI.
 *
 * Logika penyaringan berada di `public/js/mom.js` dan diverifikasi manual
 * lewat browser; test ini menjaga kontrak DOM yang dipakai JS tersebut.
 */
class ModelSearchTest extends TestCase
{
    public function test_settings_page_has_search_inputs_for_chat_and_stt_models(): void
    {
        $html = $this->settingsModalHtml();

        $this->assertStringContainsString('id="chatModelSearch"', $html);
        $this->assertStringContainsString('id="sttModelSearch"', $html);
        $this->assertStringContainsString('id="chatModelSearchHint"', $html);
        $this->assertStringContainsString('id="sttModelSearchHint"', $html);
    }

    public function test_model_selects_point_to_their_search_input(): void
    {
        $html = $this->settingsModalHtml();

        $this->assertStringContainsString('id="chatModelSetting"', $html);
        $this->assertStringContainsString('data-search-input="chatModelSearch"', $html);
        $this->assertStringContainsString('data-search-input="sttModelSearch"', $html);
        $this->assertStringContainsString('data-search-hint="chatModelSearchHint"', $html);
        $this->assertStringContainsString('data-search-hint="sttModelSearchHint"', $html);
    }

    public function test_search_panel_is_hidden_until_picker_is_opened(): void
    {
        $html = $this->settingsModalHtml();

        // Panel pencarian tersembunyi sampai dropdown diaktifkan.
        $this->assertStringContainsString('id="chatModelSearchPanel" style="display:none;', $html);
        $this->assertStringContainsString('id="sttModelSearchPanel" style="display:none;', $html);

        // Pemicu dropdown (tombol yang menampilkan model terpilih).
        $this->assertStringContainsString('id="chatModelSettingDisplay"', $html);
        $this->assertStringContainsString('id="sttModelSettingDisplay"', $html);
        $this->assertStringContainsString('data-picker-panel="chatModelSearchPanel"', $html);
        $this->assertStringContainsString('data-picker-list="chatModelOptions"', $html);
    }

    public function test_javascript_implements_search_filtering(): void
    {
        $js = (string) file_get_contents(base_path('public/js/mom.js'));

        $this->assertStringContainsString('function applyModelSearch(', $js);
        $this->assertStringContainsString('function bindModelSearch(', $js);
        $this->assertStringContainsString('function openModelPicker(', $js);
        $this->assertStringContainsString('function closeModelPicker(', $js);
        $this->assertStringContainsString('modelCatalog', $js);
    }

    public function test_javascript_implements_segment_highlight(): void
    {
        $js = (string) file_get_contents(base_path('public/js/mom.js'));

        $this->assertStringContainsString('function loadSegments(', $js);
        $this->assertStringContainsString('function renderSegments(', $js);
        $this->assertStringContainsString('function highlightSegment(', $js);
        $this->assertStringContainsString('function syncSegmentWithPlayback(', $js);
        $this->assertStringContainsString('function seekToSegment(', $js);
        $this->assertStringContainsString("addEventListener('timeupdate', syncSegmentWithPlayback)", $js);
    }

    public function test_meeting_view_has_segment_list_container(): void
    {
        $html = (string) file_get_contents(base_path('resources/views/mom/index.blade.php'));

        $this->assertStringContainsString('id="segmentList"', $html);
        $this->assertStringContainsString('id="audioPlayerBox"', $html);
        $this->assertStringContainsString('id="audioPlayer"', $html);
    }

    private function settingsModalHtml(): string
    {
        $app = require base_path('bootstrap/app.php');
        $app->make(Kernel::class)->bootstrap();

        $view = view('layouts.app', [
            'title' => 'MoM',
            'slot' => '',
        ]);

        return $view->render();
    }
}
