// ---------- Helper ----------
const $ = (id) => document.getElementById(id);
const show = (id, on = true) => { $(id).hidden = !on; };
function showAlert(id, message) { $(id).textContent = message; show(id); }
function hideAlert(id) { show(id, false); }
function el(tag, text, cls) {
  const e = document.createElement(tag);
  if (text !== undefined) e.textContent = text;
  if (cls) e.className = cls;
  return e;
}
function notify(msg) { showAlert("notice", msg); $("notice").focus(); }

const MSG_FORMAT = "Format data tidak sesuai";
const MSG_LENGKAP = "Data perlu dilengkapi";
const HARI_PENDEK = ["MIN", "SEN", "SEL", "RAB", "KAM", "JUM", "SAB"];

const pad = (n) => String(n).padStart(2, "0");
const toISODate = (d) => d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate());
const isoToday = () => toISODate(new Date());
const parseLocalISO = (iso) => {
  const [y, m, d] = String(iso).slice(0, 10).split("-").map(Number);
  return new Date(y, (m || 1) - 1, d || 1);
};
const addDaysISO = (iso, delta) => {
  const dt = parseLocalISO(iso);
  dt.setDate(dt.getDate() + delta);
  return toISODate(dt);
};
const fmtTanggal = (iso) => parseLocalISO(iso).toLocaleDateString("id-ID", {
  weekday: "long",
  day: "numeric",
  month: "long",
  year: "numeric",
});

let selectedDate = isoToday();
let windowEndDate = isoToday(); // Tanggal paling kanan di strip 7 hari (maksimal hari ini)
let todos = []; // kegiatan pada tanggal terpilih: { id_todo, nama_tugas, tanggal_tugas, status }
let requestSeq = 0;

const isToday = () => selectedDate === isoToday();

// ---------- Data palsu untuk fallback (USE_MOCK = true) ----------
const MOCK_TASKS = "mock_todo_tugas_v2";
const MOCK_DONE = "mock_todo_selesai_v2";

const readJSON = (key, fallback) => {
  try { const s = localStorage.getItem(key); if (s) return JSON.parse(s); } catch (_) {}
  return fallback;
};
const writeJSON = (key, v) => { try { localStorage.setItem(key, JSON.stringify(v)); } catch (_) {} };
const delay = (ms) => new Promise((r) => setTimeout(r, ms));

function mockTasks() {
  let arr = readJSON(MOCK_TASKS, null);
  if (!arr) {
    arr = [
      { id_todo: 1, nama_tugas: "Cek pH dan nutrisi air", tanggal_mulai: "2000-01-01" },
      { id_todo: 2, nama_tugas: "Bersihkan instalasi pipa", tanggal_mulai: "2000-01-01" },
      { id_todo: 3, nama_tugas: "Catat kondisi tanaman pagi hari", tanggal_mulai: "2000-01-01" },
    ];
    writeJSON(MOCK_TASKS, arr);
  }
  return arr;
}
const mockDoneForDate = (dateStr) => (readJSON(MOCK_DONE, {})[dateStr] || []);

// ---------- Panggilan ke BE ----------
const TODO_PATH = (typeof ENDPOINTS !== "undefined" && ENDPOINTS.todo) || "/to-do";

async function fetchTodos(dateStr) {
  if (USE_MOCK) {
    await delay(200);
    const done = mockDoneForDate(dateStr);
    return mockTasks()
      .filter((t) => (t.tanggal_mulai || "2000-01-01") <= dateStr)
      .map((t) => ({
        ...t,
        tanggal_tugas: dateStr,
        status: done.includes(t.id_todo),
      }));
  }

  const res = await apiFetch(
    TODO_PATH + "?tanggal_tugas=" + encodeURIComponent(dateStr) + "&per_page=100&_t=" + Date.now(),
    { cache: "no-store" }
  );
  if (!res || !res.ok) throw new Error("Gagal mengambil daftar tugas");
  const json = await res.json();
  const d = json.data ?? json;
  const rows = Array.isArray(d) ? d : (d.data || []);

  return rows
    .filter((t) => !t.tanggal_tugas || String(t.tanggal_tugas).slice(0, 10) === dateStr)
    .map((t) => ({
      id_todo: t.id_todo || t.id,
      nama_tugas: t.nama_tugas || t.title,
      tanggal_tugas: t.tanggal_tugas || t.task_date || dateStr,
      status: !!t.status,
    }));
}

