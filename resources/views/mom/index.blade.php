@extends('layouts.app')

@section('title', 'Sekretariat Rapat — MoM Generator')

@section('content')
<div class="layout">

  <div class="panel form-panel">
    <h2>Data Rapat</h2>
    <p class="sub">Isi detail rapat dan tempelkan transkrip / catatan mentah. AI akan menyusunnya menjadi MoM 17 bagian sesuai standar korporat.</p>

    <div class="field">
      <label for="nama">Nama Meeting</label>
      <input type="text" id="nama" placeholder="mis. Rapat Evaluasi Kinerja Q3">
    </div>

    <div class="field">
      <label for="tanggalInput">Hari / Tanggal</label>
      <input type="date" id="tanggalInput">
      <p class="hint" id="tanggalDisplay">Pilih tanggal rapat</p>
    </div>

    <div class="field">
      <label for="lokasi">Lokasi / Media</label>
      <input type="text" id="lokasi" placeholder="Zoom / Kantor Pusat / WhatsApp">
    </div>

    <div class="field field-row">
      <div>
        <label for="pemimpin">Pemimpin Meeting</label>
        <input type="text" id="pemimpin" placeholder="Nama">
      </div>
      <div>
        <label for="notulen">Notulen</label>
        <input type="text" id="notulen" placeholder="Nama">
      </div>
    </div>

    <div class="field">
      <label for="peserta">Peserta</label>
      <textarea id="peserta" placeholder="Daftar peserta, satu per baris atau dipisah koma"></textarea>
    </div>

    <div class="field">
      <label for="agenda">Agenda</label>
      <textarea id="agenda" placeholder="Poin-poin agenda rapat"></textarea>
    </div>

    <div class="field">
      <label>Waktu</label>
      <div class="timer-box" id="timerBox">
        <div class="timer-row">
          <button class="btn btn-timer" id="timerStartBtn" type="button">▶ Mulai Rapat</button>
          <button class="btn btn-timer stop" id="timerStopBtn" type="button" style="display:none;">⏹ Selesai Rapat</button>
          <span class="timer-live" id="timerLive"></span>
        </div>
        <div class="timer-fields">
          <div class="timer-field">
            <label for="waktuMulai">Waktu Mulai</label>
            <input type="text" id="waktuMulai" placeholder="09.00">
          </div>
          <div class="timer-field">
            <label for="waktuSelesai">Waktu Selesai</label>
            <input type="text" id="waktuSelesai" placeholder="10.15">
          </div>
          <div class="timer-field">
            <label for="waktuDurasi">Durasi (hasil)</label>
            <input type="text" id="waktuDurasi" placeholder="1 jam 15 menit">
          </div>
        </div>
        <p class="hint">Tekan "Mulai Rapat" saat rapat dimulai — Waktu Mulai terisi otomatis. Tekan "Selesai Rapat" saat berakhir — Waktu Selesai dan Durasi terisi otomatis. Ketiga kolom tetap bisa diedit manual.</p>
      </div>
    </div>

    <div class="field">
      <label>Rekam &amp; Transkrip Otomatis</label>
      <div class="recorder-box" id="recorderBox">
        <div class="recorder-row">
          <button class="btn btn-rec" id="recBtn" type="button"><span class="rec-dot"></span> Rekam</button>
          <span class="rec-timer" id="recTimer">00:00</span>
        </div>
        <div class="rec-live" id="recLive" data-lines="15"></div>
        <div class="rec-live-tools" id="recLiveTools">
          <span class="rec-live-label">Tinggi transkrip</span>
          <div class="rec-live-toggle" role="group" aria-label="Tinggi transkrip live">
            <button type="button" data-lines="15" aria-pressed="true">15 baris</button>
            <button type="button" data-lines="30" aria-pressed="false">30 baris</button>
            <button type="button" data-lines="0" aria-pressed="false">Penuh</button>
          </div>
          <span class="rec-live-state" id="recSaveState" aria-live="polite"></span>
        </div>
        <div class="recorder-actions" id="recActions" style="display:none;">
          <button class="btn btn-ghost btn-sm" id="recDiscardBtn" type="button" title="Hapus hasil rekaman yang barusan masuk otomatis ke kolom transkrip">Urungkan Hasil Rekaman</button>
        </div>
        <div class="rec-divider"></div>
        <label class="rec-file-label" for="audioFile">Punya file rekaman? Putar di sini sambil merekam mikrofon untuk ditranskrip</label>
        <input type="file" id="audioFile" accept="audio/*" class="rec-file-input">
        <audio id="audioPlayer" controls style="display:none; width:100%; margin-top:8px;"></audio>
        <div class="audio-file-actions" id="audioFileActions" style="display:none; gap:8px; margin-top:8px;">
          <button class="btn btn-ghost btn-sm" id="playRecBtn" type="button">Putar &amp; Rekam Otomatis</button>
          <button class="btn btn-ghost btn-sm" id="removeAudioFileBtn" type="button">🗑 Hapus File</button>
        </div>
        <button class="btn btn-ghost btn-sm" id="transcribeAudioBtn" type="button" style="margin-top:8px;">Transkrip File Audio</button>
        <p class="hint" id="recNotice"></p>
        <p class="hint">Transkripsi suara diproses oleh mesin speech-to-text bawaan browser (bukan Claude) dan dapat melibatkan layanan pihak ketiga sesuai browser yang digunakan. Hindari merekam informasi yang sangat rahasia bila ini menjadi perhatian, dan selalu periksa ulang hasil transkrip sebelum diproses AI.</p>
      </div>
    </div>

    <div class="field">
      <label>Impor Dokumen Pendukung</label>
      <div class="recorder-box" id="docImportBox">
        <input type="file" id="docFileInput" accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt" multiple class="rec-file-input">
        <p class="hint">Mendukung Excel (.xlsx/.xls/.csv), Word (.docx), PDF, dan teks (.txt) — bisa pilih beberapa file sekaligus. File yang dipilih bisa dihapus dulu sebelum diproses.</p>
        <div id="docPendingList" class="doc-import-list"></div>
        <button class="btn btn-ghost btn-sm" id="docProcessBtn" type="button" style="display:none; margin-top:8px;">Proses &amp; Tambahkan ke Transkrip</button>
        <div id="docImportList" class="doc-import-list" style="margin-top:8px;"></div>
      </div>
    </div>

    <div class="field">
      <label for="transkrip">Transkrip / Catatan Meeting <span style="color:var(--red)">*</span></label>
      <textarea id="transkrip" placeholder="Tempelkan seluruh transkrip, hasil speech-to-text, chat meeting, atau catatan manual di sini..."></textarea>
      <p class="hint" id="charcount">0 karakter</p>
      <div class="quick-analysis" id="quickAnalysis">
        <button class="btn btn-ghost btn-sm" id="quickBtn" type="button">⚡ Analisa &amp; Ringkas Cepat (AI)</button>
        <div class="quick-output" id="quickOutput" style="display:none;"></div>
      </div>
    </div>

    <button class="btn btn-primary" id="generateBtn">Buat MoM</button>
    <button class="btn btn-stop" id="stopBtn" style="display:none; margin-top:8px;">Hentikan</button>

    <div id="noticeArea"></div>
  </div>

  <div class="settings-overlay" id="progressOverlay">
    <div class="settings-modal">
      <div class="settings-head">
        <h3 id="progressTitle">Proses Transkripsi Audio</h3>
        <button class="icon-btn" id="progressClose" type="button" aria-label="Tutup">✕</button>
      </div>
      <div class="tp-wrap" id="transcribeProgress" style="display:none;" role="progressbar" aria-label="Progres pemrosesan" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
        <div class="tp-track"><div class="tp-fill" id="transcribeFill" style="width:0%;"></div></div>
        <span class="tp-pct" id="transcribePct">0%</span>
      </div>
      <div class="doc-status" style="margin-top:12px;">
        <span class="dot" id="progressDot"></span>
        <span id="progressText">Menunggu antrean worker…</span>
      </div>
      <div style="display:flex; justify-content:flex-end; margin-top:16px;">
        <button class="btn btn-ghost btn-sm" id="progressStop" type="button" style="display:none;">Hentikan</button>
      </div>
    </div>
  </div>

  <div class="panel doc-panel">
    <div class="doc-toolbar" id="docToolbar" style="display:none;">
      <div class="doc-status"><span class="dot" id="statusDot"></span><span id="statusText">Menyusun MoM…</span></div>
      <div class="doc-actions">
        <button class="btn btn-ghost" id="saveHistoryBtn">Simpan ke Riwayat</button>
        <button class="btn btn-ghost" id="copyBtn">Salin Markdown</button>
        <button class="btn btn-ghost" id="downloadBtn">Unduh .md</button>
        <button class="btn btn-ghost" id="printBtn">Cetak / PDF</button>
        <button class="btn btn-ghost" id="downloadPdfBtn" disabled>Unduh PDF</button>
        <button class="btn btn-ghost" id="downloadDocxBtn" disabled>Unduh Word</button>
        <button class="btn btn-ghost btn-share" id="sharePdfBtn">📤 Bagikan PDF</button>
        <button class="btn btn-ghost" id="emailBtn">✉️ Email</button>
        <button class="btn btn-ghost" id="copyWaBtn">📋 Salin Ringkasan</button>
        <button class="btn btn-ghost" id="whatsappBtn">💬 WhatsApp</button>
        <button class="btn btn-ghost" id="retryTranscriptionBtn" style="display:none;">🔁 Coba Lagi Transkripsi</button>
        <button class="btn btn-primary" id="continueToMomBtn" style="display:none;">Lanjutkan ke MoM</button>
      </div>
    </div>
    <div class="doc-body" id="docBody">
      <div class="empty-state">
        <div class="glyph">MoM</div>
        <p>Dokumen Minutes of Meeting akan tersusun di sini setelah Anda mengisi data rapat dan menekan "Buat MoM".</p>
      </div>
    </div>
    <div id="audioPlayerBox" style="display:none; padding:0 20px 16px;">
      <audio id="audioPlayer" controls preload="metadata" style="width:100%;"></audio>
      <p class="hint" id="audioHint" style="display:none; margin-top:6px;"></p>
      <div id="segmentList" style="margin-top:12px; max-height:260px; overflow-y:auto; border:1px solid var(--line); border-radius:var(--radius);"></div>
    </div>
  </div>

</div>
@endsection

@section('styles')
    <style>
      .tp-wrap {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-top: 8px;
      }
      .tp-track {
        flex: 1;
        height: 6px;
        background: var(--line);
        border-radius: var(--radius);
        overflow: hidden;
      }
      .tp-fill {
        height: 100%;
        width: 0%;
        background: var(--green);
        border-radius: var(--radius);
        transition: width 0.25s ease;
      }
      .tp-pct {
        font-family: var(--font-mono);
        font-size: 12px;
        color: var(--ink-soft);
        min-width: 36px;
        text-align: right;
      }
    </style>
@endsection

@section('scripts')
    <script src="{{ asset('js/vendor/marked.min.js') }}"></script>
    <script src="{{ asset('js/vendor/xlsx.full.min.js') }}"></script>
    <script src="{{ asset('js/vendor/mammoth.browser.min.js') }}"></script>
    <script src="{{ asset('js/vendor/pdf.min.js') }}"></script>
    <script src="{{ asset('js/vendor/html2pdf.bundle.min.js') }}"></script>
    <script src="{{ asset('js/vendor/purify.min.js') }}"></script>
    <script src="{{ asset('js/mom.js') }}?v={{ filemtime(public_path('js/mom.js')) }}"></script>
@endsection