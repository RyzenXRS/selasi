// Detail Riwayat Budidaya (UC17).
// Dimuat SETELAH riwayat.js. Menggantikan showDetail() lama supaya tampilan detail lebih rapi
// dan fase dihitung otomatis dari tanggal tanam. Data dan pemanggilan API di riwayat.js tidak diubah.
(function () {
  const tgl = (s) => toDate(String(s).slice(0, 10)).toLocaleDateString("id-ID", { day: "numeric", month: "short", year: "numeric" });
  const tglPanjang = (s) => (s ? toDate(String(s).slice(0, 10)).toLocaleDateString("id-ID", { dateStyle: "long" }) : "-");

  // Fase otomatis: Semai 1-14 hari, Peremajaan 15-21 hari, Pendewasaan 22 hari s/d panen.
  // Baris tabel muncul bertahap sesuai umur batch (atau sampai tanggal panen kalau sudah dipanen).
  function hitungFase(b) {
    const tanam = b.tanggal_tanam ? String(b.tanggal_tanam).slice(0, 10) : "";
    if (!tanam) return { fase: [] };
    const tglPanen = b.panen && b.panen.tanggal_panen ? String(b.panen.tanggal_panen).slice(0, 10) : "";
    const umur = selisih(toDate(tanam), tglPanen ? toDate(tglPanen) : today());

    const fase = [];

    // 1. Semai (1 - 14 hari)
    const selesaiSemai = addDays(tanam, 14);
    const lewatSemai = umur >= 15;
    fase.push({
      no: 1,
      nama: "Semai",
      mulai: tanam,
      akhir: lewatSemai ? selesaiSemai : "",
      selesai: lewatSemai,
      lama: "14 hari",
    });

    // 2. Peremajaan (15 - 21 hari)
    if (umur >= 15) {
      const mulaiPeremajaan = addDays(tanam, 15);
      const selesaiPeremajaan = addDays(tanam, 21);
      const lewatPeremajaan = umur >= 22;
      fase.push({
        no: 2,
        nama: "Peremajaan",
        mulai: mulaiPeremajaan,
        akhir: lewatPeremajaan ? selesaiPeremajaan : "",
        selesai: lewatPeremajaan,
        lama: "7 hari",
      });
    }

    // 3. Pendewasaan (22 hari s/d panen)
    if (umur >= 22) {
      const mulaiPendewasaan = addDays(tanam, 22);
      fase.push({
        no: 3,
        nama: "Pendewasaan",
        mulai: mulaiPendewasaan,
        akhir: tglPanen || "",
        selesai: !!tglPanen,
        lama: "24 hari",
      });
    }

    return { fase };
  }

  function baris(label, nilai, lebar) {
    const r = el("div", undefined, "dt-row" + (lebar ? " wide" : ""));
    r.append(el("dt", label), el("dd", nilai === undefined || nilai === null || nilai === "" ? "-" : String(nilai)));
    return r;
  }
  function bagian(judul, ...isi) {
    const s = el("section", undefined, "dt-sec");
    s.append(el("h3", judul), ...isi);
    return s;
  }

  window.showDetail = function (id) {
    const b = data.find((x) => String(x.id) === String(id));
    if (!b) return showList();

    const { fase } = hitungFase(b);

    // Kepala: kode batch, status, ringkasan singkat
    const judul = el("h2", b.kode_pengelolaan, "dt-title");
    judul.tabIndex = -1;
    const meta = el("p", `${b.jumlah_tanaman} tanaman · ${b.lokasi || "-"} · Tanam ${b.tanggal_tanam ? tgl(b.tanggal_tanam) : "-"}`, "dt-meta");
    const kiri = el("div"); kiri.append(judul, meta);
    const badge = el("span", b.status, STATUS_CLASS[b.status] || "badge");
    const kembali = el("button", "Kembali", "btn btn-ghost");
    kembali.type = "button";
    kembali.addEventListener("click", showList);
    const kanan = el("div", undefined, "dt-side"); kanan.append(badge, kembali);
    const head = el("header", undefined, "dt-head"); head.append(kiri, kanan);

    // Kondisi budidaya
    const kondisi = el("dl", undefined, "dt-list");
    kondisi.append(
      baris("Kondisi tanaman", b.kondisi_tanaman),
      baris("Kondisi air dan nutrisi", b.kondisi_air_nutrisi),
      baris("Kondisi instalasi", b.kondisi_instalasi),
      baris("Kondisi lingkungan", b.kondisi_lingkungan),
      baris("Nilai pH", b.nilai_ph === undefined || b.nilai_ph === null || b.nilai_ph === "" ? "-" : fmtAngka(b.nilai_ph)),
      baris("Catatan", b.catatan, true)
    );

    // Riwayat perpindahan fase (tampilan tabel seperti di Data Budidaya sebelumnya)
    const tableWrap = el("div", undefined, "table-wrap dt-hist-wrap");
    const table = el("table");
    const thead = el("thead");
    const headTr = el("tr");
    ["Urutan", "Fase", "Mulai", "Selesai", "Lama"].forEach((kolom) => headTr.appendChild(el("th", kolom)));
    thead.appendChild(headTr);

    const tbody = el("tbody");
    if (fase.length) {
      fase.forEach((f) => {
        const tr = el("tr");
        tr.append(
          el("td", String(f.no)),
          el("td", f.nama),
          el("td", tglPanjang(f.mulai)),
          el("td", f.selesai ? tglPanjang(f.akhir) : "Berjalan"),
          el("td", f.lama)
        );
        tbody.appendChild(tr);
      });
    } else {
      const tr = el("tr");
      const td = el("td", "Tanggal tanam belum tercatat.");
      td.colSpan = 5;
      tr.appendChild(td);
      tbody.appendChild(tr);
    }
    table.append(thead, tbody);
    tableWrap.appendChild(table);

    // Data panen
    const p = b.panen;
    let panen;
    if (p) {
      panen = el("dl", undefined, "dt-figs");
      [["Kode panen", p.kode_panen], ["Tanggal panen", p.tanggal_panen ? tgl(p.tanggal_panen) : "-"],
       ["Jumlah panen", p.jumlah_panen + " tanaman"], ["Berat panen", fmtAngka(p.berat_panen) + " kg"],
       ["Kondisi hasil panen", p.kondisi_hasil_panen]].forEach(([k, v]) => {
        const d = el("div"); d.append(el("dt", k), el("dd", v || "-")); panen.appendChild(d);
      });
    } else {
      panen = el("p", "Belum ada data panen untuk batch ini.", "dt-none");
    }

    const box = $("detail");
    box.className = "panel dt";
    box.replaceChildren(
      head,
      bagian("Kondisi budidaya", kondisi),
      bagian("Riwayat perpindahan fase", tableWrap),
      bagian("Data panen", panen)
    );

    showOnly("detail");
    document.querySelector(".page")?.scrollTo({ top: 0 });
    window.scrollTo({ top: 0 });
    judul.focus({ preventScroll: true });
  };
})();

