/**
 * mom.js — port 1:1 dari <script> mom-generator.html, tersambung backend (Task 11).
 * Aturan wiring: semua fetch membawa header X-CSRF-TOKEN dari meta csrf-token;
 * error non-2xx → setNotice merah (422 → pesan dari response, 401 → redirect /login);
 * proxy error (HTTP 200 + success:false) diperlakukan sebagai gagal (ruling T5).
 * Vendor: marked, DOMPurify, xlsx, mammoth, pdf.js, html2pdf — public/js/vendor/.
 */
let backendReady = false;        // endpoint backend merespons (probe GET /settings)
let hasValidConfig = false;      // base_url + api_key + chat_model + stt_base_url + stt_api_key + stt_model terisi (dari GET /settings)
let currentMeetingId = null;     // meeting aktif/terakhir (hasil generate atau transkrip audio)
let currentMeetingStatus = null; // status server terakhir yang diketahui
let submittedTranscript = null;  // transkrip yang dikirim saat generate (patokan isi #transkrip)
let controller = null;
let rawMarkdown = "";
let transcriptSegments = [];      // segmen transkrip bertimestamp (isi meeting aktif)
let activeSegmentIndex = -1;     // indeks segmen yang sedang disorot

const CSRF_TOKEN = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
const POLL_MS = 1500;             // interval polling status (brief: 1500 ms)
const QUEUE_WARN_MS = 5 * 60 * 1000; // queued > 5 menit → notice warn worker
const POLL_MAX_MS = 10 * 60 * 1000;  // batas aman polling agar tidak berjalan tanpa henti
const POLL_MAX_LONG_MS = 60 * 60 * 1000;  // batas polling berkas audio besar (chunking server)

const HARI_ID = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
const BULAN_ID = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

function formatTanggalID(isoDate) {
  if (!isoDate) return '';
  const [y, m, d] = isoDate.split('-').map(Number);
  const dateObj = new Date(y, m - 1, d);
  return `${HARI_ID[dateObj.getDay()]}, ${d} ${BULAN_ID[m - 1]} ${y}`;
}

const els = {
  nama: document.getElementById('nama'),
  tanggalInput: document.getElementById('tanggalInput'),
  tanggalDisplay: document.getElementById('tanggalDisplay'),
  waktuMulai: document.getElementById('waktuMulai'),
  waktuSelesai: document.getElementById('waktuSelesai'),
  waktuDurasi: document.getElementById('waktuDurasi'),
  lokasi: document.getElementById('lokasi'),
  pemimpin: document.getElementById('pemimpin'),
  notulen: document.getElementById('notulen'),
  peserta: document.getElementById('peserta'),
  agenda: document.getElementById('agenda'),
  transkrip: document.getElementById('transkrip'),
  charcount: document.getElementById('charcount'),
  generateBtn: document.getElementById('generateBtn'),
  stopBtn: document.getElementById('stopBtn'),
  noticeArea: document.getElementById('noticeArea'),
  docToolbar: document.getElementById('docToolbar'),
  docBody: document.getElementById('docBody'),
  statusDot: document.getElementById('statusDot'),
  statusText: document.getElementById('statusText'),
  copyBtn: document.getElementById('copyBtn'),
  downloadBtn: document.getElementById('downloadBtn'),
  printBtn: document.getElementById('printBtn'),
  downloadPdfBtn: document.getElementById('downloadPdfBtn'),
  downloadDocxBtn: document.getElementById('downloadDocxBtn'),
  transcribeAudioBtn: document.getElementById('transcribeAudioBtn'),
  retryTranscriptionBtn: document.getElementById('retryTranscriptionBtn'),
  continueToMomBtn: document.getElementById('continueToMomBtn'),
  toast: document.getElementById('toast'),
};

/* ---------- Timer Mulai / Selesai Rapat ---------- */
let meetingStart = null;
let meetingTimerInterval = null;

function pad2(n) { return n.toString().padStart(2, '0'); }
function formatJam(d) { return pad2(d.getHours()) + '.' + pad2(d.getMinutes()); }
function formatDurasi(ms) {
  const totalMin = Math.max(1, Math.round(ms / 60000));
  const jam = Math.floor(totalMin / 60);
  const menit = totalMin % 60;
  const parts = [];
  if (jam > 0) parts.push(jam + ' jam');
  if (menit > 0 || jam === 0) parts.push(menit + ' menit');
  return parts.join(' ');
}

const timerEls = {
  startBtn: document.getElementById('timerStartBtn'),
  stopBtn: document.getElementById('timerStopBtn'),
  live: document.getElementById('timerLive'),
};

timerEls.startBtn.addEventListener('click', () => {
  meetingStart = new Date();
  els.waktuMulai.value = formatJam(meetingStart);
  els.waktuSelesai.value = '';
  els.waktuDurasi.value = '';
  timerEls.startBtn.style.display = 'none';
  timerEls.stopBtn.style.display = 'inline-flex';
  clearInterval(meetingTimerInterval);
  meetingTimerInterval = setInterval(() => {
    const totalSec = Math.floor((Date.now() - meetingStart) / 1000);
    const h = pad2(Math.floor(totalSec / 3600));
    const m = pad2(Math.floor((totalSec % 3600) / 60));
    const s = pad2(totalSec % 60);
    timerEls.live.textContent = 'Berlangsung ' + h + ':' + m + ':' + s;
  }, 1000);
});

timerEls.stopBtn.addEventListener('click', () => {
  if (!meetingStart) return;
  const end = new Date();
  const durasi = formatDurasi(end - meetingStart);
  els.waktuSelesai.value = formatJam(end);
  els.waktuDurasi.value = durasi;
  clearInterval(meetingTimerInterval);
  timerEls.live.textContent = '';
  timerEls.stopBtn.style.display = 'none';
  timerEls.startBtn.style.display = 'inline-flex';
  meetingStart = null;
  showToast('Durasi rapat tercatat: ' + durasi);
});

els.tanggalInput.addEventListener('change', () => {
  const formatted = formatTanggalID(els.tanggalInput.value);
  els.tanggalDisplay.textContent = formatted || 'Pilih tanggal rapat';
});

els.transkrip.addEventListener('input', () => {
  els.charcount.textContent = els.transkrip.value.length.toLocaleString('id-ID') + ' karakter';
});

function showToast(msg) {
  els.toast.textContent = msg;
  els.toast.classList.add('show');
  setTimeout(() => els.toast.classList.remove('show'), 2200);
}

function setNotice(html, kind) {
  els.noticeArea.innerHTML = html ? `<div class="notice notice-${kind}">${html}</div>` : '';
}

function esc(value) {
  return String(value).replace(/[&<>"']/g, (c) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
  ));
}

class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
  }
}

/** Peta pesan error: 422 → pesan dari response (message/errors), lainnya → message/HTTP. */
function messageFromPayload(status, data) {
  if (status === 422) {
    if (data && data.message) return data.message;
    if (data && data.errors) {
      const flat = Object.values(data.errors).flat().filter(Boolean);
      if (flat.length) return flat.join(' ');
    }
    return 'Data tidak valid.';
  }
  if (data && data.message) return data.message;
  return 'Terjadi kesalahan (HTTP ' + status + ').';
}

/**
 * Fetch JSON ke backend: + X-CSRF-TOKEN, terima opsi {method, body, headers, signal, silent}.
 * 401/redirect login → pindah ke /login; non-2xx → setNotice merah lalu lempar ApiError;
 * HTTP 200 + success:false (proxy error, ruling T5) → perlakukan gagal serupa.
 */
async function apiFetch(url, options = {}) {
  const init = Object.assign({}, options, {
    headers: Object.assign(
      { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN },
      options.headers || {}
    ),
  });

  let res;
  try {
    res = await fetch(url, init);
  } catch (e) {
    if (e && e.name === 'AbortError') throw e;
    const message = 'Tidak dapat terhubung ke server.';
    if (!options.silent) setNotice(esc(message), 'error');
    throw new ApiError(message, 0);
  }

  if (res.status === 401 || (res.redirected && res.url.indexOf('/login') !== -1)) {
    window.location.href = '/login';
    throw new ApiError('Sesi Anda berakhir.', 401);
  }

  let data = null;
  const contentType = res.headers.get('content-type') || '';
  if (contentType.indexOf('application/json') !== -1) {
    try { data = await res.json(); } catch (e) { data = null; }
  }

  if (!res.ok) {
    const message = messageFromPayload(res.status, data);
    if (!options.silent) setNotice(esc(message), 'error');
    throw new ApiError(message, res.status);
  }

  if (data && data.success === false) {
    const message = data.message || 'Permintaan gagal.';
    if (!options.silent) setNotice(esc(message), 'error');
    throw new ApiError(message, res.status);
  }

  return data;
}

/**
 * Upload file (XHR) agar mendapat event progress: + X-CSRF-TOKEN, FormData field 'audio'.
 * Semantik error identik apiFetch: 401/redirect login → /login, non-2xx → setNotice + ApiError,
 * success:false → gagal; abort lewat signal → lempar AbortError (tanpa notice).
 * options: { onProgress(fraction 0..1), signal, silent }.
 */
function apiUpload(url, file, options = {}) {
  return new Promise(function (resolve, reject) {
    const xhr = new XMLHttpRequest();
    const fd = new FormData();
    fd.append('audio', file);

    xhr.open('POST', url, true);
    xhr.responseType = 'text';
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.setRequestHeader('X-CSRF-TOKEN', CSRF_TOKEN);

    if (options.onProgress) {
      xhr.upload.addEventListener('progress', function (e) {
        if (e.lengthComputable) options.onProgress(e.loaded / e.total);
      });
    }

    function abortError() {
      const err = new Error('Dibatalkan.');
      err.name = 'AbortError';
      return err;
    }

    if (options.signal) {
      if (options.signal.aborted) { reject(abortError()); return; }
      options.signal.addEventListener('abort', function () { xhr.abort(); });
    }

    xhr.addEventListener('abort', function () { reject(abortError()); });

    xhr.addEventListener('error', function () {
      if (options.signal && options.signal.aborted) { reject(abortError()); return; }
      const message = 'Tidak dapat terhubung ke server.';
      if (!options.silent) setNotice(esc(message), 'error');
      reject(new ApiError(message, 0));
    });

    xhr.addEventListener('load', function () {
      const status = xhr.status;
      if (status === 401 || (xhr.responseURL && xhr.responseURL.indexOf('/login') !== -1)) {
        window.location.href = '/login';
        reject(new ApiError('Sesi Anda berakhir.', 401));
        return;
      }

      let data = null;
      const contentType = xhr.getResponseHeader('content-type') || '';
      if (contentType.indexOf('application/json') !== -1 && xhr.responseText) {
        try { data = JSON.parse(xhr.responseText); } catch (e) { data = null; }
      }

      if (status < 200 || status >= 300) {
        const message = messageFromPayload(status, data);
        if (!options.silent) setNotice(esc(message), 'error');
        reject(new ApiError(message, status));
        return;
      }

      if (data && data.success === false) {
        const message = data.message || 'Permintaan gagal.';
        if (!options.silent) setNotice(esc(message), 'error');
        reject(new ApiError(message, status));
        return;
      }

      resolve(data);
    });

    xhr.send(fd);
  });
}

/**
 * Kirim FormData lewat fetch (body FormData, bukan objek).
 *
 * Dipakai untuk unggahan bertahap: setiap bagian dikirim sebagai permintaan
 * sendiri. Error mengikuti semantik apiFetch: 401 → /login, non-2xx → ApiError.
 */
async function apiUploadMultipart(url, formData, options = {}) {
  const init = {
    method: 'POST',
    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN },
    body: formData,
  };

  if (options.signal) {
    init.signal = options.signal;
  }

  let res;

  try {
    res = await fetch(url, init);
  } catch (e) {
    if (e && e.name === 'AbortError') throw e;
    const message = 'Tidak dapat terhubung ke server.';
    if (!options.silent) setNotice(esc(message), 'error');
    throw new ApiError(message, 0);
  }

  if (res.status === 401 || (res.redirected && res.url.indexOf('/login') !== -1)) {
    window.location.href = '/login';
    throw new ApiError('Sesi Anda berakhir.', 401);
  }

  let data = null;
  const contentType = res.headers.get('content-type') || '';

  if (contentType.indexOf('application/json') !== -1) {
    try { data = await res.json(); } catch (e) { data = null; }
  }

  if (!res.ok) {
    const message = messageFromPayload(res.status, data);
    if (!options.silent) setNotice(esc(message), 'error');
    throw new ApiError(message, res.status);
  }

  if (data && data.success === false) {
    const message = data.message || 'Permintaan gagal.';
    if (!options.silent) setNotice(esc(message), 'error');
    throw new ApiError(message, res.status);
  }

  return data;
}

/**
 * Unggah audio secara bertahap (chunked upload).
 *
 * Berkas dipecah menjadi bagian 5 MB lalu dikirim satu per satu. Ini membuat
 * unggahan berkas besar:
 * - tidak terpaku batas `post_max_size` per permintaan;
 * - dapat diulang bila koneksi terputus (bagian yang sama dikirim ulang);
 * - menampilkan progres yang akurat.
 *
 * options: { onProgress(fraction 0..1), onPhase(text), signal, fields }.
 */
