/**
 * mom.js — port statik 1:1 dari <script> mom-generator.html (bagian non-AI).
 * Bagian claude.use/sample diganti flag `backendReady` + komentar TODO-WIRING (Task 11).
 * Vendor: marked, xlsx, mammoth, pdf.js, html2pdf — public/js/vendor/.
 */
// TODO-WIRING (Task 11): set true setelah probe backend AI berhasil (lihat init()).
let backendReady = false;
let controller = null;
let rawMarkdown = "";
let namaFile = "MoM";
let lastMeta = null;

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

function getWaktuText() {
  const mulai = els.waktuMulai.value.trim();
  const selesai = els.waktuSelesai.value.trim();
  const durasi = els.waktuDurasi.value.trim();
  if (!mulai && !selesai && !durasi) return '';
  let out = mulai || '?';
  out += selesai ? (' – ' + selesai + ' WIB') : ' WIB';
  if (durasi) out += ' (' + durasi + ')';
  return out;
}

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

const ERROR_COPY = {
  not_granted: 'Akses ke AI belum diizinkan untuk halaman ini. Izinkan penggunaan Claude saat diminta untuk melanjutkan.',
  sampling_disabled: 'Fitur AI tidak tersedia untuk akun ini saat ini.',
  not_declared: 'Fitur AI tidak dikonfigurasi pada halaman ini.',
  capability_disabled: 'Fitur AI tidak dapat digunakan pada tampilan ini.',
  capability_removed: 'Fitur AI tidak didukung pada versi aplikasi ini.',
  rate_limited: 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.',
  session_expired: 'Sesi Anda berakhir. Muat ulang halaman dan masuk kembali.',
  refused: 'Permintaan tidak dapat diproses. Coba ubah atau ringkas transkrip.',
  empty_completion: 'AI tidak menghasilkan output. Coba lagi dengan transkrip yang lebih ringkas.',
  upstream_error: 'Terjadi gangguan sementara. Silakan coba lagi.',
  prompt_too_large: 'Transkrip terlalu panjang untuk diproses sekaligus. Potong menjadi beberapa bagian.',
  cancelled: null,
};

/* ---------- Pengaturan (settings) ---------- */
const settings = {
  tierFull: 'complex',
  tierQuick: 'quick',
  recLang: 'id-ID',
};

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
};

const LANG_LABELS = { 'id-ID': 'Bahasa Indonesia', 'en-US': 'English (US)' };

function openSettings() { settingsEls.overlay.classList.add('show'); refreshConnectionStatus(); }
function closeSettings() { settingsEls.overlay.classList.remove('show'); }

settingsEls.btn.addEventListener('click', openSettings);
settingsEls.close.addEventListener('click', closeSettings);
settingsEls.done.addEventListener('click', closeSettings);
settingsEls.overlay.addEventListener('click', (e) => { if (e.target === settingsEls.overlay) closeSettings(); });

settingsEls.tierFull.addEventListener('change', () => { settings.tierFull = settingsEls.tierFull.value; saveSettings(); });
settingsEls.tierQuick.addEventListener('change', () => { settings.tierQuick = settingsEls.tierQuick.value; saveSettings(); });
settingsEls.recLangSetting.addEventListener('change', () => {
  settings.recLang = settingsEls.recLangSetting.value;
  saveSettings();
});

async function refreshConnectionStatus() {
  settingsEls.connDot.className = 'dot pending';
  settingsEls.connText.textContent = 'Memeriksa koneksi…';
  // TODO-WIRING (Task 11): cek kesiapan backend AI di sini, contoh:
  //   const res = await fetch('/mom/status'); backendReady = <hasil probe>;
  if (backendReady) {
    settingsEls.connDot.className = 'dot ok';
    settingsEls.connText.textContent = 'Terhubung ke Claude';
    els.generateBtn.disabled = false;
    setNotice('', null);
  } else {
    settingsEls.connDot.className = 'dot bad';
    settingsEls.connText.textContent = 'Tidak terhubung — fitur AI tersembunyi/ditolak untuk tampilan ini';
    els.generateBtn.disabled = true;
  }
}
settingsEls.connRecheck.addEventListener('click', refreshConnectionStatus);