// ---------- Riwayat Transaksi: klik di baris mana pun untuk membuka detail ----------
// Memakai tombol nomor pesanan yang sudah dibuat riwayat.js, jadi pemanggilan detail ke backend tidak berubah.
(function () {
  const rows = document.getElementById("tx-rows");
  if (!rows) return;
  rows.addEventListener("click", function (e) {
    if (e.target.closest(".link-nomor")) return;                          // tombolnya sendiri sudah punya aksi
    if (window.getSelection && String(window.getSelection())) return;     // jangan buka saat pengguna menyeleksi teks
    const tr = e.target.closest("tr");
    const tombol = tr && tr.querySelector(".link-nomor");
    if (tombol) tombol.click();
  });
})();

// ---------- Riwayat Transaksi: tampilan detail (UC29) ----------
// Menggantikan renderDetailTx() lama dengan tampilan satu kolom yang dikelompokkan.
// Pengambilan data ke backend (fetchDetailTx) di riwayat.js tidak diubah.
(function () {
  function baris(label, nilai, kelas) {
    const r = el("div", undefined, "dt-row" + (kelas ? " " + kelas : ""));
    const dd = el("dd");
    if (nilai instanceof Node) dd.appendChild(nilai);
    else dd.textContent = nilai === undefined || nilai === null || nilai === "" ? "-" : String(nilai);
    r.append(el("dt", label), dd);
    return r;
  }
  function bagian(judul, ...isi) {
    const s = el("section", undefined, "dt-sec");
    const dl = el("dl", undefined, "dt-list");
    dl.append(...isi);
    s.append(el("h3", judul), dl);
    return s;
  }
  function bagianKonten(judul, ...node) {
    const s = el("section", undefined, "dt-sec");
    s.append(el("h3", judul), ...node);
    return s;
  }
  function jumlahSatuan(v, satuan) {
    const n = Number(v);
    if (v === null || v === undefined || v === "" || Number.isNaN(n)) return "-";
    const sat = String(satuan || "").toLowerCase() === "pcs" ? "pcs" : "kg";
    return n.toLocaleString("id-ID", { maximumFractionDigits: sat === "pcs" ? 0 : 2 }) + " " + sat;
  }

  window.renderDetailTx = function (p) {
    const judul = el("h2", p.nomor_pesanan || "-", "dt-title");
    judul.id = "tx-nomor";
    judul.tabIndex = -1;
    const kiri = el("div");
    kiri.appendChild(judul);
    if (p.kode_batch) kiri.appendChild(el("p", "Kode batch " + p.kode_batch, "dt-meta"));

    const badge = el("span", p.status_pesanan || "-", badgeTx(p.status_pesanan));
    const kembali = el("button", "Kembali", "btn btn-ghost");
    kembali.type = "button";
    kembali.addEventListener("click", renderTx);
    const kanan = el("div", undefined, "dt-side");
    kanan.append(badge, kembali);
    const head = el("header", undefined, "dt-head");
    head.append(kiri, kanan);

    const daftarItem = Array.isArray(p.items) && p.items.length
      ? p.items
      : [{
          nama_produk: p.nama_produk,
          jumlah: p.jumlah_produk,
          harga_satuan: p.harga_produk,
          subtotal: p.subtotal_produk,
          satuan: p.satuan || "kg",
        }];

    const itemWrap = el("div", undefined, "table-wrap dt-hist-wrap");
    const itemTable = el("table");
    const thead = el("thead");
    const htr = el("tr");
    ["Produk", "Jumlah", "Harga satuan", "Subtotal"].forEach((kolom) => htr.appendChild(el("th", kolom)));
    thead.appendChild(htr);
    const tbody = el("tbody");
    daftarItem.forEach((it) => {
      const tr = el("tr");
      const sat = String(it.satuan || "").toLowerCase() === "pcs" ? "pcs" : "kg";
      tr.append(
        el("td", it.nama_produk || "-"),
        el("td", jumlahSatuan(it.jumlah, sat)),
        el("td", rupiah(it.harga_satuan) + " / " + sat),
        el("td", rupiah(it.subtotal))
      );
      tbody.appendChild(tr);
    });
    itemTable.append(thead, tbody);
    itemWrap.appendChild(itemTable);

    const box = $("t-detail");
    box.className = "panel dt";
    box.replaceChildren(
      head,
      bagian("Informasi pesanan",
        baris("Nomor pesanan", p.nomor_pesanan),
        baris("Tanggal pesanan", fmtWaktu(p.tanggal_pesanan)),
        baris("Nama pembeli", p.nama_pembeli),
        baris("Status pesanan", badgeNode(p.status_pesanan))
      ),
      bagianKonten("Rincian produk", itemWrap),
      bagian("Pembayaran",
        baris("Metode pembayaran", p.metode_pembayaran),
        baris("Status pembayaran", badgeNode(p.status_pembayaran)),
        baris("Tanggal pembayaran", fmtWaktu(p.tanggal_pembayaran, "Belum dibayar")),
        baris("Total pembayaran", rupiah(p.total_pembayaran), "total")
      )
    );

    showOnly("t-detail");
    document.querySelector(".page")?.scrollTo({ top: 0 });
    window.scrollTo({ top: 0 });
    judul.focus({ preventScroll: true });
  };
})();