function apiUploadChunked(url, completeUrl, file, options = {}) {
  const CHUNK_BYTES = 5 * 1024 * 1024;
  const uploadId = (crypto.randomUUID
    ? crypto.randomUUID()
    : 'u' + Date.now().toString(16) + Math.random().toString(16).slice(2));

  const total = file.size;
  const totalChunks = Math.max(1, Math.ceil(total / CHUNK_BYTES));
  let sent = 0;

  function uploadChunk(index) {
    const start = index * CHUNK_BYTES;
    const end = Math.min(total, start + CHUNK_BYTES);
    const blob = file.slice(start, end);

    const fd = new FormData();
    fd.append('upload_id', uploadId);
    fd.append('chunk', blob, 'chunk-' + index + '.bin');

    return apiUploadMultipart('/mom/audio/chunk', fd, options).then(function () {
      sent = end;

      if (options.onProgress) {
        options.onProgress(total > 0 ? sent / total : 1);
      }

      if (index + 1 < totalChunks) {
        return uploadChunk(index + 1);
      }

      if (options.onPhase) {
        options.onPhase('Menyelesaikan unggahan…');
      }

      const fd2 = new FormData();
      fd2.append('upload_id', uploadId);
      fd2.append('filename', file.name || 'audio.bin');

      const fields = options.fields || {};

      Object.keys(fields).forEach(function (key) {
        const value = fields[key];

        if (value !== null && value !== undefined && value !== '') {
          fd2.append(key, value);
        }
      });

      return apiUploadMultipart(completeUrl, fd2, options);
    });
  }

  if (options.onPhase) {
    options.onPhase('Mengunggah ' + formatBytes(total) + '…');
  }

  return uploadChunk(0);
}

/* ---------- Pengaturan (settings) ---------- */
const settings = {
  tierFull: 'complex',
  tierQuick: 'quick',
  recLang: 'id-ID',
};

let serverSettings = null; // payload terakhir GET/POST /settings

function loadSettings() {
  try {
    const raw = localStorage.getItem('mom-app-settings');
    if (raw) {
      const saved = JSON.parse(raw);
      Object.assign(settings, saved);
    }
  } catch (e) { /* localStorage unavailable — use defaults */ }
}

function saveSettings() {
  try { localStorage.setItem('mom-app-settings', JSON.stringify(settings)); } catch (e) { /* ignore */ }
}

const settingsEls = {
  btn: document.getElementById('settingsBtn'),
  overlay: document.getElementById('settingsOverlay'),
  close: document.getElementById('settingsClose'),
  done: document.getElementById('settingsDone'),
  tierFull: document.getElementById('tierFull'),
  tierQuick: document.getElementById('tierQuick'),
  recLangSetting: document.getElementById('recLangSetting'),
  connDot: document.getElementById('connDot'),
  connText: document.getElementById('connText'),
  connRecheck: document.getElementById('connRecheck'),
  providerChat: document.getElementById('providerChatSetting'),
  providerStt: document.getElementById('providerSttSetting'),
  connChatDot: document.getElementById('connChatDot'),
  connChatText: document.getElementById('connChatText'),
  connSttDot: document.getElementById('connSttDot'),
  connSttText: document.getElementById('connSttText'),
  connProviderHint: document.getElementById('connProviderHint'),
  baseUrl: document.getElementById('baseUrlSetting'),
  apiKey: document.getElementById('apiKeySetting'),
  apiKeyHint: document.getElementById('apiKeyHint'),
  sttBaseUrl: document.getElementById('sttBaseUrlSetting'),
  sttApiKey: document.getElementById('sttApiKeySetting'),
  sttApiKeyHint: document.getElementById('sttApiKeyHint'),
  chatModel: document.getElementById('chatModelSetting'),
  chatModelManual: document.getElementById('chatModelManual'),
  sttModel: document.getElementById('sttModelSetting'),
  sttModelManual: document.getElementById('sttModelManual'),
  sttUnsupportedWarn: document.getElementById('sttUnsupportedWarn'),
};

function closeSettings() { settingsEls.overlay.classList.remove('show'); }

function nonEmpty(value) {
  return typeof value === 'string' && value.trim() !== '';
}

/** Gerbang config AI di sisi klien mengikuti definisi backend (6 field terisi: dua blok slot). */
function computeHasValidConfig(data) {
  return !!(data && nonEmpty(data.base_url) && data.has_key && nonEmpty(data.chat_model)
    && nonEmpty(data.stt_base_url) && data.stt_has_key && nonEmpty(data.stt_model));
}

/** Render select provider dari katalog server (semua provider, urutan katalog). */
function renderProviderOptions(selectEl, providers, currentId) {
  const list = (providers || []).slice();
  if (!list.length) return;
  selectEl.innerHTML = '';
  list.forEach((p) => {
    const option = document.createElement('option');
    option.value = p.id;
    option.textContent = p.label;
    selectEl.appendChild(option);
  });
  if (currentId && list.some((p) => p.id === currentId)) selectEl.value = currentId;
}

/** Tampilkan baris status per slot (dot ok/bad + pesan); show=false menyembunyikan barisnya. */
function setSlotStatus(slot, ok, message, show) {
  const dot = slot === 'chat' ? settingsEls.connChatDot : settingsEls.connSttDot;
  const text = slot === 'chat' ? settingsEls.connChatText : settingsEls.connSttText;
  dot.className = 'dot ' + (ok ? 'ok' : 'bad');
  text.textContent = message;
  if (show !== false) dot.parentElement.style.display = '';
}

function hideSlotStatus() {
  settingsEls.connChatDot.parentElement.style.display = 'none';
  settingsEls.connSttDot.parentElement.style.display = 'none';
}

/** Isi modal dari payload /settings; server = sumber kebenaran (modal menimpa localStorage). */
function applyServerSettings(data) {
  if (!data) return;
  serverSettings = data;
  settingsEls.baseUrl.value = data.base_url || '';
  applyKeyField(settingsEls.apiKey, data.has_key, data.api_key_prefix);
  settingsEls.sttBaseUrl.value = data.stt_base_url || '';
  applyKeyField(settingsEls.sttApiKey, data.stt_has_key, data.stt_api_key_prefix);
  if (data.providers && data.providers.length) {
    renderProviderOptions(settingsEls.providerChat, data.providers, data.provider_chat);
    renderProviderOptions(settingsEls.providerStt, data.providers, data.provider_stt);
    const chatMeta = data.providers.find((p) => p.id === data.provider_chat);
    if (chatMeta && settingsEls.connProviderHint) {
      settingsEls.connProviderHint.textContent = 'Provider Chat/MoM aktif: ' + chatMeta.label
        + ' — Aplikasi tersambung ke layanan AI kompatibel OpenAI memakai Base URL & API Key milik Anda sendiri.'
        + ' Chat/MoM dan Transkripsi Audio diatur terpisah di bawah; API key disimpan terenkripsi per akun dan tidak pernah ditampilkan kembali utuh.';
    }
  }
  settings.tierFull = data.quality_tier_full || settings.tierFull;
  settings.tierQuick = data.quality_tier_quick || settings.tierQuick;
  settings.recLang = data.rec_lang || settings.recLang;
  settingsEls.tierFull.value = settings.tierFull;
  settingsEls.tierQuick.value = settings.tierQuick;
  settingsEls.recLangSetting.value = settings.recLang;
  saveSettings();
  hasValidConfig = computeHasValidConfig(data);
}

/**
 * Kolom API key: menampilkan 20 digit awal key yang tersimpan, atau meminta
 * input bila belum ada key.
 *
 * Kolom bertipe "text" selama isinya hanya prefix yang ditampilkan (aman
 * ditampilkan), dan berubah menjadi "password" begitu pengguna menyuntingnya.
 */
function applyKeyField(input, hasKey, prefix) {
  const saved = hasKey && prefix ? prefix : '';

  input.value = saved;
  input.type = saved ? 'text' : 'password';
  input.dataset.savedPrefix = saved;
  input.dataset.dirty = '0';
  input.placeholder = saved
    ? '20 digit awal: ' + saved
    : 'Silahkan input API Key';

  const hint = input.id === 'apiKeySetting'
    ? settingsEls.apiKeyHint
    : settingsEls.sttApiKeyHint;

  if (hint) {
    hint.style.display = 'block';
    hint.textContent = hasKey
      ? 'API key tersimpan. Kolom menampilkan 20 digit awal — biarkan untuk mempertahankan key yang ada.'
      : 'Silahkan input API Key.';
  }
}

/**
 * Saat kolom API key diklik, isian prefix dikosongkan.
 *
 * Tanpa ini, menempelkan key baru di belakang prefix lama menghasilkan
 * "prefix + key_baru" yang tersimpan dan ditolak provider sebagai 401.
 * Pola ini sama dengan password manager: field kosong saat disentuh.
 */
function prepareKeyFieldForInput(input) {
  const prefix = input.dataset.savedPrefix || '';

  if (!prefix || input.value !== prefix) {
    return;
  }

  input.value = '';
  input.dataset.dirty = '1';
  input.type = 'password';
  input.placeholder = 'tempel API key lengkap';
}

/**
 * Key dianggap tersimpan bila isinya masih sama dengan prefix yang
 * ditampilkan. Nilai yang tidak lagi sama berarti pengguna menyunting key.
 */
function keyFieldValue(input) {
  const value = input.value.trim();

  if (value === '') {
    return '';
  }

  if (input.dataset.dirty === '1') {
    return value;
  }

  if (value === input.dataset.savedPrefix) {
    return '';
  }

  return value;
}

/** Update gerbang generate + tampilan dot/koneksi sesuai backendReady & hasValidConfig. */
function refreshConfigGates() {
  const aiOk = backendReady && hasValidConfig;
  els.generateBtn.disabled = !aiOk;

  if (aiOk) {
    if (els.noticeArea.textContent.indexOf('Fitur AI belum dikonfigurasi') !== -1) setNotice('', null);
    settingsEls.connDot.className = 'dot pending';
    settingsEls.connText.textContent = 'Konfigurasi AI tersimpan — tekan Periksa Ulang untuk menguji koneksi.';
    return;
  }

  settingsEls.connDot.className = 'dot bad';
  settingsEls.connText.textContent = backendReady
    ? 'Belum dikonfigurasi — isi Base URL, API Key, serta model chat dan STT.'
    : 'Tidak terhubung ke server — muat ulang halaman.';
  setNotice(backendReady ? 'Fitur AI belum dikonfigurasi…' : 'Tidak dapat terhubung ke server.', 'warn');
}

function currentModelValue(selectEl, manualEl) {
  return manualEl.style.display !== 'none' ? manualEl.value.trim() : selectEl.value;
}

/** Isi select model; fallback input manual bila daftar kosong/gagal/manual:true.
 *  combos (opsional, slot chat) → optgroup "Combo" di atas "Model lainnya". */
function populateModelControls(selectEl, manualEl, models, current, forceManual, combos) {
  const searchInput = document.getElementById(selectEl.dataset.searchInput || '');
  const searchHint = document.getElementById(selectEl.dataset.searchHint || '');
  const trigger = document.getElementById(selectEl.dataset.pickerTrigger || '');
  const panel = document.getElementById(selectEl.dataset.pickerPanel || '');

  if (forceManual || !models || !models.length) {
    selectEl.style.display = 'none';
    manualEl.style.display = 'block';
    manualEl.value = current || '';
    modelCatalog.set(selectEl, { models: [], combos: [] });

    if (trigger) trigger.style.display = 'none';
    if (panel) panel.style.display = 'none';

    if (searchInput) {
      searchInput.style.display = 'none';
      searchInput.value = '';
    }

    if (searchHint) {
      searchHint.style.display = 'none';
      searchHint.textContent = '';
    }

    return;
  }

  if (searchInput) {
    searchInput.style.display = '';
  }

  const list = models.slice();
  const comboIds = (combos || []).filter((id) => list.indexOf(id) !== -1);
  const restIds = list.filter((id) => comboIds.indexOf(id) === -1);
  const selected = (current && list.indexOf(current) !== -1) ? current : list[0];
  modelCatalog.set(selectEl, { models: list, combos: comboIds, selected: selected });

  // Select asli disembunyikan sebagai sumber nilai; tombol+picker yang tampil.
  selectEl.innerHTML = '';
  const appendOption = (parent, id) => {
    const option = document.createElement('option');
    option.value = id;
    option.textContent = id;
    parent.appendChild(option);
  };

  if (comboIds.length) {
    const comboGroup = document.createElement('optgroup');
    comboGroup.label = 'Combo';
    comboIds.forEach((id) => appendOption(comboGroup, id));
    selectEl.appendChild(comboGroup);
    const restGroup = document.createElement('optgroup');
    restGroup.label = 'Model lainnya';
    restIds.forEach((id) => appendOption(restGroup, id));
    selectEl.appendChild(restGroup);
  } else {
    list.forEach((id) => appendOption(selectEl, id));
  }

  selectEl.value = selected;
  selectEl.style.display = 'none';
  manualEl.style.display = 'none';

  if (trigger) {
    trigger.style.display = '';
    trigger.textContent = selected;
  }

  applyModelSearch(selectEl);
}
/**
 * Daftar model lengkap per select, dipakai untuk membangun ulang opsi saat
 * pencarian berubah.
 */
const modelCatalog = new WeakMap();

/**
 * Picker model: tombol yang menampilkan model terpilih, plus panel berisi
 * kolom pencarian dan daftar opsi. Panel hanya muncul ketika dropdown aktif.
 *
 * Elemen <select> asli tetap ada (tersembunyi) sebagai sumber nilai supaya
 * seluruh pemanggil lama tidak berubah.
 */
const modelPickers = new WeakMap();

/**
 * Saring opsi select sesuai teks pencarian dan tampilkan sebagai daftar kustom.
 */
