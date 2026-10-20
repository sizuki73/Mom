<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'MoM')</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Serif+4:opsz,wght@8..60,400;8..60,600;8..60,700&family=IBM+Plex+Sans:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/mom.css') }}">
    @yield('styles')
</head>
<body>
<div class="topbar">
  <div class="topbar-inner">
    <div class="mark">Sekretariat<span>·</span>Rapat</div>
    <div class="tagline">Susun transkrip rapat menjadi Minutes of Meeting korporat lengkap dengan analisa AI</div>
    <div class="topbar-actions">
      <button class="settings-btn new-meeting-btn" id="newMeetingBtn" type="button" title="Mulai Meeting Baru">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 5v14M5 12h14"/></svg>
        Meeting Baru
      </button>
      <button class="settings-btn" id="historyBtn" type="button" title="Riwayat MoM">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 3v5h5"/><path d="M3.05 13a9 9 0 1 0 2.13-7.65L3 8"/><path d="M12 7v5l4 2"/></svg>
        Riwayat
      </button>
      <button class="settings-btn" id="settingsBtn" type="button" title="Pengaturan AI">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.6 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
        Pengaturan AI
      </button>
      @auth
      @if(auth()->user()->isAdmin())
      <a class="settings-btn" href="{{ route('admin.users.index') }}" title="Manajemen User">
        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        Manajemen User
      </a>
      @endif
      <form method="POST" action="/logout">
        @csrf
        <button class="settings-btn" type="submit" title="Keluar dari akun">
          <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
          Keluar
        </button>
      </form>
      @endauth
    </div>
  </div>
</div>

<div class="settings-overlay" id="historyOverlay">
  <div class="settings-modal history-modal">
    <div class="settings-head">
      <h3>Riwayat MoM Tersimpan</h3>
      <button class="icon-btn" id="historyClose" type="button" aria-label="Tutup">✕</button>
    </div>
    <p class="hint" id="historyStatusNote"></p>
    <div id="historyList" class="history-list"></div>
  </div>
</div>