// Tambah kegiatan: selalu untuk hari ini
async function createTodo(nama) {
  const todayStr = isoToday();
  if (USE_MOCK) {
    await delay(300);
    const arr = mockTasks();
    const item = {
      id_todo: arr.reduce((m, t) => Math.max(m, t.id_todo), 0) + 1,
      nama_tugas: nama,
      tanggal_mulai: todayStr,
    };
    arr.push(item);
    writeJSON(MOCK_TASKS, arr);
    return { ...item, tanggal_tugas: todayStr, status: false };
  }

  const res = await apiFetch(TODO_PATH, {
    method: "POST",
    body: JSON.stringify({
      nama_tugas: nama,
      tanggal_tugas: todayStr,
      status: false,
    }),
  });
  if (!res) return null;
  if (res.status === 422) {
    const errJson = await res.json().catch(() => ({}));
    throw new Error(errJson.message || MSG_FORMAT);
  }
  let json = {};
  try { json = await res.json(); } catch (_) {}
  if (!res.ok) throw new Error(json.message || "Kegiatan gagal disimpan.");
  const item = json.data ?? json;
  return {
    id_todo: item.id_todo || item.id,
    nama_tugas: item.nama_tugas || item.title,
    tanggal_tugas: item.tanggal_tugas || item.task_date || todayStr,
    status: !!item.status,
  };
}

// Centang atau batal centang kegiatan (hanya untuk hari ini)
async function setStatus(id, checked) {
  const todayStr = isoToday();
  if (USE_MOCK) {
    await delay(150);
    const all = readJSON(MOCK_DONE, {});
    const set = new Set(all[todayStr] || []);
    checked ? set.add(id) : set.delete(id);
    all[todayStr] = [...set];
    writeJSON(MOCK_DONE, all);
    return true;
  }

  let res;
  if (checked) {
    res = await apiFetch(TODO_PATH + "/" + encodeURIComponent(id) + "/complete", { method: "POST" });
  } else {
    res = await apiFetch(TODO_PATH + "/" + encodeURIComponent(id), {
      method: "PUT",
      body: JSON.stringify({ status: false }),
    });
  }

  if (!res) return false;
  if (!res.ok) {
    let errJson = {};
    try { errJson = await res.json(); } catch (_) {}
    throw new Error(errJson.message || "Status kegiatan gagal diperbarui.");
  }
  return true;
}

// ---------- Tampilan: strip tanggal 7 hari & daftar kegiatan (UC14) ----------
function renderWeekStrip() {
  const todayStr = isoToday();
  if (selectedDate > todayStr) selectedDate = todayStr;
  if (windowEndDate > todayStr) windowEndDate = todayStr;

  const startISO = addDaysISO(windowEndDate, -6);

  const container = $("week-days");
  container.replaceChildren();

  for (let i = 0; i < 7; i++) {
    const dateStr = addDaysISO(startISO, i);
    const dt = parseLocalISO(dateStr);
    const active = dateStr === selectedDate;

    const col = el("div", undefined, "day-col" + (active ? " is-selected" : ""));
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "day-btn" + (active ? " active" : "");
    btn.setAttribute("role", "option");
    btn.setAttribute("aria-selected", active ? "true" : "false");
    btn.setAttribute("aria-label", fmtTanggal(dateStr));

    const dayName = el("span", HARI_PENDEK[dt.getDay()], "day-name");
    const dayNum = el("span", String(dt.getDate()), "day-num");
    btn.append(dayName, dayNum);
    btn.addEventListener("click", () => {
      if (dateStr === selectedDate) return;
      hideAlert("notice");
      loadTodosForDate(dateStr);
    });

    const dot = el("span", undefined, "day-dot");
    dot.setAttribute("aria-hidden", "true");

    col.append(btn, dot);
    container.appendChild(col);
  }

  const todayMode = isToday();
  $("btn-next-week").disabled = windowEndDate >= todayStr;
  show("btn-add", todayMode);
  if (!todayMode) show("form", false);
}

function makeItem(t) {
  const done = !!t.status;
  const readonly = !isToday();
  const li = el("li", undefined, "todo-item" + (done ? " done" : "") + (readonly ? " readonly" : ""));
  const label = el("label");
  const cb = el("input");
  cb.type = "checkbox";
  cb.checked = done;
  cb.disabled = readonly;
  cb.dataset.id = t.id_todo;
  if (!readonly) {
    cb.addEventListener("change", () => toggle(t.id_todo, cb.checked));
  }
  label.append(cb, el("span", t.nama_tugas, "nama"));
  li.appendChild(label);
  return li;
}

function fillList(listId, emptyId, items) {
  const ul = $(listId);
  ul.replaceChildren();
  items.forEach((t) => ul.appendChild(makeItem(t)));
  show(emptyId, items.length === 0);
}