function applyModelSearch(selectEl) {
  const entry = modelCatalog.get(selectEl);

  if (!entry || !entry.models.length) {
    return;
  }

  const picker = modelPickers.get(selectEl);
  const input = document.getElementById(selectEl.dataset.searchInput || '');
  const hint = document.getElementById(selectEl.dataset.searchHint || '');
  const query = (input ? input.value : '').trim().toLowerCase();
  const rawQuery = input ? input.value.trim() : '';
  const current = selectEl.value;

  const matches = entry.models.filter((id) => !query || id.toLowerCase().indexOf(query) !== -1);

  // Model yang sedang terpilih tetap dipertahankan sebagai opsi tersendiri
  // supaya pilihan pengguna tidak hilang saat sedang menyaring.
  const active = current || entry.selected;
  const preserved = active && matches.indexOf(active) === -1 ? active : null;

  const list = picker ? picker.list : null;

  if (list) {
    list.innerHTML = '';

    const addItem = (id, label, preservedFlag) => {
      const item = document.createElement('div');
      item.setAttribute('role', 'option');
      item.dataset.modelId = id;

      if (preservedFlag) {
        item.dataset.preserved = '1';
      }

      item.style.cssText = 'padding:6px 8px; cursor:pointer; border-radius:3px; font-size:0.84rem; color:var(--ink-soft);';
      item.textContent = label;
      item.addEventListener('mouseenter', () => { item.style.background = 'var(--green-wash)'; });
      item.addEventListener('mouseleave', () => { item.style.background = 'transparent'; });
      item.addEventListener('click', () => {
        selectEl.value = id;
        selectEl.dispatchEvent(new Event('change'));
        closeModelPicker(selectEl);
      });
      list.appendChild(item);
    };

    const addGroup = (label, ids) => {
      if (!ids.length) {
        return;
      }

      if (label) {
        const heading = document.createElement('div');
        heading.textContent = label;
        heading.style.cssText = 'padding:6px 8px 2px; font-size:0.7rem; text-transform:uppercase; letter-spacing:0.04em; color:var(--ink-faint);';
        list.appendChild(heading);
      }

      ids.forEach((id) => addItem(id, id, false));
    };

    if (preserved) {
      addItem(preserved, preserved + ' (model tersimpan)', true);
    }

    const comboMatches = entry.combos.filter((id) => matches.indexOf(id) !== -1);
    const restMatches = matches.filter((id) => comboMatches.indexOf(id) === -1);

    if (comboMatches.length) {
      addGroup('Combo', comboMatches);
    }

    if (restMatches.length) {
      addGroup(comboMatches.length ? 'Model lainnya' : '', restMatches);
    }

    if (!list.children.length) {
      const empty = document.createElement('div');
      empty.textContent = 'Tidak ada model yang cocok.';
      empty.style.cssText = 'padding:8px; font-size:0.82rem; color:var(--ink-faint);';
      list.appendChild(empty);
    }
  }

  if (!hint) {
    return;
  }

  if (!rawQuery) {
    hint.style.display = 'none';
    hint.textContent = '';

    return;
  }

  hint.style.display = 'block';
  hint.textContent = matches.length > 0
    ? `${matches.length} dari ${entry.models.length} model cocok dengan "${rawQuery}".`
    : `Tidak ada model yang cocok dengan "${rawQuery}".`;
}

/**
 * Tampilkan panel pencarian + daftar opsi di bawah tombol picker.
 */
function openModelPicker(selectEl) {
  const picker = modelPickers.get(selectEl);

  if (!picker) {
    return;
  }

  picker.panel.style.display = 'block';
  picker.trigger.setAttribute('aria-expanded', 'true');
  picker.search.value = '';
  applyModelSearch(selectEl);
  picker.search.focus();
}

/**
 * Tutup panel picker.
 */
function closeModelPicker(selectEl) {
  const picker = modelPickers.get(selectEl);

  if (!picker) {
    return;
  }

  picker.panel.style.display = 'none';
  picker.trigger.setAttribute('aria-expanded', 'false');
}

/**
 * Sambungkan kolom pencarian dengan select model miliknya.
 */
function bindModelSearch(selectEl) {
  const input = document.getElementById(selectEl.dataset.searchInput || '');
  const trigger = document.getElementById(selectEl.dataset.pickerTrigger || '');
  const panel = document.getElementById(selectEl.dataset.pickerPanel || '');
  const list = document.getElementById(selectEl.dataset.pickerList || '');

  if (!input || input.dataset.bound === '1') {
    return;
  }

  input.dataset.bound = '1';
  modelPickers.set(selectEl, { trigger: trigger, panel: panel, list: list, search: input });

  input.addEventListener('input', () => applyModelSearch(selectEl));
  input.addEventListener('search', () => applyModelSearch(selectEl));

  // Model yang dipilih pengguna menjadi acuan "model tersimpan" berikutnya.
  selectEl.addEventListener('change', () => {
    const entry = modelCatalog.get(selectEl);

    if (entry) {
      entry.selected = selectEl.value;
    }

    if (trigger) {
      trigger.textContent = selectEl.value;
    }
  });

  if (trigger) {
    trigger.addEventListener('click', () => {
      if (panel && panel.style.display !== 'none') {
        closeModelPicker(selectEl);
      } else {
        openModelPicker(selectEl);
      }
    });

    trigger.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowDown' || event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        openModelPicker(selectEl);
      }
    });
  }

  input.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      closeModelPicker(selectEl);

      return;
    }

    if (event.key !== 'Enter') {
      return;
    }

    event.preventDefault();

    // Pilih item pertama yang cocok dengan pencarian. Opsi "model tersimpan"
    // yang dipertahankan dan heading grup tidak ikut dipilih.
    const first = list
      ? Array.from(list.children).find((o) => o.dataset && o.dataset.modelId && !o.dataset.preserved)
      : null;

    if (first) {
      selectEl.value = first.dataset.modelId;
      selectEl.dispatchEvent(new Event('change'));
      closeModelPicker(selectEl);
    }
  });

  // Klik di luar panel menutupnya.
  document.addEventListener('click', (event) => {
    const picker = modelPickers.get(selectEl);

    if (!picker || !picker.panel || picker.panel.style.display === 'none') {
      return;
    }

    if (!picker.panel.contains(event.target) && picker.trigger && !picker.trigger.contains(event.target)) {
      closeModelPicker(selectEl);
    }
  });
}

/** POST /settings — api_key kosong/tidak dikirim = key lama dipertahankan oleh backend. */
async function persistSettings() {
  const payload = {
    provider_chat: settingsEls.providerChat.value,
    base_url: settingsEls.baseUrl.value.trim() || null,
    chat_model: currentModelValue(settingsEls.chatModel, settingsEls.chatModelManual) || null,
    provider_stt: settingsEls.providerStt.value,
    stt_base_url: settingsEls.sttBaseUrl.value.trim() || null,
    stt_model: currentModelValue(settingsEls.sttModel, settingsEls.sttModelManual) || null,
    quality_tier_full: settingsEls.tierFull.value,
    quality_tier_quick: settingsEls.tierQuick.value,
    rec_lang: settingsEls.recLangSetting.value,
  };
  const key = keyFieldValue(settingsEls.apiKey);
  if (key) payload.api_key = key;
  const sttKey = keyFieldValue(settingsEls.sttApiKey);
  if (sttKey) payload.stt_api_key = sttKey;

  const json = await apiFetch('/settings', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  });

  applyServerSettings(json.data);
  refreshConfigGates();
  return json;
}

/** Ganti provider slot → isi Base URL preset (kustom: biarkan nilai sekarang), simpan, lalu refresh daftar model. */
function onProviderChange(slot) {
  const isStt = slot === 'stt';
  const providers = (serverSettings && serverSettings.providers) || [];
  const id = isStt ? settingsEls.providerStt.value : settingsEls.providerChat.value;
  const meta = providers.find((p) => p.id === id);
  if (meta && meta.base) (isStt ? settingsEls.sttBaseUrl : settingsEls.baseUrl).value = meta.base;
  persistSettings();
  scheduleModelLoad(slot, true);
}

/** Timer + token anti-race per slot: respons basi (ketikan/provider baru) dibuang. */
const modelFetchState = { chat: { timer: null, token: 0 }, stt: { timer: null, token: 0 } };

/** Jadwalkan fetch daftar model slot (debounce 600ms); autoPersist=true hanya untuk aksi user. */
function scheduleModelLoad(slot, autoPersist) {
  const state = modelFetchState[slot];
  clearTimeout(state.timer);
  state.timer = setTimeout(() => fetchSlotModels(slot, autoPersist), 600);
}

/**
 * Ambil daftar model satu slot dari /settings/models[/stt].
 * Query memakai nilai form bila terisi (base_url/api_key), selain itu config tersimpan.
 * Sukses → isi kontrol + peringatan unsupported (+ auto-save bila dipicu aksi user);
 * gagal → daftar lama TIDAK dikosongkan (bila belum pernah ada → input manual) + status error.
 */
async function fetchSlotModels(slot, autoPersist) {
  const isStt = slot === 'stt';
  const state = modelFetchState[slot];
  const token = ++state.token;
  const baseEl = isStt ? settingsEls.sttBaseUrl : settingsEls.baseUrl;
  const keyEl = isStt ? settingsEls.sttApiKey : settingsEls.apiKey;
  const query = new URLSearchParams();
  if (baseEl.value.trim()) query.set('base_url', baseEl.value.trim());
  const slotKey = keyFieldValue(keyEl);
  if (slotKey) query.set('api_key', slotKey);
  const path = (isStt ? '/settings/models/stt' : '/settings/models') + (query.toString() ? '?' + query.toString() : '');

  try {
    const json = await apiFetch(path, { silent: true });
    if (token !== state.token) return;

    const data = json.data || {};
    const saved = (serverSettings || {})[isStt ? 'stt_model' : 'chat_model'];

    if (isStt) {
      settingsEls.sttUnsupportedWarn.style.display = data.unsupported ? 'block' : 'none';
    }

    populateModelControls(
      isStt ? settingsEls.sttModel : settingsEls.chatModel,
      isStt ? settingsEls.sttModelManual : settingsEls.chatModelManual,
      data.models,
      saved,
      isStt ? !!data.manual : false,
      data.combos,
    );

    if (autoPersist) {
      const shown = currentModelValue(
        isStt ? settingsEls.sttModel : settingsEls.chatModel,
        isStt ? settingsEls.sttModelManual : settingsEls.chatModelManual,
      );
      if (shown && shown !== saved) persistSettings().catch(() => {});
    }
  } catch (e) {
    if (token !== state.token) return;

    const sel = isStt ? settingsEls.sttModel : settingsEls.chatModel;
    const man = isStt ? settingsEls.sttModelManual : settingsEls.chatModelManual;

    if (!sel.options.length && man.style.display === 'none') {
      populateModelControls(sel, man, null, (serverSettings || {})[isStt ? 'stt_model' : 'chat_model'], true);
    }

    setSlotStatus(slot, false, e.message || (isStt ? 'Gagal memuat daftar model transkripsi.' : 'Gagal memuat daftar model chat.'));
  }
}

/** Saat modal dibuka: ambil daftar model chat & STT dari config tersimpan (tanpa auto-save). */
async function loadModelOptions() {
  await Promise.all([fetchSlotModels('chat', false), fetchSlotModels('stt', false)]);
}

async function openSettings() {
  settingsEls.overlay.classList.add('show');
  hideSlotStatus();
  settingsEls.connDot.className = 'dot pending';
  settingsEls.connText.textContent = 'Memeriksa koneksi…';
  try {
    const json = await apiFetch('/settings', { silent: true });
    applyServerSettings(json.data);
    backendReady = true;
  } catch (e) {
    if (e.status === 401) return; // apiFetch sedang mengalihkan ke /login
    backendReady = false;
  }
  refreshConfigGates();
  await loadModelOptions();
}

settingsEls.btn.addEventListener('click', openSettings);
settingsEls.close.addEventListener('click', closeSettings);
settingsEls.done.addEventListener('click', closeSettings);
settingsEls.overlay.addEventListener('click', (e) => { if (e.target === settingsEls.overlay) closeSettings(); });

settingsEls.tierFull.addEventListener('change', () => { settings.tierFull = settingsEls.tierFull.value; saveSettings(); persistSettings(); });
settingsEls.tierQuick.addEventListener('change', () => { settings.tierQuick = settingsEls.tierQuick.value; saveSettings(); persistSettings(); });
settingsEls.recLangSetting.addEventListener('change', () => { settings.recLang = settingsEls.recLangSetting.value; saveSettings(); persistSettings(); });
settingsEls.baseUrl.addEventListener('change', () => { persistSettings(); scheduleModelLoad('chat', true); });
settingsEls.providerChat.addEventListener('change', () => onProviderChange('chat'));
settingsEls.providerStt.addEventListener('change', () => onProviderChange('stt'));
settingsEls.sttBaseUrl.addEventListener('change', () => { persistSettings(); scheduleModelLoad('stt', true); });
settingsEls.chatModel.addEventListener('change', () => persistSettings());
settingsEls.chatModelManual.addEventListener('change', () => persistSettings());
settingsEls.sttModel.addEventListener('change', () => persistSettings());
settingsEls.sttModelManual.addEventListener('change', () => persistSettings());
settingsEls.apiKey.addEventListener('focus', () => prepareKeyFieldForInput(settingsEls.apiKey));
settingsEls.apiKey.addEventListener('input', () => {
  settingsEls.apiKey.dataset.dirty = '1';
  settingsEls.apiKey.type = 'password';
});
settingsEls.sttApiKey.addEventListener('focus', () => prepareKeyFieldForInput(settingsEls.sttApiKey));
settingsEls.sttApiKey.addEventListener('input', () => {
  settingsEls.sttApiKey.dataset.dirty = '1';
  settingsEls.sttApiKey.type = 'password';
});
settingsEls.apiKey.addEventListener('change', () => {
  if (keyFieldValue(settingsEls.apiKey)) { persistSettings(); scheduleModelLoad('chat', true); }
});
settingsEls.sttApiKey.addEventListener('change', () => {
  if (keyFieldValue(settingsEls.sttApiKey)) { persistSettings(); scheduleModelLoad('stt', true); }
});