<div class="settings-overlay" id="settingsOverlay">
  <div class="settings-modal">
    <div class="settings-head">
      <h3>Pengaturan Penyambungan AI</h3>
      <button class="icon-btn" id="settingsClose" type="button" aria-label="Tutup">✕</button>
    </div>

    <div class="settings-section">
      @auth
      <div class="identity-row" id="identityRow" style="display:flex;">
        <img id="identityAvatar" class="identity-avatar" alt="" src="https://www.gravatar.com/avatar/{{ md5(strtolower(trim(auth()->user()->email))) }}?d=identicon&amp;s=96">
        <div>
          <p class="identity-name" id="identityName">{{ auth()->user()->name }}</p>
          <p class="hint" style="margin:0;">Masuk sebagai akun ini</p>
        </div>
      </div>
      @endauth
      @guest
      <p class="hint" id="identityNone" style="display:block;">Tidak ada identitas pengguna terdeteksi pada tampilan ini — riwayat MoM tidak akan tersimpan sampai Anda membuka aplikasi ini dalam keadaan masuk (login).</p>
      @endguest
      <div class="conn-row">
        <span class="dot" id="connDot"></span>
        <span id="connText">Memeriksa koneksi…</span>
        <button class="btn btn-ghost btn-sm" id="connRecheck" type="button" style="margin-left:auto;">Periksa Ulang</button>
      </div>
      <div class="conn-row" style="display:none;">
        <span class="dot" id="connChatDot"></span>
        <span id="connChatText">Chat / MoM belum diperiksa.</span>
      </div>
      <div class="conn-row" style="display:none;">
        <span class="dot" id="connSttDot"></span>
        <span id="connSttText">Transkripsi belum diperiksa.</span>
      </div>
      <p class="hint" id="connProviderHint">Aplikasi tersambung ke layanan AI kompatibel OpenAI memakai Base URL &amp; API Key milik Anda sendiri. Provider Chat/MoM dan Transkripsi Audio diatur terpisah di bawah; API key disimpan terenkripsi per akun dan tidak pernah ditampilkan kembali utuh.</p>
      <p class="hint"><strong>Privasi:</strong> Riwayat MoM Anda bersifat pribadi untuk akun yang sedang login ini. Pengguna lain yang membuka aplikasi ini dengan akun berbeda tidak dapat melihat riwayat Anda, dan Anda tidak dapat melihat riwayat mereka — dijamin langsung oleh sistem, bukan hanya oleh aplikasi ini.</p>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="providerChatSetting">Chat / MoM — Provider</label>
      <select id="providerChatSetting" class="rec-select settings-select">
        <option value="openrouter">OpenRouter</option>
        <option value="9router">9Router</option>
        <option value="opencode">OpenCode Zen</option>
        <option value="groq">Groq</option>
        <option value="gemini">Google Gemini</option>
        <option value="kustom">Custom Router</option>
      </select>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="baseUrlSetting">Base URL</label>
      <input type="text" id="baseUrlSetting" placeholder="http://localhost:20128/v1" autocomplete="off" spellcheck="false">
    </div>

    <div class="settings-section">
      <label class="settings-label" for="apiKeySetting">API Key</label>
      <input type="password" id="apiKeySetting" placeholder="tempel API key di sini" autocomplete="off" spellcheck="false">
      <p class="hint" id="apiKeyHint" style="display:none;"></p>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="chatModelSettingDisplay">Model Chat</label>
      <div style="position:relative;">
        <button type="button" id="chatModelSettingDisplay" class="rec-select settings-select" data-model-picker="chatModelSetting" aria-haspopup="listbox" aria-expanded="false" style="text-align:left; cursor:pointer; display:none;"></button>
        <select id="chatModelSetting" class="rec-select settings-select" data-search-input="chatModelSearch" data-search-hint="chatModelSearchHint" data-picker-trigger="chatModelSettingDisplay" data-picker-panel="chatModelSearchPanel" data-picker-list="chatModelOptions"></select>
        <input type="text" id="chatModelManual" placeholder="ID model chat, mis. gpt-4o-mini" autocomplete="off" style="display:none;">
        <div id="chatModelSearchPanel" style="display:none; position:absolute; left:0; right:0; top:100%; z-index:40; margin-top:2px; background:var(--paper-raised); border:1px solid var(--line-strong); border-radius:var(--radius); box-shadow:0 6px 18px rgba(0,0,0,0.12); padding:8px;">
          <input type="search" id="chatModelSearch" placeholder="ketik nama model, mis. deepseek" autocomplete="off" spellcheck="false" style="width:100%; padding:8px 10px; font-size:0.84rem; margin-bottom:6px;">
          <p class="hint" id="chatModelSearchHint" style="display:none; margin:0 0 6px;"></p>
          <div id="chatModelOptions" role="listbox" style="max-height:220px; overflow-y:auto;"></div>
        </div>
      </div>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="providerSttSetting">Transkripsi Audio — Provider</label>
      <select id="providerSttSetting" class="rec-select settings-select">
        <option value="openrouter">OpenRouter</option>
        <option value="9router">9Router</option>
        <option value="opencode">OpenCode Zen</option>
        <option value="groq">Groq</option>
        <option value="gemini">Google Gemini</option>
        <option value="kustom">Custom Router</option>
      </select>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="sttBaseUrlSetting">Base URL</label>
      <input type="text" id="sttBaseUrlSetting" placeholder="http://localhost:20128/v1" autocomplete="off" spellcheck="false">
    </div>

    <div class="settings-section">
      <label class="settings-label" for="sttApiKeySetting">API Key</label>
      <input type="password" id="sttApiKeySetting" placeholder="tempel API key di sini" autocomplete="off" spellcheck="false">
      <p class="hint" id="sttApiKeyHint" style="display:none;"></p>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="sttModelSettingDisplay">Model Speech-to-Text</label>
      <div style="position:relative;">
        <button type="button" id="sttModelSettingDisplay" class="rec-select settings-select" data-model-picker="sttModelSetting" aria-haspopup="listbox" aria-expanded="false" style="text-align:left; cursor:pointer; display:none;"></button>
        <select id="sttModelSetting" class="rec-select settings-select" data-search-input="sttModelSearch" data-search-hint="sttModelSearchHint" data-picker-trigger="sttModelSettingDisplay" data-picker-panel="sttModelSearchPanel" data-picker-list="sttModelOptions"></select>
        <input type="text" id="sttModelManual" placeholder="ID model STT, mis. whisper-1" autocomplete="off" style="display:none;">
        <div id="sttModelSearchPanel" style="display:none; position:absolute; left:0; right:0; top:100%; z-index:40; margin-top:2px; background:var(--paper-raised); border:1px solid var(--line-strong); border-radius:var(--radius); box-shadow:0 6px 18px rgba(0,0,0,0.12); padding:8px;">
          <input type="search" id="sttModelSearch" placeholder="ketik nama model, mis. whisper" autocomplete="off" spellcheck="false" style="width:100%; padding:8px 10px; font-size:0.84rem; margin-bottom:6px;">
          <p class="hint" id="sttModelSearchHint" style="display:none; margin:0 0 6px;"></p>
          <div id="sttModelOptions" role="listbox" style="max-height:220px; overflow-y:auto;"></div>
        </div>
      </div>
      <p class="hint" id="sttUnsupportedWarn" style="display:none;color:#b45309;">Provider ini tidak mendukung transkripsi.</p>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="tierFull">Kualitas AI — MoM Lengkap</label>
      <select id="tierFull" class="rec-select settings-select">
        <option value="quick">Cepat — ringkas, paling hemat kuota</option>
        <option value="default">Standar — seimbang</option>
        <option value="complex" selected>Mendalam — analisa paling teliti (disarankan)</option>
      </select>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="tierQuick">Kualitas AI — Analisa &amp; Ringkas Cepat</label>
      <select id="tierQuick" class="rec-select settings-select">
        <option value="quick" selected>Cepat — disarankan untuk cek sekilas</option>
        <option value="default">Standar — seimbang</option>
        <option value="complex">Mendalam — lebih lambat</option>
      </select>
    </div>

    <div class="settings-section">
      <label class="settings-label" for="recLangSetting">Bahasa Rekam &amp; Transkrip Suara</label>
      <select id="recLangSetting" class="rec-select settings-select">
        <option value="id-ID">Bahasa Indonesia</option>
        <option value="en-US">English (US)</option>
      </select>
    </div>

    <button class="btn btn-primary" id="settingsDone" type="button">Selesai</button>
  </div>
</div>


@yield('content')
<div class="toast" id="toast"></div>
@yield('scripts')
</body>
</html>