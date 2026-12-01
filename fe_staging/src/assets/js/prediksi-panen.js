// Prediksi Kesiapan Panen (UC18) — AI Gradient Boosting via FastAPI.
// Alur:
//   1. Ambil daftar batch pembudidaya dari Laravel (GET /pengelolaan)
//   2. Filter hanya yang sudah fase Pendewasaan
//   3. Klik batch → GET /pengelolaan/{id}/prediksi-panen (Laravel → FastAPI /predict)
//   4. Backend mengembalikan { prediksi, data_pendukung } dari data pencatatan batch
//   5. Tampilkan hasil + data pendukung (semua dari batch yang dipilih)

// ---------- Helpers ----------
const $ = (id) => document.getElementById(id);
const setText = (id, t) => { const e = $(id); if (e) e.textContent = t ?? '-'; };
const el = (tag, text, cls) => {
  const e = document.createElement(tag);
  if (text !== undefined) e.textContent = text;
  if (cls) e.className = cls;
  return e;
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const MS_HARI = 86400000;
const toDate = (s) => new Date(String(s).slice(0, 10) + 'T00:00:00');
const today = () => { const d = new Date(); d.setHours(0, 0, 0, 0); return d; };
const iso = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
const addDays = (s, n) => { const d = toDate(s); d.setDate(d.getDate() + n); return iso(d); };
const umurHari = (s) => Math.max(0, Math.round((today() - toDate(s)) / MS_HARI));
const fmtTanggal = (s) => toDate(s).toLocaleDateString('id-ID', { dateStyle: 'long' });
const fmt1 = (n) => Number(n).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

// ---------- Tampil section ----------
function tampil(nama) {
  $('v-list').hidden = nama !== 'list';
  $('v-proses').hidden = nama !== 'proses';
  $('v-hasil').hidden = nama !== 'hasil';
}

// ---------- Status CSS class ----------
function statusClass(s) {
  const low = String(s).toLowerCase();
  if (low.includes('mendekati')) return 'dekat';
  if (low.includes('belum')) return 'belum';
  if (low.includes('siap') || low.includes('segera')) return 'siap';
  return 'belum';
}

// ---------- Rentang estimasi (dari mulai s/d selesai) ----------
function rentangEstimasi(mulai, selesai) {
  try {
    return fmtTanggal(mulai) + ' — ' + fmtTanggal(selesai);
  } catch (_) { return '-'; }
}

// ---------- ID fase Pendewasaan ----------
const ID_FASE_PENDEWASAAN = 3;
const NAMA_FASE_PENDEWASAAN = 'pendewasaan';

function isBatchPendewasaan(b) {
  // Sudah dipanen → skip
  const panen = b.panen || [];
  if (Array.isArray(panen) && panen.length > 0) return false;
  if (panen && panen.id_panen) return false;

  const tanggal = b.tanggal_tanam || b.seed_date;
  const umur = tanggal ? umurHari(tanggal) : 0;

  const faseArr = b.perpindahan_fase || b.fase || [];
  const faseSorted = [...faseArr].sort((x, y) =>
    (x.tanggal_mulai || '').localeCompare(y.tanggal_mulai || '') ||
    ((x.id_perpindahan || x.id || 0) - (y.id_perpindahan || y.id || 0))
  );
  const faseTerakhir = faseSorted.length ? faseSorted[faseSorted.length - 1] : null;

  if (faseTerakhir) {
    const idFase = faseTerakhir.id_fase || (faseTerakhir.fase?.id_fase);
    const namaFase = String(faseTerakhir.fase || faseTerakhir.nama_fase || '').toLowerCase();
    if (idFase === ID_FASE_PENDEWASAAN || namaFase.includes(NAMA_FASE_PENDEWASAAN)) return true;
  }

  // Cadangan: umur >= 22 hari dianggap dalam masa pendewasaan
  return umur >= 22;
}

// ---------- State ----------
let batches = [];
let permintaan = 0;

// ---------- Render daftar batch ----------
const PANAH = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M13 6l6 6-6 6"/></svg>';

function renderBatches() {
  const tb = $('rows');
  tb.replaceChildren();
  batches.forEach((b, i) => {
    const tanggal = b.tanggal_tanam || b.seed_date || '';
    const umur = tanggal ? umurHari(tanggal) : 0;
    const id = b.id_pengelolaan || b.id;

    const tr = el('tr');
    tr.style.setProperty('--i', String(Math.min(i, 10)));

    const tdKode = el('td');
    const btn = el('button', b.kode_pengelolaan || b.batch_code || '-', 'pr-pilih');
    btn.type = 'button';
    btn.setAttribute('aria-label', 'Lihat prediksi batch ' + (b.kode_pengelolaan || '-'));
    tdKode.appendChild(btn);

    const tdPanah = el('td');
    const box = el('div');
    const panah = el('span', undefined, 'pr-panah');
    panah.innerHTML = PANAH;
    box.appendChild(panah);
    tdPanah.appendChild(box);

    tr.append(
      tdKode,
      el('td', tanggal ? fmtTanggal(tanggal) : '-', 'pl'),
      el('td', umur + ' hari', 'pl'),
      tdPanah
    );
    tr.addEventListener('click', () => pilih(id));
    tb.appendChild(tr);
  });
}

// ---------- Label kondisi ke tampilan manusia ----------
function labelTanaman(v) {
  const map = {
    sehat: 'Sehat',
    pertumbuhan_lambat: 'Pertumbuhan Lambat',
    daun_menguning: 'Daun Menguning',
    layu: 'Layu',
    kutilang: 'Kutilang',
  };
  return map[v] || v || '-';
}
function labelInstalasi(v) {
  return { normal: 'Normal', terganggu: 'Terganggu', rusak: 'Rusak' }[v] || v || '-';
}
function labelCuaca(v) {
  return { cerah: 'Cerah', berawan: 'Berawan', mendung: 'Mendung', hujan: 'Hujan' }[v] || v || '-';
}

// ---------- Pilih batch → prediksi AI ----------
async function pilih(id) {
  const mine = ++permintaan;
  const b = batches.find((x) => (x.id_pengelolaan || x.id) === id);
  if (!b) return;

  setText('proses-batch', 'Batch ' + (b.kode_pengelolaan || b.batch_code || id));
  tampil('proses');

  try {
    const [res] = await Promise.all([
      apiFetch((ENDPOINTS.prediksiPanen || ENDPOINTS.budidaya) + '/' + id + '/prediksi-panen'),
      sleep(600),
    ]);

    if (mine !== permintaan) return;

    if (!res.ok) {
      const errJson = await res.json().catch(() => ({}));
      const msg = errJson.message || errJson.detail || 'Gagal mendapatkan prediksi. Pastikan server AI aktif.';
      const alertEl = $('alert');
      if (alertEl) { alertEl.textContent = msg; alertEl.hidden = false; }
      tampil('list');
      return;
    }

    const json = await res.json();
    // Response: { success, data: { prediksi: {...}, data_pendukung: {...} }, message }
    const data = json.data || json;
    const prediksi = data.prediksi || {};
    const dp = data.data_pendukung || {};

    // ── Kartu utama ──────────────────────────────────────────────────
    setText('r-kode', dp.kode_pengelolaan || b.kode_pengelolaan || '-');
    setText('r-fase', 'Pendewasaan');

    const statusVal = prediksi.status_kesiapan || '';
    const stEl = $('r-status');
    stEl.textContent = statusVal;
    stEl.className = 'pr-status ' + statusClass(statusVal);

    // Rentang estimasi sisa hari (berdasarkan residual kuantil q10/q90 model)
    const sisaHari = Number(prediksi.sisa_hari_panen ?? 0);
    const batasBawah = prediksi.batas_bawah_hari !== undefined && prediksi.batas_bawah_hari !== null
      ? Number(prediksi.batas_bawah_hari)
      : null;
    const batasAtas = prediksi.batas_atas_hari !== undefined && prediksi.batas_atas_hari !== null
      ? Number(prediksi.batas_atas_hari)
      : null;
    let rentangLabel;
    if (batasBawah !== null && batasAtas !== null) {
      rentangLabel = batasBawah === 0 && batasAtas === 0
        ? 'Siap panen sekarang'
        : batasBawah + ' - ' + batasAtas + ' hari lagi';
    } else {
      rentangLabel = sisaHari === 0
        ? 'Tanaman sudah siap panen sekarang'
        : sisaHari + ' hari lagi';
    }
    setText('r-rentang', rentangLabel);

    // Tanggal mulai & selesai panen
    const mulai = prediksi.perkiraan_tanggal_mulai;
    const selesai = prediksi.perkiraan_tanggal_selesai;
    setText('r-mulai', mulai ? fmtTanggal(mulai) : '-');
    setText('r-selesai', selesai ? fmtTanggal(selesai) : '-');

    // ── Data Pendukung (dari pencatatan batch yang dipilih) ──────────
    const tanggalTanam = dp.tanggal_tanam || (b.tanggal_tanam || b.seed_date || '');
    const umurAsli = dp.umur_tanaman_hari_asli ?? (tanggalTanam ? umurHari(tanggalTanam) : '-');
    setText('r-umur', umurAsli !== '-' ? umurAsli + ' hari' : '-');

    setText('r-jumlah', (dp.jumlah_tanaman_asli ?? dp.jumlah_tanaman) ? (dp.jumlah_tanaman_asli ?? dp.jumlah_tanaman) + ' tanaman' : '-');

    setText('r-ppm', dp.nilai_ppm ? dp.nilai_ppm + ' ppm' : '-');

    const ph = dp.nilai_ph;
    setText('r-ph', (ph !== null && ph !== undefined && ph !== '') ? fmt1(ph) : '-');

    const suhu = dp.suhu;
    setText('r-suhu', (suhu !== null && suhu !== undefined) ? fmt1(suhu) + ' °C' : '-');

    // Kondisi tanaman: tampilkan label manusia + kondisi asli dari pencatatan (dalam kurung)
    const tanamanLabel = labelTanaman(dp.kondisi_tanaman);
    const tanamanAsli = dp.kondisi_tanaman_asli || '';
    setText('r-tanaman', tanamanAsli
      ? tanamanLabel + (tanamanLabel.toLowerCase() !== tanamanAsli.toLowerCase() ? ' (' + tanamanAsli.substring(0, 40) + (tanamanAsli.length > 40 ? '…' : '') + ')' : '')
      : tanamanLabel
    );

    // Kondisi instalasi: tampilkan label + teks asli dari pencatatan
    const instalLabel = labelInstalasi(dp.kondisi_instalasi);
    const instalAsli = dp.kondisi_instalasi_asli || '';
    setText('r-instalasi', instalAsli
      ? instalLabel + (instalLabel.toLowerCase() !== instalAsli.toLowerCase() ? ' (' + instalAsli.substring(0, 40) + (instalAsli.length > 40 ? '…' : '') + ')' : '')
      : instalLabel
    );

    // Kondisi cuaca: dari kondisi_lingkungan batch (inputan pembudidaya)
    const cuacaLabel = labelCuaca(dp.kondisi_cuaca);
    const lingkunganAsli = dp.kondisi_lingkungan_asli || '';
    setText('r-cuaca', cuacaLabel + (lingkunganAsli ? ' (' + lingkunganAsli.substring(0, 50) + (lingkunganAsli.length > 50 ? '…' : '') + ')' : ''));

    // ── Tampilkan hasil ──────────────────────────────────────────────
    tampil('hasil');
    const judul = $('h-hasil');
    if (judul) judul.focus();

  } catch (err) {
    if (mine !== permintaan) return;
    const alertEl = $('alert');
    if (alertEl) {
      alertEl.textContent = 'Terjadi kesalahan saat memuat prediksi: ' + (err.message || 'unknown error');
      alertEl.hidden = false;
    }
    tampil('list');
  }
}

// ---------- Event listeners ----------
$('btn-kembali').addEventListener('click', () => { permintaan++; $('alert').hidden = true; tampil('list'); });
$('btn-logout').addEventListener('click', logout);

// ---------- Init ----------
(async function init() {
  try {
    const u = JSON.parse(localStorage.getItem('user') || '{}');
    $('user-email').textContent = u.email || '';
  } catch (_) { }

  const alertEl = $('alert');
  const skelEl = $('skel');
  const kosongEl = $('kosong');
  const listCardEl = $('list-card');

  // Ambil data batch dari Laravel (real API)
  if (typeof USE_MOCK !== 'undefined' && !USE_MOCK && typeof apiFetch === 'function') {
    try {
      const res = await apiFetch((typeof ENDPOINTS !== 'undefined' ? ENDPOINTS.budidaya : '/pengelolaan') + '?per_page=100');
      if (res && res.ok) {
        const json = await res.json();
        const rawBatches = Array.isArray(json.data)
          ? json.data
          : (Array.isArray(json.data?.data) ? json.data.data : []);

        batches = rawBatches
          .map((b) => {
            const rawFase = b.perpindahan_fase || [];
            const sortedFase = [...rawFase].sort((x, y) =>
              (x.tanggal_mulai || '').localeCompare(y.tanggal_mulai || '') ||
              ((x.id_perpindahan || x.id || 0) - (y.id_perpindahan || y.id || 0))
            );
            return {
              id_pengelolaan:    b.id_pengelolaan || b.id,
              kode_pengelolaan:  b.kode_pengelolaan || b.batch_code || '-',
              tanggal_tanam:     b.tanggal_tanam || b.seed_date,
              jumlah_tanaman:    b.jumlah_tanaman || b.plant_quantity || 0,
              perpindahan_fase:  sortedFase,
              panen:             b.panen || [],
            };
          })
          .filter(isBatchPendewasaan);
      } else {
        const errJson = await res?.json().catch(() => ({}));
        if (alertEl) {
          alertEl.textContent = 'Gagal memuat daftar batch: ' + (errJson.message || 'Periksa koneksi server.');
          alertEl.hidden = false;
        }
      }
    } catch (err) {
      if (alertEl) {
        alertEl.textContent = 'Gagal memuat daftar batch: ' + (err.message || 'Periksa koneksi server.');
        alertEl.hidden = false;
      }
    }
  }

  if (skelEl) skelEl.hidden = true;

  if (batches.length === 0) {
    if (kosongEl) {
      kosongEl.textContent = 'Belum ada batch pada fase pendewasaan untuk diprediksi. Tambahkan batch dan pindahkan ke fase Pendewasaan terlebih dahulu.';
      kosongEl.hidden = false;
    }
    return;
  }

  renderBatches();
  if (listCardEl) listCardEl.hidden = false;
})();