/** Periksa Ulang = simpan pengaturan lalu POST /settings/test → dot agregat + dua baris status per slot. */
settingsEls.connRecheck.addEventListener('click', async () => {
  try {
    await persistSettings();
  } catch (e) {
    if (e.status === 401) return;
    hideSlotStatus();
    settingsEls.connDot.className = 'dot bad';
    settingsEls.connText.textContent = e.message || 'Gagal menyimpan pengaturan.';
    return;
  }

  settingsEls.connDot.className = 'dot pending';
  settingsEls.connText.textContent = 'Menguji koneksi…';

  try {
    const json = await apiFetch('/settings/test', { method: 'POST', silent: true });
    const data = json.data || {};
    const chatOk = !!data.chat;
    const sttOk = !!data.stt;
    settingsEls.connDot.className = 'dot ' + (chatOk && sttOk ? 'ok' : 'bad');
    settingsEls.connText.textContent = data.message || (chatOk && sttOk ? 'Koneksi OK.' : 'Koneksi gagal.');
    setSlotStatus('chat', chatOk, data.chat_message || (chatOk ? 'Chat OK.' : 'Chat gagal.'));
    setSlotStatus('stt', sttOk, data.stt_message || (sttOk ? 'STT OK.' : 'STT gagal.'));
  } catch (e) {
    if (e.status === 401) return;
    hideSlotStatus();
    settingsEls.connDot.className = 'dot bad';
    settingsEls.connText.textContent = e.message || 'Koneksi gagal.';
  }
});

async function init() {
  loadSettings();
  settingsEls.tierFull.value = settings.tierFull;
  settingsEls.tierQuick.value = settings.tierQuick;
  settingsEls.recLangSetting.value = settings.recLang;

  // Kolom pencarian model tersambung ke select chat & STT.
  bindModelSearch(settingsEls.chatModel);
  bindModelSearch(settingsEls.sttModel);

  // Sorotan segmen transkrip mengikuti posisi playback.
  const audioPlayer = document.getElementById('audioPlayer');

  if (audioPlayer) {
    audioPlayer.addEventListener('timeupdate', syncSegmentWithPlayback);
  }

  // Status awal sampai probe backend selesai: generate disabled + notice default.
  els.generateBtn.disabled = true;
  settingsEls.connDot.className = 'dot pending';
  settingsEls.connText.textContent = 'Memeriksa koneksi…';
  setNotice('Fitur AI belum dikonfigurasi…', 'warn');

  try {
    const json = await apiFetch('/settings', { silent: true });
    applyServerSettings(json.data);
    backendReady = true;
  } catch (e) {
    if (e.status === 401) return; // apiFetch sedang mengalihkan ke /login
    backendReady = false;
  }
  refreshConfigGates();
}
init();

function renderMarkdown(md, target) {
  const el = target || els.docBody;
  try {
    if (!window.DOMPurify) {
      // Catatan: DOMPurify gagal dimuat — tampilkan markdown mentah sebagai teks, jangan suntik HTML.
      el.textContent = md;
      return;
    }
    el.innerHTML = DOMPurify.sanitize(marked.parse(md));
  } catch (e) {
    el.textContent = md;
  }
}

const EMPTY_PLACEHOLDER = '<div class="empty-state"><div class="glyph">MoM</div><p>Dokumen Minutes of Meeting akan tersusun di sini setelah Anda mengisi data rapat dan menekan "Buat MoM".</p></div>';
const GENERATING_PLACEHOLDER = '<div class="empty-state"><div class="glyph">MoM</div><p>Sedang menganalisis transkrip dan menyusun dokumen…</p></div>';
const TRANSCRIBING_PLACEHOLDER = '<div class="empty-state"><div class="glyph">MoM</div><p>Mengunggah dan menranskripsi audio…</p></div>';

/** UI saat pipeline berjalan: toolbar tampil, tombol Hentikan aktif, PDF dikunci. */
function setRunUi(statusText, placeholderHtml) {
  els.generateBtn.style.display = 'none';
  els.stopBtn.style.display = 'inline-flex';
  els.docToolbar.style.display = 'flex';
  els.statusDot.className = 'dot live';
  els.statusText.textContent = statusText;
  els.downloadPdfBtn.disabled = true;
  if (!rawMarkdown.trim()) els.docBody.innerHTML = placeholderHtml;
}

/* ---------- Bar progres transkrip (hanya mode 'transcribe') ---------- */
const TP = {
  UPLOAD_MAX: 20,
  QUEUE: 20,
  CRAWL_START: 30,
  CRAWL_CAP: 95,
  DONE: 100,
  CRAWL_INTERVAL_MS: 400,
};

const tpBar = (function () {
  const wrap = document.getElementById('transcribeProgress');
  const fill = document.getElementById('transcribeFill');
  const pctEl = document.getElementById('transcribePct');
  let crawlTimer = null;
  let current = 0;

  function stopCrawl() {
    if (crawlTimer) { clearInterval(crawlTimer); crawlTimer = null; }
  }

  /** Tulis persen (integer 0..100) ke fill + label; 100 → stop crawl + class tp-done. */
  function setPct(n) {
    current = Math.max(0, Math.min(100, Math.round(n)));
    fill.style.width = current + '%';
    pctEl.textContent = current + '%';
    wrap.setAttribute('aria-valuenow', String(current));
    if (current >= TP.DONE) {
      stopCrawl();
      wrap.classList.add('tp-done');
    }
  }

  function show() { wrap.style.display = 'flex'; }
  function hide() { wrap.style.display = 'none'; }

  /** Pakai persen dari server (mode transcribe): hentikan crawl lalu set nilai. */
  function drive(n) {
    stopCrawl();
    setPct(n);
  }

  /** Crawl +1%/tick mulai dari CRAWL_START, berhenti sendiri di CRAWL_CAP (idempoten). */
  function startCrawl() {
    if (crawlTimer) return;
    if (current < TP.CRAWL_START) setPct(TP.CRAWL_START);
    crawlTimer = setInterval(function () {
      if (current >= TP.CRAWL_CAP) { stopCrawl(); return; }
      setPct(current + 1);
    }, TP.CRAWL_INTERVAL_MS);
  }

  /** Hentikan crawl, set 0%, sembunyikan (dipakai gagal/hentikan/reset form). */
  function reset() {
    stopCrawl();
    wrap.classList.remove('tp-done');
    setPct(0);
    hide();
  }

  return { show: show, setPct: setPct, startCrawl: startCrawl, drive: drive, hide: hide, reset: reset };
})();

/* ---------- Modal progres: upload → pecah audio → susun MoM ---------- */
const tpModal = (function () {
  const overlay = document.getElementById('progressOverlay');
  const title = document.getElementById('progressTitle');
  const dot = document.getElementById('progressDot');
  const text = document.getElementById('progressText');
  const stopBtn = document.getElementById('progressStop');
  const closeBtn = document.getElementById('progressClose');
  let closeTimer = null;

  function clearTimer() {
    if (closeTimer) { clearTimeout(closeTimer); closeTimer = null; }
  }

  /** Selaraskan dot + teks di modal dengan toolbar dokumen (sumber kebenaran). */
  function sync() {
    dot.className = els.statusDot.className;
    text.textContent = els.statusText.textContent;
  }

  function open(kind) {
    clearTimer();
    title.textContent = kind === 'generate' ? 'Proses Penyusunan MoM' : 'Proses Transkripsi Audio';
    stopBtn.style.display = 'inline-flex';
    sync();
    overlay.classList.add('show');
  }

  function close() {
    clearTimer();
    stopBtn.style.display = 'none';
    overlay.classList.remove('show');
  }

  /** Akhiri proses: sembunyikan tombol Hentikan, tutup setelah delay (0 = langsung). */
  function finish(delayMs) {
    stopBtn.style.display = 'none';
    clearTimer();
    closeTimer = setTimeout(close, Math.max(0, delayMs));
  }

  closeBtn.addEventListener('click', close);
  overlay.addEventListener('click', (e) => { if (e.target === overlay) close(); });
  stopBtn.addEventListener('click', () => requestStop());

  const observer = new MutationObserver(sync);
  observer.observe(els.statusDot, { attributes: true, attributeFilter: ['class'] });
  observer.observe(els.statusText, { childList: true, characterData: true, subtree: true });

  return { open: open, close: close, finish: finish };
})();

function buildMeetingFormData() {
  const fd = new FormData();
  const fields = meetingFields();

  Object.keys(fields).forEach(function (key) {
    if (fields[key] !== '') fd.append(key, fields[key]);
  });

  const audio = recEls.audioFile && recEls.audioFile.files && recEls.audioFile.files[0];
  if (audio) fd.append('audio', audio);
  return fd;
}

/** Nilai field meeting sebagai objek biasa (dipakai juga oleh unggah bertahap). */
function meetingFields() {
  return {
    title: els.nama.value.trim(),
    meeting_date: els.tanggalInput.value,
    location: els.lokasi.value.trim(),
    leader: els.pemimpin.value.trim(),
    notetaker: els.notulen.value.trim(),
    participants: els.peserta.value,
    agenda: els.agenda.value,
    start_time: els.waktuMulai.value.trim(),
    end_time: els.waktuSelesai.value.trim(),
    duration: els.waktuDurasi.value.trim(),
    transcript: els.transkrip.value,
  };
}

async function generate() {
  cancelLiveTranscriptSave(); // transkrip akan dikirim penuh lewat /mom/generate
  if (!backendReady) {
    setNotice('Fitur AI belum dikonfigurasi…', 'warn');
    return;
  }
  if (!els.transkrip.value.trim()) {
    setNotice('Isi transkrip atau catatan meeting terlebih dahulu.', 'warn');
    els.transkrip.focus();
    return;
  }
  if (pollRun) {
    setNotice('Masih ada proses yang berjalan — tekan Hentikan atau tunggu sampai selesai.', 'warn');
    return;
  }
  setNotice('', null);
  tpBar.reset();
  tpBar.show();
  tpModal.open('generate');

  rawMarkdown = '';
  submittedTranscript = els.transkrip.value;
  const hasAudio = !!(recEls.audioFile && recEls.audioFile.files && recEls.audioFile.files[0]);
  controller = new AbortController();
  setRunUi('Menyusun MoM…', GENERATING_PLACEHOLDER);

  let meetingId = null;
  try {
    if (hasAudio) {
      // Audio diunggah bertahap; file besar tidak terpaku batas ukuran POST.
      const file = recEls.audioFile.files[0];
      const fields = meetingFields();
      fields.follow_up = 'generate';

      const data = await apiUploadChunked('/mom/generate', '/mom/audio/upload/complete', file, {
        onProgress: function (fraction) { tpBar.setPct(fraction * TP.UPLOAD_MAX); },
        onPhase: function (text) { setRunUi(text, GENERATING_PLACEHOLDER); },
        signal: controller.signal,
        fields: fields,
      });

      meetingId = data && data.meeting_id;
    } else {
      const data = await apiFetch('/mom/generate', {
        method: 'POST',
        body: buildMeetingFormData(),
        signal: controller.signal,
      });

      meetingId = data && data.meeting_id;
    }
  } catch (e) {
    controller = null;
    tpModal.close();
    els.statusDot.className = 'dot';
    els.statusText.textContent = e.name === 'AbortError' ? 'Dihentikan' : 'Gagal menyusun MoM';
    els.generateBtn.style.display = 'inline-flex';
    els.stopBtn.style.display = 'none';
    return;
  }
  controller = null;

  if (!meetingId) {
    tpModal.close();
    els.statusDot.className = 'dot';
    els.statusText.textContent = 'Gagal menyusun MoM';
    els.generateBtn.style.display = 'inline-flex';
    els.stopBtn.style.display = 'none';
    setNotice(esc('Server tidak mengembalikan ID meeting.'), 'error');
    return;
  }

  currentMeetingId = meetingId;
  currentMeetingStatus = null;
  startPolling(meetingId, 'generate', submittedTranscript, hasAudio);
}
els.generateBtn.addEventListener('click', generate);

/**
 * Lanjutkan ke MoM dari meeting yang sudah ditranskripsi.
 * Memanggil POST /mom/{meeting}/generate (bukan membuat meeting baru).
 */
async function continueToMom(meetingId) {
  if (!backendReady) {
    setNotice('Fitur AI belum dikonfigurasi…', 'warn');
    return;
  }
  if (pollRun) {
    setNotice('Masih ada proses yang berjalan — tekan Hentikan atau tunggu sampai selesai.', 'warn');
    return;
  }
  setNotice('', null);
  tpBar.reset();
  tpBar.show();
  tpModal.open('generate');

  rawMarkdown = '';
  submittedTranscript = els.transkrip.value;
  controller = new AbortController();
  setRunUi('Menyusun MoM…', GENERATING_PLACEHOLDER);

  try {
    const data = await apiFetch('/mom/' + meetingId + '/generate', {
      method: 'POST',
      body: buildMeetingFormData(),
      signal: controller.signal,
    });

    meetingId = data && data.meeting_id;
  } catch (e) {
    controller = null;
    tpModal.close();
    els.statusDot.className = 'dot';
    els.statusText.textContent = e.name === 'AbortError' ? 'Dihentikan' : 'Gagal menyusun MoM';
    els.generateBtn.style.display = 'inline-flex';
    els.stopBtn.style.display = 'none';
    if (els.continueToMomBtn) els.continueToMomBtn.style.display = 'none';
    return;
  }
  controller = null;

  if (!meetingId) {
    tpModal.close();
    els.statusDot.className = 'dot';
    els.statusText.textContent = 'Gagal menyusun MoM';
    els.generateBtn.style.display = 'inline-flex';
    els.stopBtn.style.display = 'none';
    if (els.continueToMomBtn) els.continueToMomBtn.style.display = 'none';
    setNotice(esc('Server tidak mengembalikan ID meeting.'), 'error');
    return;
  }

  currentMeetingId = meetingId;
  currentMeetingStatus = null;
  // Hide "Lanjutkan ke MoM" button since we're now in generate mode
  if (els.continueToMomBtn) els.continueToMomBtn.style.display = 'none';
  startPolling(meetingId, 'generate', submittedTranscript, false);
}

/* ---------- Polling status pipeline (GET /mom/{id}/status tiap 1500 ms) ---------- */
let pollTimer = null;
let pollRun = null;