function render() {
  renderWeekStrip();
  const todayMode = isToday();
  $("date-title").textContent = (todayMode ? "Hari ini, " : "") + fmtTanggal(selectedDate);

  const belum = todos.filter((t) => !t.status);
  const selesai = todos.filter((t) => t.status);

  $("n-belum").textContent = belum.length;
  $("n-selesai").textContent = selesai.length;
  $("empty-belum").textContent = todos.length && !belum.length
    ? (todayMode ? "Semua kegiatan hari ini sudah selesai." : "Semua kegiatan pada tanggal ini sudah selesai.")
    : (todayMode ? "Belum ada kegiatan. Tekan Tambah Kegiatan untuk mulai." : "Tidak ada kegiatan pada tanggal ini.");
  $("empty-selesai").textContent = todayMode
    ? "Belum ada kegiatan yang selesai."
    : "Tidak ada kegiatan yang selesai pada tanggal ini.";

  fillList("list-belum", "empty-belum", belum);
  fillList("list-selesai", "empty-selesai", selesai);
}

async function loadTodosForDate(dateStr) {
  const todayStr = isoToday();
  selectedDate = !dateStr || dateStr > todayStr ? todayStr : dateStr;
  if (selectedDate > windowEndDate) windowEndDate = selectedDate;
  if (selectedDate < addDaysISO(windowEndDate, -6)) windowEndDate = selectedDate;
  if (windowEndDate > todayStr) windowEndDate = todayStr;

  const seq = ++requestSeq;

  hideAlert("alert");
  todos = [];
  render();

  try {
    const data = await fetchTodos(selectedDate);
    if (seq !== requestSeq) return;
    if (data) {
      todos = data;
      render();
    }
  } catch (err) {
    if (seq !== requestSeq) return;
    showAlert("alert", err.message || "Daftar kegiatan belum bisa dimuat. Coba muat ulang halaman.");
  }
}

async function toggle(id, checked) {
  if (!isToday()) return;
  hideAlert("alert");
  hideAlert("notice");
  const activeCb = document.querySelector('input[data-id="' + id + '"]');
  if (activeCb) activeCb.disabled = true;
  try {
    const ok = await setStatus(id, checked);
    if (!ok) return;
    const t = todos.find((x) => String(x.id_todo) === String(id));
    if (t) t.status = checked;
  } catch (err) {
    showAlert("alert", err.message || "Status kegiatan gagal diperbarui.");
  } finally {
    render();
    const cb = document.querySelector('input[data-id="' + id + '"]');
    if (cb) cb.focus();
  }
}

// ---------- Navigasi strip tanggal ----------
$("btn-prev-week").addEventListener("click", () => {
  hideAlert("notice");
  windowEndDate = addDaysISO(windowEndDate, -7);
  loadTodosForDate(windowEndDate);
});
$("btn-next-week").addEventListener("click", () => {
  hideAlert("notice");
  const todayStr = isoToday();
  const nextEnd = addDaysISO(windowEndDate, 7);
  windowEndDate = nextEnd > todayStr ? todayStr : nextEnd;
  loadTodosForDate(windowEndDate);
});

// ---------- Tambah kegiatan (UC15) ----------
$("btn-add").addEventListener("click", () => {
  if (!isToday()) return;
  hideAlert("notice");
  hideAlert("form-alert");
  $("f-nama").value = "";
  show("form");
  $("f-nama").focus();
});

$("f-cancel").addEventListener("click", () => show("form", false));

$("form").addEventListener("submit", async (e) => {
  e.preventDefault();
  if (!isToday()) return;
  hideAlert("form-alert");
  const nama = $("f-nama").value.trim();

  if (!nama) return showAlert("form-alert", MSG_LENGKAP);
  if (nama.length > 150) return showAlert("form-alert", MSG_FORMAT);

  const btn = $("btn-save");
  btn.disabled = true;
  btn.textContent = "Menyimpan...";

  try {
    const item = await createTodo(nama);
    if (!item) return;
    if (item.status === undefined) item.status = false;
    todos.push(item);

    show("form", false);
    render();
    notify("Kegiatan berhasil ditambahkan.");
  } catch (err) {
    showAlert("form-alert", err.message || "Tidak bisa terhubung ke server. Coba lagi nanti.");
  } finally {
    btn.disabled = false;
    btn.textContent = "Simpan";
  }
});

$("btn-logout").addEventListener("click", logout);

// ---------- Mulai ----------
(async function init() {
  try {
    const u = JSON.parse(localStorage.getItem("user") || "{}");
    $("user-email").textContent = u.email || "";
  } catch (_) {}

  await loadTodosForDate(isoToday());
})();