async function init() {
  loadSettings();
  settingsEls.tierFull.value = settings.tierFull;
  settingsEls.tierQuick.value = settings.tierQuick;
  settingsEls.recLangSetting.value = settings.recLang;

  // TODO-WIRING (Task 11): deteksi kesiapan backend AI (fetch probe) lalu set backendReady.
  backendReady = false;

  settingsEls.connDot.className = backendReady ? 'dot ok' : 'dot bad';
  settingsEls.connText.textContent = backendReady ? 'Terhubung ke Claude' : 'Tidak terhubung — fitur AI tersembunyi/ditolak untuk tampilan ini';

  if (!backendReady) {
    setNotice('Fitur AI belum dikonfigurasi…', 'warn');
    els.generateBtn.disabled = true;
  }
}
init();

function renderMarkdown(md) {
  try {
    els.docBody.innerHTML = marked.parse(md);
  } catch (e) {
    els.docBody.textContent = md;
  }
}

async function generate() {
  if (!backendReady) {
    setNotice('Fitur AI belum dikonfigurasi…', 'warn');
    return;
  }
  if (!els.transkrip.value.trim()) {
    setNotice('Isi transkrip atau catatan meeting terlebih dahulu.', 'warn');
    els.transkrip.focus();
    return;
  }
  setNotice('', null);

  lastMeta = {
    nama: els.nama.value.trim() || 'Meeting',
    tanggalDisplay: els.tanggalDisplay.textContent.trim(),
    waktu: getWaktuText(),
  };
  rawMarkdown = '';
  controller = new AbortController();

  els.generateBtn.style.display = 'none';
  els.stopBtn.style.display = 'inline-flex';
  els.docToolbar.style.display = 'flex';
  els.statusDot.className = 'dot live';
  els.statusText.textContent = 'Menyusun MoM…';
  els.docBody.innerHTML = '<div class="empty-state"><div class="glyph">MoM</div><p>Sedang menganalisis transkrip dan menyusun dokumen…</p></div>';

  try {
    // TODO-WIRING (Task 11): kirim data rapat + transkrip ke backend AI di sini
    // (fetch POST /mom/generate — baca hasil stream/polling sesuai pipeline), lalu:
    //   rawMarkdown = text;
    //   renderMarkdown(text);
    //   els.statusDot.className = 'dot done';
    //   els.statusText.textContent = 'MoM selesai disusun';
    //   saveCurrentToHistory(true);
    throw new Error('TODO-WIRING: backend AI belum tersambung');
  } catch (e) {
    if (e.text) {
      rawMarkdown = e.text;
      renderMarkdown(e.text);
    }
    els.statusDot.className = 'dot';
    if (e.code === 'cancelled') {
      els.statusText.textContent = 'Dihentikan';
    } else {
      els.statusText.textContent = 'Gagal menyusun MoM';
      const copy = ERROR_COPY[e.code] || ERROR_COPY.upstream_error;
      if (copy) setNotice(copy, 'error');
    }
  } finally {
    els.generateBtn.style.display = 'inline-flex';
    els.stopBtn.style.display = 'none';
    controller = null;
  }
}
els.generateBtn.addEventListener('click', generate);
els.stopBtn.addEventListener('click', () => { if (controller) controller.abort(); });

/* ---------- Analisa & Ringkas Cepat (panggilan AI terpisah, ringan) ---------- */
const quickBtn = document.getElementById('quickBtn');
const quickOutput = document.getElementById('quickOutput');
let quickController = null;