function startPolling(id, mode, sentTranscript, hasAudio = false) {
  stopPolling();
  pollRun = { id, mode, sentTranscript, hasAudio, startedAt: Date.now(), warnedWorker: false, failures: 0 };
  pollTimer = setInterval(pollTick, POLL_MS);
}

function stopPolling() {
  if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  pollRun = null;
}

/** Terminal: hentikan polling + kembalikan tombol ke keadaan siap. */
function endRun(run, statusText, dotClass) {
  if (pollRun !== run) return;
  stopPolling();
  els.statusDot.className = dotClass;
  els.statusText.textContent = statusText;
  els.generateBtn.style.display = 'inline-flex';
  els.stopBtn.style.display = 'none';
  if (els.continueToMomBtn) els.continueToMomBtn.style.display = 'none';
  controller = null;
  if (run.mode === 'transcribe' || run.mode === 'generate') {
    if (dotClass.indexOf('done') !== -1) {
      tpBar.show();
      tpBar.setPct(TP.DONE);
      tpModal.finish(1800);
    } else {
      tpBar.reset();
      tpModal.finish(statusText === 'Dihentikan' ? 0 : 1800);
    }
  }
}

function applyTranscript(text) {
  if (!text || els.transkrip.value === text) return;
  els.transkrip.value = text;
  els.transkrip.dispatchEvent(new Event('input'));
}

/**
 * Isi #transkrip dari status server: transkrip hasil STT hanya menimpa bila kolom
 * masih kosong / belum diubah (atau saat status transcribing sesuai brief); mode
 * transkrip file audio selalu memakai hasil server (aksi eksplisit pengguna).
 */
function shouldApplyTranscript(run, st) {
  if (!st.transcript) return false;
  if (run.mode === 'transcribe') return true;
  const current = els.transkrip.value;
  if (current === st.transcript) return false;
  if (current.trim() === '') return true;
  return st.status === 'transcribing' && current === run.sentTranscript;
}

function handlePollStatus(run, st) {
  if (pollRun !== run) return;
  currentMeetingStatus = st.status;

  if (st.status === 'converting') {
    els.statusDot.className = 'dot live';
    els.statusText.textContent = st.progress_note || 'Mengonversi audio ke MP3…';
    if (run.mode === 'transcribe' || run.mode === 'generate') {
      tpBar.show();
      if (typeof st.progress_percent === 'number') { tpBar.setPct(st.progress_percent * TP.UPLOAD_MAX / 100); }
      else { tpBar.setPct(TP.QUEUE); }
    }
    return;
  }

  if (st.status === 'queued') {
    els.statusDot.className = 'dot live';
    els.statusText.textContent = st.progress_note || 'Menunggu antrean worker…';
    if (run.mode === 'transcribe' || run.mode === 'generate') {
      tpBar.show();
      tpBar.setPct(TP.QUEUE);
    }
    if (!run.warnedWorker && Date.now() - run.startedAt > QUEUE_WARN_MS) {
      run.warnedWorker = true;
      setNotice('Antrean worker lebih dari 5 menit — jalankan <code>php artisan queue:work</code> agar proses segera berjalan.', 'warn');
    }
    return;
  }

  if (st.status === 'transcribing') {
    els.statusDot.className = 'dot live';
    els.statusText.textContent = st.progress_note || 'Men transkripsi audio…';
    updateRetryButton(null);
    if (run.mode === 'transcribe' || run.hasAudio) {
      tpBar.show();
      if (typeof st.progress_percent === 'number') { tpBar.drive(st.progress_percent); }
      else { tpBar.startCrawl(); }
    }
    if (shouldApplyTranscript(run, st)) applyTranscript(st.transcript);
    return;
  }

  if (st.status === 'generating') {
    els.statusDot.className = 'dot live';
    els.statusText.textContent = st.progress_note || 'Menyusun MoM…';
    if (run.mode === 'generate') {
      tpBar.show();
      tpBar.startCrawl();
    }
    if (st.markdown) { rawMarkdown = st.markdown; renderMarkdown(rawMarkdown); }
    if (shouldApplyTranscript(run, st)) applyTranscript(st.transcript);
    return;
  }

  if (st.status === 'draft') {
    if (run.mode !== 'transcribe') return;
    if (st.transcript) {
      applyTranscript(st.transcript);
      endRun(run, 'Transkripsi selesai — periksa kolom Transkrip.', 'dot done');
      showToast('Transkripsi selesai');
      showAudioPlayer(run.id);
      // Clear audio file input so "Membuat MoM" doesn't re-upload
      if (recEls.audioFile) recEls.audioFile.value = '';
      // Show "Lanjutkan ke MoM" button
      if (els.continueToMomBtn) {
        els.continueToMomBtn.style.display = 'inline-flex';
        els.continueToMomBtn.onclick = () => continueToMom(run.id);
      }
      return;
    }
    // Upload selesai, menunggu worker menjalankan job STT (status masih draft).
    els.statusDot.className = 'dot live';
    els.statusText.textContent = st.progress_note || 'Menunggu antrean worker…';
    if (run.mode === 'transcribe') tpBar.setPct(TP.QUEUE);
    if (!run.warnedWorker && Date.now() - run.startedAt > QUEUE_WARN_MS) {
      run.warnedWorker = true;
      setNotice('Antrean worker lebih dari 5 menit — jalankan <code>php artisan queue:work</code> agar proses segera berjalan.', 'warn');
    }
    return;
  }

  if (st.status === 'done') {
    if (st.markdown) { rawMarkdown = st.markdown; renderMarkdown(rawMarkdown); }
    if (shouldApplyTranscript(run, st)) applyTranscript(st.transcript);
    els.downloadPdfBtn.disabled = false;
    els.downloadDocxBtn.disabled = false;
    endRun(run, 'MoM selesai disusun', 'dot done');
    if (run.mode === 'generate') saveCurrentToHistory(true);
    showAudioPlayer(run.id);
    return;
  }

  if (st.status === 'failed') {
    endRun(run, run.mode === 'transcribe' ? 'Gagal transkripsi' : 'Gagal menyusun MoM', 'dot');
    setNotice(esc(st.error_message || 'Proses gagal dijalankan.'), 'error');
    updateRetryButton(st.transcription);
    return;
  }
}

/**
 * Tampilkan tombol "Coba Lagi Transkripsi" bila ada chunk gagal yang masih
 * boleh dicoba ulang (kontrak status di ADR 0003).
 */
function updateRetryButton(transcription) {
  const canRetry = !!(transcription && transcription.can_retry);

  els.retryTranscriptionBtn.style.display = canRetry ? 'inline-flex' : 'none';

  if (canRetry) {
    const failed = transcription.failed_chunks || 0;
    const total = transcription.total_chunks || 0;
    els.retryTranscriptionBtn.title = `${failed} dari ${total} bagian gagal dan masih bisa dicoba ulang.`;
  }
}

els.retryTranscriptionBtn.addEventListener('click', async () => {
  const meetingId = currentMeetingId;

  if (!meetingId) {
    setNotice('Buka meeting dari riwayat terlebih dahulu untuk mengulang transkripsi.', 'warn');
    return;
  }

  els.retryTranscriptionBtn.disabled = true;

  try {
    const res = await apiFetch('/mom/' + meetingId + '/retry-transcription', { method: 'POST' });
    const retried = (res && res.data && res.data.retried_chunks) || [];

    setNotice(
      `Mengulang ${retried.length} bagian yang gagal. Worker queue perlu aktif untuk melanjutkan.`,
      'warn',
    );
    updateRetryButton(null);

    startPolling(meetingId, 'transcribe', null, true);
  } catch (e) {
    // Pesan error sudah ditampilkan oleh apiFetch.
  } finally {
    els.retryTranscriptionBtn.disabled = false;
  }
});

async function pollTick() {
  const run = pollRun;
  if (!run) return;

  const maxMs = (run.mode === 'transcribe' || run.hasAudio) ? POLL_MAX_LONG_MS : POLL_MAX_MS;

  if (Date.now() - run.startedAt > maxMs) {
    endRun(run, 'Waktu proses habis', 'dot');
    setNotice(
      'Pemantauan di browser dihentikan, tetapi worker masih bisa menyelesaikan proses di server. '
      + 'Periksa worker queue, lalu buka kembali riwayat meeting ini untuk melihat hasilnya.',
      'warn',
    );
    return;
  }

  let st;
  try {
    st = await apiFetch('/mom/' + run.id + '/status', { silent: true });
  } catch (e) {
    if (e.status === 401 || e.name === 'AbortError') return;
    run.failures += 1;
    if (run.failures >= 5) {
      endRun(run, 'Gagal memperbarui status', 'dot');
      setNotice(esc(e.message || 'Gagal memperbarui status proses.'), 'error');
    }
    return;
  }

  run.failures = 0;
  handlePollStatus(run, st);}

function requestStop() {
  if (pollRun) {
    endRun(pollRun, 'Dihentikan', 'dot');
    return;
  }
  if (controller) controller.abort();
}
els.stopBtn.addEventListener('click', requestStop);

/* ---------- Transkrip File Audio (POST /mom/transcribe, polling sampai draft) ---------- */
els.transcribeAudioBtn.addEventListener('click', async () => {
  cancelLiveTranscriptSave(); // transkrip server akan ditimpa hasil STT
  if (!backendReady) {
    setNotice('Fitur AI belum dikonfigurasi…', 'warn');
    return;
  }
  const file = recEls.audioFile && recEls.audioFile.files && recEls.audioFile.files[0];
  if (!file) {
    setNotice('Pilih file audio terlebih dahulu pada bagian "Punya file rekaman?".', 'warn');
    return;
  }
  if (pollRun) {
    setNotice('Masih ada proses yang berjalan — tekan Hentikan atau tunggu sampai selesai.', 'warn');
    return;
  }
  setNotice('', null);
  updateRetryButton(null);

  submittedTranscript = null;
  controller = new AbortController();
  setRunUi('Mengunggah audio…', TRANSCRIBING_PLACEHOLDER);
  tpBar.reset();
  tpBar.show();
  tpModal.open('transcribe');

  try {
    const data = await apiUploadChunked('/mom/transcribe', '/mom/audio/upload/complete', file, {
      onProgress: function (fraction) { tpBar.setPct(fraction * TP.UPLOAD_MAX); },
      onPhase: function (text) { setRunUi(text, TRANSCRIBING_PLACEHOLDER); },
      signal: controller.signal,
    });
    controller = null;
    if (!data || !data.meeting_id) throw new ApiError('Server tidak mengembalikan ID meeting.', 0);
    tpBar.setPct(TP.QUEUE);
    currentMeetingId = data.meeting_id;
    currentMeetingStatus = null;
    startPolling(data.meeting_id, 'transcribe', null, true);
  } catch (e) {
    controller = null;
    tpBar.reset();
    tpModal.close();
    els.statusDot.className = 'dot';
    els.statusText.textContent = e.name === 'AbortError' ? 'Dihentikan' : 'Gagal transkripsi';
    els.generateBtn.style.display = 'inline-flex';
    els.stopBtn.style.display = 'none';
  }
});

/* ---------- Analisa & Ringkas Cepat (panggilan AI terpisah, ringan) ---------- */
const quickBtn = document.getElementById('quickBtn');
const quickOutput = document.getElementById('quickOutput');
let quickController = null;

quickBtn.addEventListener('click', async () => {
  if (!backendReady) { setNotice('Fitur AI belum dikonfigurasi…', 'warn'); return; }
  const transkrip = els.transkrip.value.trim();
  if (!transkrip) {
    setNotice('Isi transkrip terlebih dahulu untuk dianalisa.', 'warn');
    els.transkrip.focus();
    return;
  }
  setNotice('', null);
  quickOutput.style.display = 'block';
  quickOutput.textContent = 'Menganalisis transkrip…';
  quickBtn.disabled = true;
  quickController = new AbortController();
  try {
    const json = await apiFetch('/mom/quick-summary', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ transcript: transkrip }),
      signal: quickController.signal,
    });
    renderMarkdown((json && json.markdown) || '', quickOutput);
  } catch (e) {
    if (e.name === 'AbortError') {
      quickOutput.style.display = 'none';
      quickOutput.innerHTML = '';
    } else {
      quickOutput.textContent = e.message || 'Terjadi kesalahan.';
    }
  } finally {
    quickBtn.disabled = false;
    quickController = null;
  }
});
els.copyBtn.addEventListener('click', async () => {
  if (!rawMarkdown) return;
  try {
    await navigator.clipboard.writeText(rawMarkdown);
    showToast('Markdown disalin ke clipboard');
  } catch (e) {
    showToast('Gagal menyalin — pilih teks secara manual');
  }
});

/* ---------- Unduh file (Blob browser, tanpa kemampuan downloads) ---------- */
function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/* ---------- Nama berkas unduhan ---------- */
/**
 * Nama dasar berkas: {Nama Meeting}-{ddmmyyyy} atau MoM-{ddmmyyyy}.
 * Tanggal diambil dari isian "Tanggal Meeting" (format input: yyyy-mm-dd).
 */
function buildFileBaseName() {
  const title = (els.nama.value || '')
    .replace(/[\\/:*?"<>|]+/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();

  const rawDate = (els.tanggalInput.value || '').trim();
  let date = '';
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(rawDate);
  if (match) {
    date = match[3] + match[2] + match[1];
  } else if (rawDate) {
    const parsed = new Date(rawDate);
    if (!Number.isNaN(parsed.getTime())) {
      date = String(parsed.getDate()).padStart(2, '0')
        + String(parsed.getMonth() + 1).padStart(2, '0')
        + parsed.getFullYear();
    }
  }
  if (!date) {
    const now = new Date();
    date = String(now.getDate()).padStart(2, '0')
      + String(now.getMonth() + 1).padStart(2, '0')
      + now.getFullYear();
  }

  const base = title ? title + '-' + date : 'MoM-' + date;

  return base.slice(0, 180);
}

els.downloadBtn.addEventListener('click', async () => {
  if (!rawMarkdown) return;
  const filename = buildFileBaseName() + '.md';
  downloadBlob(new Blob([rawMarkdown], { type: 'text/markdown;charset=utf-8' }), filename);
  showToast('File diunduh');
});
els.printBtn.addEventListener('click', () => {
  const originalTitle = document.title;
  const restoreTitle = () => {
    document.title = originalTitle;
    window.removeEventListener('afterprint', restoreTitle);
  };

  // Nama default "Save as PDF" mengikuti judul dokumen di sebagian browser.
  document.title = buildFileBaseName();
  window.addEventListener('afterprint', restoreTitle);
  window.print();
  setTimeout(restoreTitle, 5 * 60 * 1000);
});

/* ---------- Bagikan PDF / Email / WhatsApp ---------- */
async function generateMomPdfBlob() {
  if (!window.html2pdf) throw new Error('pustaka pembuat PDF belum siap, coba lagi sesaat lagi');
  const wrapper = document.createElement('div');
  wrapper.style.position = 'fixed';
  wrapper.style.left = '-9999px';
  wrapper.style.top = '0';
  wrapper.style.width = '780px';
  wrapper.style.background = '#ffffff';
  wrapper.style.color = '#1E2A24';
  wrapper.style.padding = '24px';
  wrapper.style.fontFamily = "'IBM Plex Sans', Arial, sans-serif";
  wrapper.innerHTML = els.docBody.innerHTML;
  document.body.appendChild(wrapper);
  try {
    const opts = {
      margin: 28,
      filename: buildFileBaseName() + '.pdf',
      html2canvas: { scale: 2, useCORS: true, backgroundColor: '#ffffff' },
      jsPDF: { unit: 'pt', format: 'a4', orientation: 'portrait' },
      pagebreak: { mode: ['avoid-all', 'css', 'legacy'] },
    };
    const blob = await html2pdf().set(opts).from(wrapper).outputPdf('blob');
    return blob;
  } finally {
    wrapper.remove();
  }
}

async function sharePdf() {
  if (!rawMarkdown.trim()) { showToast('Belum ada MoM untuk dikirim'); return; }
  const shareBtn = document.getElementById('sharePdfBtn');
  const originalLabel = shareBtn.textContent;
  shareBtn.disabled = true;
  shareBtn.textContent = 'Menyiapkan PDF…';

  let blob;
  try {
    blob = await generateMomPdfBlob();
  } catch (e) {
    showToast('Gagal membuat PDF: ' + (e.message || 'kesalahan tidak diketahui'));
    shareBtn.disabled = false;
    shareBtn.textContent = originalLabel;
    return;
  }

  const filename = buildFileBaseName() + '.pdf';
  const file = new File([blob], filename, { type: 'application/pdf' });

  if (navigator.canShare && navigator.canShare({ files: [file] })) {
    try {
      await navigator.share({
        files: [file],
        title: filename,
        text: 'Minutes of Meeting — ' + (els.nama.value.trim() || 'Rapat'),
      });
      shareBtn.disabled = false;
      shareBtn.textContent = originalLabel;
      return;
    } catch (e) {
      shareBtn.disabled = false;
      shareBtn.textContent = originalLabel;
      if (e.name === 'AbortError') return;
      /* jatuh ke fallback unduh di bawah */
    }
  }

  // Port statik: kemampuan downloads tidak ada — unduh via Blob browser.
  downloadBlob(blob, filename);
  showToast('PDF diunduh — lampirkan manual di WhatsApp/Email');
  shareBtn.disabled = false;
  shareBtn.textContent = originalLabel;
}

document.getElementById('sharePdfBtn').addEventListener('click', sharePdf);
els.downloadPdfBtn.addEventListener('click', async () => {
  if (els.downloadPdfBtn.disabled) return;
  const serverDone = currentMeetingId && currentMeetingStatus === 'done';
  if (serverDone) {
    window.location.href = '/mom/' + currentMeetingId + '/pdf';
    return;
  }
  if (!rawMarkdown.trim()) { showToast('Belum ada MoM untuk diunduh'); return; }
  const btn = els.downloadPdfBtn;
  const originalLabel = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Menyiapkan PDF…';
  try {
    const blob = await generateMomPdfBlob();
    const filename = buildFileBaseName() + '.pdf';
    downloadBlob(blob, filename);
    showToast('PDF diunduh');
  } catch (e) {
    showToast('Gagal membuat PDF: ' + (e.message || 'kesalahan tidak diketahui'));
  } finally {
    btn.disabled = !serverDone;
    btn.textContent = originalLabel;
  }
});

els.downloadDocxBtn.addEventListener('click', async () => {
  if (els.downloadDocxBtn.disabled) return;
  const serverDone = currentMeetingId && currentMeetingStatus === 'done';
  if (serverDone) {
    window.location.href = '/mom/' + currentMeetingId + '/docx';
    return;
  }
  if (!rawMarkdown.trim()) { showToast('Belum ada MoM untuk diunduh'); return; }
  showToast('Unduh Word hanya tersedia setelah MoM selesai diproses server.');
});

document.getElementById('emailBtn').addEventListener('click', () => {
  if (!rawMarkdown.trim()) { showToast('Belum ada MoM untuk dikirim'); return; }
  const subject = encodeURIComponent('Minutes of Meeting — ' + (els.nama.value.trim() || 'Rapat'));
  const body = encodeURIComponent(
    'Halo,\n\nBerikut Minutes of Meeting terlampir.\n\n' +
    '(Catatan: tautan ini hanya membuka draf email — silakan lampirkan file PDF secara manual, ' +
    'unduh terlebih dahulu lewat tombol "Bagikan PDF" atau "Unduh .md" bila belum otomatis terlampir.)'
  );
  window.location.href = 'mailto:?subject=' + subject + '&body=' + body;
});

/** Ambil isi satu bagian dari markdown MoM berdasarkan nomor (mis. 16), sampai heading berikutnya. */
function extractMomSection(md, number) {
  const lines = String(md || '').split('\n');
  const heading = new RegExp('^#{1,6}\\s*' + number + '\\.\\s');
  let start = -1;
  for (let i = 0; i < lines.length; i++) {
    if (heading.test(lines[i])) { start = i; break; }
  }
  if (start === -1) return '';
  const out = [];
  for (let i = start + 1; i < lines.length; i++) {
    if (/^#{1,6}\s/.test(lines[i])) break; // heading bagian berikutnya
    out.push(lines[i]);
  }
  return out.join('\n').trim();
}

/** Rapikan markdown jadi teks siap kirim WhatsApp (buang blockquote, code fence, bold, heading). */
function markdownToPlain(md) {
  return String(md || '')
    .replace(/```[a-z]*\n?/gi, '')          // pembatas code block
    .replace(/^\s{0,}>\s?/gm, '')           // penanda blockquote
    .replace(/^\s{0,}#{1,6}\s+/gm, '')      // heading di dalam bagian
    .replace(/\*\*([^*]+)\*\*/g, '$1')      // **bold**
    .replace(/(^|[^*])\*([^*\n]+)\*/g, '$1$2') // *italic*
    .replace(/__([^_]+)__/g, '$1')           // __bold__
    .replace(/`([^`]+)`/g, '$1')             // `code`
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

/** Isi bagian 16 yang sudah dirapikan; '' bila belum ada MoM / bagian kosong. */
function getWhatsappSummary() {
  if (!rawMarkdown.trim()) return '';
  return markdownToPlain(extractMomSection(rawMarkdown, 16));
}

/** Ambil ringkasan untuk aksi WhatsApp; bila kosong, tampilkan pesan & kembalikan ''. */
function requireWhatsappSummary() {
  const summary = getWhatsappSummary();
  if (!summary) {
    showToast(rawMarkdown.trim()
      ? 'Bagian "16. Ringkasan Otomatis untuk WhatsApp" belum ada di MoM ini'
      : 'Belum ada MoM untuk dikirim');
  }
  return summary;
}

document.getElementById('whatsappBtn').addEventListener('click', () => {
  // Yang dikirim = isi bagian 16. RINGKASAN OTOMATIS UNTUK WHATSAPP, siap tempel ke grup
  const summary = requireWhatsappSummary();
  if (!summary) return;
  window.open('https://wa.me/?text=' + encodeURIComponent(summary), '_blank');
});

/** Salin isi bagian yang sama ke clipboard tanpa membuka wa.me. */
document.getElementById('copyWaBtn').addEventListener('click', async () => {
  const summary = requireWhatsappSummary();
  if (!summary) return;
  try {
    await navigator.clipboard.writeText(summary);
    showToast('Ringkasan WhatsApp disalin');
  } catch (e) {
    showToast('Gagal menyalin — pilih teks secara manual');
  }
});

/* ---------- Riwayat MoM (private per pengguna; tersambung backend Task 11) ---------- */
/** Payload JSON field form (dipakai simpan ke riwayat & simpan draf live). */
function meetingPayload() {
  return {
    title: els.nama.value.trim() || null,
    meeting_date: els.tanggalInput.value || null,
    location: els.lokasi.value.trim() || null,
    leader: els.pemimpin.value.trim() || null,
    notetaker: els.notulen.value.trim() || null,
    participants: els.peserta.value || null,
    agenda: els.agenda.value || null,
    start_time: els.waktuMulai.value.trim() || null,
    end_time: els.waktuSelesai.value.trim() || null,
    duration: els.waktuDurasi.value.trim() || null,
    transcript: els.transkrip.value || null,
  };
}

async function saveCurrentToHistory(silent) {
  if (!currentMeetingId) {
    if (!silent) showToast('Belum ada meeting aktif…');
    return;
  }
  if (!backendReady) {
    if (!silent) showToast('Riwayat belum tersambung ke backend');
    return;
  }
  const payload = meetingPayload();
  try {
    await apiFetch('/mom/' + currentMeetingId + '/save', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      silent: true,
    });
    if (!silent) showToast('Tersimpan ke riwayat');
  } catch (e) {
    if (e.status === 401) return;
    setNotice(esc(e.message || 'Gagal menyimpan ke riwayat.'), 'error');
    if (!silent) showToast('Gagal menyimpan ke riwayat');
  }
}

document.getElementById('saveHistoryBtn').addEventListener('click', () => saveCurrentToHistory(false));

const historyEls = {
  btn: document.getElementById('historyBtn'),
  overlay: document.getElementById('historyOverlay'),
  close: document.getElementById('historyClose'),
  list: document.getElementById('historyList'),
  statusNote: document.getElementById('historyStatusNote'),
};

function fmtWhen(iso) {
  try {
    const d = new Date(iso);
    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) + ' · ' + d.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
  } catch (e) { return ''; }
}

const HISTORY_STATUS_TEXT = {
  draft: ['dot', 'Draf — belum di-generate'],
  queued: ['dot live', 'Menunggu antrean worker…'],
  transcribing: ['dot live', 'Transkripsi berjalan'],
  generating: ['dot live', 'Menyusun MoM…'],
  done: ['dot done', 'Selesai — siap diunduh'],
  failed: ['dot', 'Gagal diproses'],
};

/** Isi form + dokumen dari detail meeting (GET /mom/{id}). */
function openMeetingDetail(m) {
  cancelLiveTranscriptSave();
  if (pollRun) endRun(pollRun, 'Dihentikan', 'dot');

  els.nama.value = m.title || '';
  els.tanggalInput.value = m.meeting_date || '';
  els.tanggalInput.dispatchEvent(new Event('change'));
  els.lokasi.value = m.location || '';
  els.pemimpin.value = m.leader || '';
  els.notulen.value = m.notetaker || '';
  els.peserta.value = m.participants || '';
  els.agenda.value = m.agenda || '';
  els.waktuMulai.value = m.start_time || '';
  els.waktuSelesai.value = m.end_time || '';
  els.waktuDurasi.value = m.duration || '';
  els.transkrip.value = m.transcript || '';
  els.transkrip.dispatchEvent(new Event('input'));

  currentMeetingId = m.id;
  currentMeetingStatus = m.status;
  submittedTranscript = null;
  rawMarkdown = m.markdown || '';
  if (rawMarkdown) {
    renderMarkdown(rawMarkdown);
  } else {
    els.docBody.innerHTML = '<div class="empty-state"><div class="glyph">MoM</div><p>Meeting ini belum memiliki hasil MoM. Isi transkrip lalu tekan "Buat MoM".</p></div>';
  }

  els.docToolbar.style.display = 'flex';
  els.downloadPdfBtn.disabled = !(m.status === 'done' && m.pdf_path);
  els.downloadDocxBtn.disabled = !(m.status === 'done' && m.markdown);
  const statusUi = HISTORY_STATUS_TEXT[m.status] || ['dot', m.status || ''];
  els.statusDot.className = statusUi[0];
  els.statusText.textContent = 'Dibuka dari riwayat — ' + statusUi[1].toLowerCase();

  if (m.status === 'failed' && m.error_message) setNotice(esc(m.error_message), 'error');
  updateRetryButton(m.transcription);
  showAudioPlayer(m.id);
}

/**
 * Tampilkan pemutar audio asli meeting bila berkas audio tersedia.
 *
 * Audio asli dipertahankan setelah transkripsi sukses supaya transkrip dapat
 * didengarkan. Lihat ADR 0008.
 */
async function showAudioPlayer(meetingId) {
  const box = document.getElementById('audioPlayerBox');
  const player = document.getElementById('audioPlayer');
  const hint = document.getElementById('audioHint');

  if (!box || !player || !meetingId) {
    if (box) box.style.display = 'none';

    return;
  }

  const url = '/mom/' + meetingId + '/audio';

  try {
    const res = await fetch(url, { method: 'HEAD' });

    if (!res.ok) {
      box.style.display = 'none';

      return;
    }
  } catch (e) {
    box.style.display = 'none';

    return;
  }

  if (player.getAttribute('src') !== url) {
    player.setAttribute('src', url);
  }

  box.style.display = 'block';

  if (hint) {
    hint.style.display = 'none';
    hint.textContent = '';
  }

  loadSegments(meetingId);
}

/**
 * Muat segmen transkrip bertimestamp dan render sebagai daftar yang bisa
 * diklik untuk melompat ke posisi audio.
 */
async function loadSegments(meetingId) {
  const list = document.getElementById('segmentList');

  if (!list) {
    return;
  }

  list.innerHTML = '';
  transcriptSegments = [];
  activeSegmentIndex = -1;

  try {
    const res = await fetch('/mom/' + meetingId + '/segments', { headers: { 'Accept': 'application/json' } });

    if (!res.ok) {
      return;
    }

    const data = await res.json();
    const segments = (data.data && data.data.segments) || [];

    if (!segments.length) {
      return;
    }

    transcriptSegments = segments;
    renderSegments();
  } catch (e) {
    // Segmen bersifat opsional; kegagalan pemuatan tidak mengganggu playback.
  }
}

/**
 * Daftar segmen transkrip; segmen aktif disorot mengikuti posisi playback.
 */
function renderSegments() {
  const list = document.getElementById('segmentList');

  if (!list) {
    return;
  }

  list.innerHTML = '';

  transcriptSegments.forEach((segment, index) => {
    const row = document.createElement('div');
    row.className = 'segment-row';
    row.dataset.index = String(index);
    row.setAttribute('role', 'button');
    row.setAttribute('tabindex', '0');
    row.style.cssText = 'display:flex; gap:10px; padding:6px 10px; cursor:pointer; border-left:3px solid transparent; font-size:0.82rem;';

    const time = document.createElement('span');
    time.style.cssText = 'font-family:var(--font-mono); font-size:0.72rem; color:var(--ink-faint); white-space:nowrap; min-width:64px;';
    time.textContent = formatTimestamp(segment.start_ms);

    const text = document.createElement('span');
    text.style.cssText = 'color:var(--ink-soft);';
    text.textContent = segment.text;

    row.appendChild(time);
    row.appendChild(text);

    row.addEventListener('click', () => seekToSegment(index));
    row.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        seekToSegment(index);
      }
    });

    list.appendChild(row);
  });
}

/**
 * Format milidetik menjadi mm:ss (atau hh:mm:ss bila lebih dari satu jam).
 */
function formatTimestamp(ms) {
  if (ms === null || ms === undefined) {
    return '--:--';
  }

  const total = Math.floor(ms / 1000);
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const seconds = total % 60;

  const pad = (n) => String(n).padStart(2, '0');

  return hours > 0
    ? `${hours}:${pad(minutes)}:${pad(seconds)}`
    : `${pad(minutes)}:${pad(seconds)}`;
}

/**
 * Lompat ke awal segmen terpilih.
 */
function seekToSegment(index) {
  const player = document.getElementById('audioPlayer');
  const segment = transcriptSegments[index];

  if (!player || !segment || segment.start_ms === null) {
    return;
  }

  player.currentTime = segment.start_ms / 1000;
  highlightSegment(index);
}

/**
 * Sorot segmen sesuai posisi audio saat ini.
 */
function highlightSegment(index) {
  if (index === activeSegmentIndex) {
    return;
  }

  activeSegmentIndex = index;

  const list = document.getElementById('segmentList');

  if (!list) {
    return;
  }

  Array.from(list.children).forEach((row, i) => {
    const active = i === index;
    row.style.borderLeftColor = active ? 'var(--green)' : 'transparent';
    row.style.background = active ? 'var(--green-wash)' : 'transparent';
    row.style.color = 'var(--ink)';

    const text = row.querySelector('span:last-child');

    if (text) {
      text.style.color = active ? 'var(--ink)' : 'var(--ink-soft)';
    }
  });
}

/**
 * Temukan segmen aktif berdasarkan waktu playback.
 */
function syncSegmentWithPlayback() {
  if (!transcriptSegments.length) {
    return;
  }

  const player = document.getElementById('audioPlayer');

  if (!player) {
    return;
  }

  const now = player.currentTime * 1000;
  let found = -1;

  for (let i = 0; i < transcriptSegments.length; i++) {
    const start = transcriptSegments[i].start_ms;

    if (start === null || start === undefined) {
      continue;
    }

    if (now >= start) {
      found = i;
    }
  }

  if (found !== -1 && found !== activeSegmentIndex) {
    highlightSegment(found);
  }
}

async function openHistory() {
  historyEls.overlay.classList.add('show');
  if (!backendReady) {
    historyEls.statusNote.textContent = 'Riwayat memerlukan koneksi backend yang belum tersedia pada tampilan ini.';
    historyEls.list.innerHTML = '<div class="history-empty">Riwayat belum tersambung ke backend.</div>';
    return;
  }
  historyEls.statusNote.textContent = 'Riwayat ini bersifat pribadi — hanya Anda yang dapat melihatnya.';
  historyEls.list.innerHTML = '<div class="history-empty">Memuat riwayat…</div>';

  let items = [];
  try {
    const json = await apiFetch('/mom/history', { silent: true });
    items = ((json.data && json.data.items) || []).map((m) => ({
      id: m.id,
      nama: m.title,
      tanggal: m.meeting_date,
      waktu: '',
      createdAt: m.created_at,
      status: m.status,
    }));
  } catch (e) {
    historyEls.list.innerHTML = '<div class="history-empty">Gagal memuat riwayat — ' + esc(e.message || 'kesalahan tidak diketahui') + '.</div>';
    return;
  }

  if (!items.length) {
    historyEls.list.innerHTML = '<div class="history-empty">Belum ada MoM tersimpan. Buat MoM lalu tekan "Simpan ke Riwayat".</div>';
    return;
  }

  historyEls.list.innerHTML = '';
  items.forEach((d) => {
    const item = document.createElement('div');
    item.className = 'history-item';
    item.innerHTML = `
      <p class="history-item-title"></p>
      <p class="history-item-meta"></p>
      <div class="history-item-actions">
        <button class="btn btn-ghost btn-sm" data-action="open">Buka</button>
        <button class="btn btn-ghost btn-sm" data-action="delete">Hapus</button>
      </div>`;
    item.querySelector('.history-item-title').textContent = d.nama || '(Tanpa nama)';
    item.querySelector('.history-item-meta').textContent = [d.tanggal, d.waktu, fmtWhen(d.createdAt), d.status].filter(Boolean).join(' · ');
    item.querySelector('[data-action="open"]').addEventListener('click', async () => {
      try {
        const json = await apiFetch('/mom/' + d.id, { silent: true });
        openMeetingDetail(json.data);
        closeHistory();
      } catch (e) {
        showToast('Gagal membuka meeting');
      }
    });
    item.querySelector('[data-action="delete"]').addEventListener('click', async () => {
      item.style.opacity = '0.5';
      try {
        await apiFetch('/mom/' + d.id, { method: 'DELETE', silent: true });
        if (currentMeetingId === d.id) { currentMeetingId = null; currentMeetingStatus = null; }
        item.remove();
        if (!historyEls.list.querySelector('.history-item')) {
          historyEls.list.innerHTML = '<div class="history-empty">Belum ada MoM tersimpan.</div>';
        }
      } catch (e) {
        item.style.opacity = '1';
        showToast('Gagal menghapus');
        if (e.status !== 401) setNotice(esc(e.message || 'Gagal menghapus meeting.'), 'error');
      }
    });
    historyEls.list.appendChild(item);
  });
}
function closeHistory() { historyEls.overlay.classList.remove('show'); }

/* ---------- Meeting Baru (reset form) ---------- */
function resetForm() {
  // Data rapat
  els.nama.value = '';
  els.tanggalInput.value = '';
  els.tanggalDisplay.textContent = 'Pilih tanggal rapat';
  els.lokasi.value = '';
  els.pemimpin.value = '';
  els.notulen.value = '';
  els.peserta.value = '';
  els.agenda.value = '';
  els.transkrip.value = '';
  els.charcount.textContent = '0 karakter';
  setNotice('', null);

  // Waktu / timer rapat
  els.waktuMulai.value = '';
  els.waktuSelesai.value = '';
  els.waktuDurasi.value = '';
  clearInterval(meetingTimerInterval);
  meetingStart = null;
  timerEls.live.textContent = '';
  timerEls.stopBtn.style.display = 'none';
  timerEls.startBtn.style.display = 'inline-flex';

  // Rekam suara
  cancelLiveTranscriptSave(); // Meeting Baru: sisa transkrip tidak usah disimpan sebagai draf
  if (recognizing) stopRecording();
  recFinal = '';
  recChunks = [];
  recEls.live.textContent = '';
  recEls.actions.style.display = 'none';
  recEls.timer.textContent = '00:00';
  recEls.notice.textContent = '';
  if (recEls.audioPlayer.src) { URL.revokeObjectURL(recEls.audioPlayer.src); }
  recEls.audioPlayer.pause();
  recEls.audioPlayer.removeAttribute('src');
  recEls.audioPlayer.load();
  recEls.audioPlayer.style.display = 'none';
  recEls.audioFileActions.style.display = 'none';
  recEls.audioFile.value = '';

  // Impor dokumen
  pendingDocFiles = [];
  renderPendingList();
  docImportList.innerHTML = '';

  // Analisa cepat
  quickOutput.style.display = 'none';
  quickOutput.innerHTML = '';

  // Dokumen MoM + state backend
  if (controller) controller.abort();
  if (pollRun) endRun(pollRun, 'Dihentikan', 'dot');
  tpBar.reset();
  rawMarkdown = '';
  currentMeetingId = null;
  currentMeetingStatus = null;
  submittedTranscript = null;
  els.downloadPdfBtn.disabled = true;
  els.docToolbar.style.display = 'none';
  els.docBody.innerHTML = EMPTY_PLACEHOLDER;

  const audioBox = document.getElementById('audioPlayerBox');
  const audioPlayer = document.getElementById('audioPlayer');

  if (audioBox) audioBox.style.display = 'none';
  if (audioPlayer) audioPlayer.removeAttribute('src');
  transcriptSegments = [];
  activeSegmentIndex = -1;
  const segmentList = document.getElementById('segmentList');

  if (segmentList) segmentList.innerHTML = '';

  if (els.generateBtn.disabled) setNotice('Fitur AI belum dikonfigurasi…', 'warn');
  els.nama.focus();
  window.scrollTo({ top: 0, behavior: 'smooth' });
  showToast('Meeting baru dimulai — form dikosongkan');
}

document.getElementById('newMeetingBtn').addEventListener('click', () => {
  const adaKerjaBelumTersimpan = rawMarkdown.trim() || els.transkrip.value.trim();
  if (adaKerjaBelumTersimpan) {
    const ok = window.confirm('Mulai meeting baru? Data rapat saat ini (termasuk MoM yang belum disimpan ke riwayat) akan dikosongkan.');
    if (!ok) return;
  }
  resetForm();
});

historyEls.btn.addEventListener('click', openHistory);
historyEls.close.addEventListener('click', closeHistory);
historyEls.overlay.addEventListener('click', (e) => { if (e.target === historyEls.overlay) closeHistory(); });

/* ---------- Rekam & Transkrip Otomatis (Web Speech API) ---------- */
const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
let recognition = null;
let recognizing = false;
let autoRestart = false;
let recFinal = '';
let recChunks = [];          // potongan hasil final yang otomatis masuk ke #transkrip (untuk diurungkan)
let recTimerInterval = null;
let recStartTime = null;

const recEls = {
  btn: document.getElementById('recBtn'),
  timer: document.getElementById('recTimer'),
  live: document.getElementById('recLive'),
  actions: document.getElementById('recActions'),
  discardBtn: document.getElementById('recDiscardBtn'),
  audioFile: document.getElementById('audioFile'),
  audioPlayer: document.getElementById('audioPlayer'),
  audioFileActions: document.getElementById('audioFileActions'),
  playRecBtn: document.getElementById('playRecBtn'),
  removeAudioFileBtn: document.getElementById('removeAudioFileBtn'),
  notice: document.getElementById('recNotice'),
  liveTools: document.getElementById('recLiveTools'),
  saveState: document.getElementById('recSaveState'),
};

/* Jaga tampilan transkrip live tetap di baris terbawah saat recording */
function scrollRecLiveToBottom() {
  recEls.live.scrollTop = recEls.live.scrollHeight;
}

/**
 * Masukkan hasil final rekaman ke kolom transkrip selama recording berjalan.
 * Hanya menyusul (append) — teks yang sudah ada tidak pernah ditimpa.
 */
function appendTranscriptLive(text) {
  const addition = (text || '').trim();
  if (!addition) return;
  const existing = els.transkrip.value;
  // satu baris per giliran bicara: pisahkan dengan baris baru, tanpa baris kosong
  const sep = !existing || existing.endsWith('\n') ? '' : '\n';
  const chunk = sep + addition;
  els.transkrip.value = existing + chunk;
  recChunks.push(chunk);
  els.transkrip.dispatchEvent(new Event('input'));    // perbarui charcount
  els.transkrip.scrollTop = els.transkrip.scrollHeight; // scroll ke bawah
  scheduleLiveTranscriptSave();                      // terus simpan ke server sebagai draf
}

/* Urungkan potongan hasil rekaman: dilepas dari akhir, berhenti bila teks sudah diedit manual */
function undoAutoTranscript() {
  if (!recChunks.length) return;
  const total = recChunks.length;
  let value = els.transkrip.value;
  let removed = 0;
  for (let i = total - 1; i >= 0; i--) {
    if (!value.endsWith(recChunks[i])) break;
    value = value.slice(0, value.length - recChunks[i].length);
    removed++;
  }
  recChunks = [];
  if (!removed) {
    showToast('Hasil rekaman tidak dihapus karena transkrip sudah diedit');
    return;
  }
  els.transkrip.value = value;
  els.transkrip.dispatchEvent(new Event('input'));
  scheduleLiveTranscriptSave();
  showToast(removed === total
    ? 'Hasil rekaman diurungkan dari kolom transkrip'
    : 'Sebagian hasil rekaman diurungkan (teks diubah manual)');
}

/* ---------- Simpan transkrip live ke server sebagai draft selama recording ---------- */
const LIVE_SAVE_DEBOUNCE_MS = 3000; // simpan 3 detik setelah hasil final terakhir masuk
let liveSaveTimer = null;
let liveSaveBusy = false;
let liveSaveDirty = false; // ada perubahan yang belum berhasil dikirim

function setLiveSaveState(text, isError) {
  if (!recEls.saveState) return;
  recEls.saveState.textContent = text;
  recEls.saveState.classList.toggle('err', !!isError);
}

/** Jadwalkan simpan (debounce) — dipanggil tiap hasil final masuk / teks diurungkan. */
function scheduleLiveTranscriptSave() {
  if (!backendReady) return;
  liveSaveDirty = true;
  clearTimeout(liveSaveTimer);
  liveSaveTimer = setTimeout(flushLiveTranscript, LIVE_SAVE_DEBOUNCE_MS);
}

/** Batalkan simpan terjadwal (meeting baru, buka riwayat, jalankan pipeline AI). */
function cancelLiveTranscriptSave() {
  clearTimeout(liveSaveTimer);
  liveSaveTimer = null;
  liveSaveDirty = false;
  setLiveSaveState('', false);
}

/** Simpan sekarang isi #transkrip sebagai draft — buat meeting bila belum ada. */
async function flushLiveTranscript() {
  clearTimeout(liveSaveTimer);
  liveSaveTimer = null;
  if (liveSaveBusy || !liveSaveDirty || !backendReady) return;
  // Saat pipeline AI berjalan, transkrip server yang jadi acuan — jangan ditimpa.
  if (pollRun || (currentMeetingStatus !== null && currentMeetingStatus !== 'draft')) {
    liveSaveDirty = false;
    return;
  }

  const payload = meetingPayload();
  const options = {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
    silent: true,
  };

  liveSaveBusy = true;
  liveSaveDirty = false;
  try {
    if (currentMeetingId) {
      await apiFetch('/mom/' + currentMeetingId + '/save', options);
    } else {
      const data = await apiFetch('/mom/draft', options);
      if (!data || !data.meeting_id) throw new ApiError('Server tidak mengembalikan ID meeting.', 0);
      currentMeetingId = data.meeting_id;
      currentMeetingStatus = 'draft';
    }
    setLiveSaveState('Tersimpan ke draf · ' + new Date().toLocaleTimeString('id-ID', {
      hour: '2-digit', minute: '2-digit', second: '2-digit',
    }), false);
    if (liveSaveDirty) scheduleLiveTranscriptSave(); // hasil baru tiba selama request berjalan
  } catch (e) {
    if (e && e.status === 401) return; // apiFetch sedang mengalihkan ke /login
    liveSaveDirty = true; // ulangi pada hasil final berikutnya
    setLiveSaveState('Gagal menyimpan draf', true);
  } finally {
    liveSaveBusy = false;
  }
}

/* Tinggi box transkrip live: 15 / 30 baris / penuh — pilihan disimpan di localStorage */
const REC_LIVE_LINES_KEY = 'mom-rec-live-lines';
const REC_LIVE_CHOICES = ['15', '30', '0'];

function loadRecLiveLines() {
  try {
    const saved = localStorage.getItem(REC_LIVE_LINES_KEY);
    if (REC_LIVE_CHOICES.indexOf(saved) !== -1) return saved;
  } catch (e) { /* localStorage unavailable — use default */ }
  return '15';
}

function applyRecLiveLines(lines) {
  if (REC_LIVE_CHOICES.indexOf(lines) === -1) lines = '15';
  recEls.live.dataset.lines = lines;
  if (recEls.liveTools) {
    Array.prototype.forEach.call(recEls.liveTools.querySelectorAll('[data-lines]'), (btn) => {
      const on = btn.dataset.lines === lines;
      btn.classList.toggle('active', on);
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }
  try { localStorage.setItem(REC_LIVE_LINES_KEY, lines); } catch (e) { /* ignore */ }
  scrollRecLiveToBottom();
}

if (recEls.liveTools) {
  recEls.liveTools.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-lines]');
    if (!btn || !recEls.liveTools.contains(btn)) return;
    applyRecLiveLines(btn.dataset.lines);
  });
  applyRecLiveLines(loadRecLiveLines());
}