quickBtn.addEventListener('click', async () => {
  // TODO-WIRING (Task 11): panggil backend AI analisa cepat di sini (fetch POST /mom/quick-summary).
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
    // TODO-WIRING (Task 11): hasil backend → rawMarkdown-ish:
    //   quickOutput.innerHTML = marked.parse(text);
    throw new Error('TODO-WIRING: backend AI belum tersambung');
  } catch (e) {
    if (e.text) {
      quickOutput.innerHTML = marked.parse(e.text);
    } else if (e.code !== 'cancelled') {
      quickOutput.textContent = ERROR_COPY[e.code] || ERROR_COPY.upstream_error;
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

els.downloadBtn.addEventListener('click', async () => {
  if (!rawMarkdown) return;
  const filename = (namaFile.replace(/[\\/:*?"<>|]/g, '-').slice(0, 120) || 'MoM') + '.md';
  downloadBlob(new Blob([rawMarkdown], { type: 'text/markdown;charset=utf-8' }), filename);
  showToast('File diunduh');
});
els.printBtn.addEventListener('click', () => window.print());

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
      filename: (namaFile || 'MoM') + '.pdf',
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

  const filename = (namaFile.replace(/[\\/:*?"<>|]/g, '-').slice(0, 120) || 'MoM') + '.pdf';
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
document.getElementById('downloadPdfBtn').addEventListener('click', async () => {
  if (!rawMarkdown.trim()) { showToast('Belum ada MoM untuk diunduh'); return; }
  const btn = document.getElementById('downloadPdfBtn');
  const originalLabel = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Menyiapkan PDF…';
  try {
    const blob = await generateMomPdfBlob();
    const filename = (namaFile.replace(/[\\/:*?"<>|]/g, '-').slice(0, 120) || 'MoM') + '.pdf';
    downloadBlob(blob, filename);
    showToast('PDF diunduh');
  } catch (e) {
    showToast('Gagal membuat PDF: ' + (e.message || 'kesalahan tidak diketahui'));
  } finally {
    btn.disabled = false;
    btn.textContent = originalLabel;
  }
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

document.getElementById('whatsappBtn').addEventListener('click', () => {
  if (!rawMarkdown.trim()) { showToast('Belum ada MoM untuk dikirim'); return; }
  const text = encodeURIComponent(
    'Minutes of Meeting — ' + (els.nama.value.trim() || 'Rapat') + '\n\n' +
    '(PDF menyusul dilampirkan manual dari file hasil tombol "Bagikan PDF".)'
  );
  window.open('https://wa.me/?text=' + text, '_blank');
});

/* ---------- Riwayat MoM (private per pengguna; tersambung backend pada Task 11) ---------- */
async function saveCurrentToHistory(silent) {
  if (!backendReady) {
    if (!silent) showToast('Riwayat belum tersambung ke backend');
    return;
  }
  if (!rawMarkdown.trim()) {
    if (!silent) showToast('Belum ada MoM untuk disimpan');
    return;
  }
  const meta = lastMeta || { nama: els.nama.value.trim() || 'Meeting', tanggalDisplay: els.tanggalDisplay.textContent, waktu: getWaktuText() };
  try {
    // TODO-WIRING (Task 11): kirim ke backend, contoh:
    //   await fetch('/mom/save', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, body: JSON.stringify({ title: meta.nama, meeting_date: ..., markdown: rawMarkdown }) });
    void meta;
    if (!silent) showToast('Tersimpan ke riwayat');
  } catch (e) {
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

async function openHistory() {
  historyEls.overlay.classList.add('show');
  if (!backendReady) {
    historyEls.statusNote.textContent = 'Riwayat memerlukan koneksi backend yang belum tersedia pada tampilan ini.';
    historyEls.list.innerHTML = '<div class="history-empty">Riwayat belum tersambung ke backend.</div>';
    return;
  }
  historyEls.statusNote.textContent = 'Riwayat ini bersifat pribadi — hanya Anda yang dapat melihatnya.';
  historyEls.list.innerHTML = '<div class="history-empty">Memuat riwayat…</div>';
  try {
    // TODO-WIRING (Task 11): ambil daftar dari backend lalu petakan, contoh:
    //   const res = await fetch('/mom/history'); const json = await res.json();
    //   const items = json.data.items.map(m => ({ id: m.id, nama: m.title, tanggal: m.meeting_date, waktu: '', markdown: '', createdAt: m.created_at }));
    const items = [];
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
      item.querySelector('.history-item-meta').textContent = [d.tanggal, d.waktu, fmtWhen(d.createdAt)].filter(Boolean).join(' · ');
      item.querySelector('[data-action="open"]').addEventListener('click', () => {
        rawMarkdown = d.markdown || '';
        renderMarkdown(rawMarkdown);
        els.docToolbar.style.display = 'flex';
        els.statusDot.className = 'dot done';
        els.statusText.textContent = 'Dibuka dari riwayat';
        namaFile = 'MoM - ' + (d.nama || 'Meeting');
        closeHistory();
      });
      item.querySelector('[data-action="delete"]').addEventListener('click', async () => {
        item.style.opacity = '0.5';
        try {
          // TODO-WIRING (Task 11): await fetch('/mom/' + d.id, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } });
          await Promise.resolve();
          item.remove();
          if (!historyEls.list.querySelector('.history-item')) {
            historyEls.list.innerHTML = '<div class="history-empty">Belum ada MoM tersimpan.</div>';
          }
        } catch (e) {
          item.style.opacity = '1';
          showToast('Gagal menghapus');
        }
      });
      historyEls.list.appendChild(item);
    });
  } catch (e) {
    historyEls.list.innerHTML = '<div class="history-empty">Gagal memuat riwayat.</div>';
  }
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
  if (recognizing) stopRecording();
  recFinal = '';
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

  // Dokumen MoM
  if (controller) controller.abort();
  rawMarkdown = '';
  namaFile = 'MoM';
  lastMeta = null;
  els.docToolbar.style.display = 'none';
  els.docBody.innerHTML = '<div class="empty-state"><div class="glyph">MoM</div><p>Dokumen Minutes of Meeting akan tersusun di sini setelah Anda mengisi data rapat dan menekan "Buat MoM".</p></div>';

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
let recTimerInterval = null;
let recStartTime = null;

const recEls = {
  btn: document.getElementById('recBtn'),
  timer: document.getElementById('recTimer'),
  live: document.getElementById('recLive'),
  actions: document.getElementById('recActions'),
  appendBtn: document.getElementById('recAppendBtn'),
  discardBtn: document.getElementById('recDiscardBtn'),
  audioFile: document.getElementById('audioFile'),
  audioPlayer: document.getElementById('audioPlayer'),
  audioFileActions: document.getElementById('audioFileActions'),
  playRecBtn: document.getElementById('playRecBtn'),
  removeAudioFileBtn: document.getElementById('removeAudioFileBtn'),
  notice: document.getElementById('recNotice'),
};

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
      if (event.results[i].isFinal) { recFinal += t + ' '; }
      else { interim += t; }
    }
    recEls.live.textContent = (recFinal + interim).trim() || 'Mendengarkan…';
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
  recEls.live.textContent = 'Mendengarkan…';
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
}

/* ---------- Impor Dokumen Pendukung (Excel, Word, PDF, teks) ---------- */
const docImportList = document.getElementById('docImportList');
const docPendingList = document.getElementById('docPendingList');
const docProcessBtn = document.getElementById('docProcessBtn');
const docFileInputEl = document.getElementById('docFileInput');
let pendingDocFiles = [];

function formatBytes(bytes) {
  if (bytes < 1024) return bytes + ' B';
  if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
  return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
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

  recEls.appendBtn.addEventListener('click', () => {
    const addition = recFinal.trim();
    if (!addition) return;
    const existing = els.transkrip.value.trim();
    els.transkrip.value = existing ? existing + '\n\n' + addition : addition;
    els.charcount.textContent = els.transkrip.value.length.toLocaleString('id-ID') + ' karakter';
    recEls.actions.style.display = 'none';
    recEls.live.textContent = '';
    recFinal = '';
    recEls.timer.textContent = '00:00';
    showToast('Transkrip ditambahkan');
  });

  recEls.discardBtn.addEventListener('click', () => {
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