function formatTimer(sec) {
  const m = Math.floor(sec / 60).toString().padStart(2, '0');
  const s = (sec % 60).toString().padStart(2, '0');
  return m + ':' + s;
}

if (!SR) {
  recEls.notice.textContent = 'Rekam suara otomatis memerlukan browser Chrome atau Edge terbaru. Anda tetap bisa mengetik atau menempelkan transkrip secara manual di atas.';
  recEls.btn.disabled = true;
} else {
  recognition = new SR();
  recognition.continuous = true;
  recognition.interimResults = true;
  recognition.lang = settings.recLang;

  recognition.onresult = (event) => {
    let interim = '';
    for (let i = event.resultIndex; i < event.results.length; i++) {
      const t = event.results[i][0].transcript;
      if (event.results[i].isFinal) {
        recFinal += t.trim() + '\n'; // satu baris per giliran bicara
        appendTranscriptLive(t); // otomatis masuk ke kolom transkrip
      }
      else { interim += t; }
    }
    recEls.live.textContent = (recFinal + interim).trim() || 'Mendengarkan…';
    scrollRecLiveToBottom();
  };

  recognition.onerror = (event) => {
    if (event.error === 'not-allowed' || event.error === 'service-not-allowed') {
      recEls.notice.textContent = 'Izin mikrofon ditolak. Aktifkan izin mikrofon pada browser untuk merekam.';
      stopRecording();
    } else if (event.error !== 'no-speech' && event.error !== 'aborted') {
      recEls.notice.textContent = 'Terjadi gangguan pada perekaman (' + event.error + ').';
    }
  };

  recognition.onend = () => {
    if (autoRestart && recognizing) {
      try { recognition.start(); } catch (e) {}
    }
  };
}

function startRecording() {
  if (!recognition || recognizing) return;
  recFinal = '';
  recChunks = [];
  recEls.live.textContent = 'Mendengarkan…';
  scrollRecLiveToBottom();
  recEls.notice.textContent = SR ? '' : recEls.notice.textContent;
  recEls.actions.style.display = 'none';
  recognition.lang = settings.recLang;
  autoRestart = true;
  recognizing = true;
  try { recognition.start(); } catch (e) {}
  recEls.btn.classList.add('active');
  recEls.btn.innerHTML = '<span class="rec-dot"></span> Hentikan';
  recStartTime = Date.now();
  clearInterval(recTimerInterval);
  recTimerInterval = setInterval(() => {
    recEls.timer.textContent = formatTimer(Math.floor((Date.now() - recStartTime) / 1000));
  }, 500);
}

function stopRecording() {
  if (!recognition) return;
  autoRestart = false;
  recognizing = false;
  try { recognition.stop(); } catch (e) {}
  recEls.btn.classList.remove('active');
  recEls.btn.innerHTML = '<span class="rec-dot"></span> Rekam';
  clearInterval(recTimerInterval);
  if (recFinal.trim()) { recEls.actions.style.display = 'flex'; }
  flushLiveTranscript(); // simpan segera hasil rekaman terakhir sebagai draf
}

/* ---------- Impor Dokumen Pendukung (Excel, Word, PDF, teks) ---------- */
const docImportList = document.getElementById('docImportList');
const docPendingList = document.getElementById('docPendingList');
const docProcessBtn = document.getElementById('docProcessBtn');
const docFileInputEl = document.getElementById('docFileInput');
let pendingDocFiles = [];

function formatBytes(bytes) {
  if (!bytes || bytes < 1024) return (bytes || 0) + ' B';
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
  if (bytes < 1024 * 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  return (bytes / (1024 * 1024 * 1024)).toFixed(2) + ' GB';
}

function renderPendingList() {
  docPendingList.innerHTML = '';
  pendingDocFiles.forEach((file, idx) => {
    const row = document.createElement('div');
    row.className = 'doc-pending-item';
    row.innerHTML = `
      <span class="fname"></span>
      <span class="fsize"></span>
      <button class="doc-remove-btn" type="button" title="Hapus, tidak akan diproses">✕</button>`;
    row.querySelector('.fname').textContent = file.name;
    row.querySelector('.fsize').textContent = formatBytes(file.size);
    row.querySelector('.doc-remove-btn').addEventListener('click', () => {
      pendingDocFiles.splice(idx, 1);
      renderPendingList();
    });
    docPendingList.appendChild(row);
  });
  docProcessBtn.style.display = pendingDocFiles.length ? 'inline-flex' : 'none';
}

docFileInputEl.addEventListener('change', () => {
  const newFiles = Array.from(docFileInputEl.files || []);
  newFiles.forEach((f) => {
    const dup = pendingDocFiles.some((pf) => pf.name === f.name && pf.size === f.size && pf.lastModified === f.lastModified);
    if (!dup) pendingDocFiles.push(f);
  });
  docFileInputEl.value = '';
  renderPendingList();
});

docProcessBtn.addEventListener('click', async () => {
  const toProcess = pendingDocFiles;
  pendingDocFiles = [];
  renderPendingList();
  for (const f of toProcess) {
    await processImportedFile(f);
  }
});

async function processImportedFile(file) {
  const name = file.name;
  const ext = (name.split('.').pop() || '').toLowerCase();
  const itemEl = document.createElement('div');
  itemEl.className = 'doc-import-item';
  itemEl.textContent = 'Memproses ' + name + '…';
  docImportList.prepend(itemEl);

  try {
    let text = '';

    if (ext === 'txt' || ext === 'csv') {
      text = await file.text();

    } else if (ext === 'xlsx' || ext === 'xls') {
      if (!window.XLSX) throw new Error('pustaka pembaca Excel belum siap, coba lagi sesaat lagi');
      const buf = await file.arrayBuffer();
      const wb = XLSX.read(buf, { type: 'array' });
      text = wb.SheetNames.map((sheetName) => {
        const sheet = wb.Sheets[sheetName];
        return '## Sheet: ' + sheetName + '\n' + XLSX.utils.sheet_to_csv(sheet);
      }).join('\n\n');

    } else if (ext === 'docx') {
      if (!window.mammoth) throw new Error('pustaka pembaca Word belum siap, coba lagi sesaat lagi');
      const buf = await file.arrayBuffer();
      const result = await mammoth.extractRawText({ arrayBuffer: buf });
      text = result.value;

    } else if (ext === 'pdf') {
      if (!window.pdfjsLib) throw new Error('pustaka pembaca PDF belum siap, coba lagi sesaat lagi');
      if (!pdfjsLib.GlobalWorkerOptions.workerSrc) {
        pdfjsLib.GlobalWorkerOptions.workerSrc = '/js/vendor/pdf.worker.min.js';
      }
      const buf = await file.arrayBuffer();
      const pdf = await pdfjsLib.getDocument({ data: buf }).promise;
      const pageTexts = [];
      for (let i = 1; i <= pdf.numPages; i++) {
        const page = await pdf.getPage(i);
        const content = await page.getTextContent();
        pageTexts.push(content.items.map((it) => it.str).join(' '));
      }
      text = pageTexts.join('\n\n');

    } else if (ext === 'doc') {
      throw new Error('format .doc lama tidak didukung — simpan ulang sebagai .docx lalu unggah kembali');
    } else {
      throw new Error('format file ini tidak didukung');
    }

    text = (text || '').trim();
    if (!text) throw new Error('tidak ada teks yang bisa diekstrak dari file ini (mungkin hasil scan gambar)');

    const existing = els.transkrip.value.trim();
    const block = `--- Lampiran: ${name} ---\n${text}`;
    els.transkrip.value = existing ? existing + '\n\n' + block : block;
    els.transkrip.dispatchEvent(new Event('input'));

    itemEl.textContent = '✓ ' + name + ' ditambahkan ke Transkrip (' + text.length.toLocaleString('id-ID') + ' karakter)';
    itemEl.classList.add('ok');
  } catch (e) {
    itemEl.textContent = '✗ ' + name + ' gagal diproses — ' + (e.message || 'kesalahan tidak diketahui');
    itemEl.classList.add('error');
  }
}

if (recognition) {
  recEls.btn.addEventListener('click', () => { recognizing ? stopRecording() : startRecording(); });

  recEls.discardBtn.addEventListener('click', () => {
    undoAutoTranscript();
    recFinal = '';
    recEls.live.textContent = '';
    recEls.actions.style.display = 'none';
    recEls.timer.textContent = '00:00';
  });

  recEls.audioFile.addEventListener('change', () => {
    const file = recEls.audioFile.files[0];
    if (!file) return;
    const url = URL.createObjectURL(file);
    recEls.audioPlayer.src = url;
    recEls.audioPlayer.style.display = 'block';
    recEls.audioFileActions.style.display = 'flex';
  });

  recEls.removeAudioFileBtn.addEventListener('click', () => {
    if (recEls.audioPlayer.src) { URL.revokeObjectURL(recEls.audioPlayer.src); }
    recEls.audioPlayer.pause();
    recEls.audioPlayer.removeAttribute('src');
    recEls.audioPlayer.load();
    recEls.audioPlayer.style.display = 'none';
    recEls.audioFileActions.style.display = 'none';
    recEls.audioFile.value = '';
    showToast('File rekaman dihapus, tidak akan diproses');
  });

  recEls.playRecBtn.addEventListener('click', () => {
    if (!recognizing) startRecording();
    recEls.audioPlayer.currentTime = 0;
    recEls.audioPlayer.play();
    recEls.notice.textContent = 'Memutar rekaman sambil mendengarkan melalui mikrofon — pastikan volume speaker cukup keras agar tertangkap mikrofon.';
    recEls.audioPlayer.onended = () => { stopRecording(); };
  });
}
