// Penjaga halaman Pembeli: hanya Pembeli yang sudah login boleh membuka halaman ini.
// Dipakai setelah config.js di dashboard-pembeli.html dan profil-pembeli.html.
(function () {
  const LOGIN_URL = "login-pembeli.html";

  if (!localStorage.getItem("token") || localStorage.getItem("role") !== "pembeli") {
    location.replace(LOGIN_URL);
    return;
  }

  // Dipanggil juga oleh apiFetch (config.js) kalau token ditolak BE (401)
  window.logout = function () {
    ["token", "role", "user"].forEach((k) => localStorage.removeItem(k));
    location.href = LOGIN_URL;
  };

  function fotoUrl(path) {
    if (!path) return "";
    if (/^(https?:|data:|blob:|\.\.\/|\/)/.test(path)) return path;
    return (typeof STORAGE_BASE_URL !== "undefined" ? STORAGE_BASE_URL : "") + String(path).replace(/^\/+/, "");
  }

  function pasangProfilPojok() {
    if (/(?:^|\/)profil-pembeli\.html$/i.test(location.pathname)) return;
    if (document.querySelector('.sidebar .nav a[aria-current="page"][href="profil-pembeli.html"]')) return;
    if (!document.querySelector(".app") || document.querySelector(".pp-profil")) return;
    let u = {};
    try { u = JSON.parse(localStorage.getItem("user") || "{}"); } catch (_) {}
    const nama = String(u.nama || u.name || "").trim();
    const inisial = nama.split(/\s+/).filter(Boolean).slice(0, 2).map((k) => k[0].toUpperCase()).join("") || "?";

    const a = document.createElement("a");
    a.className = "pp-profil";
    a.href = "profil-pembeli.html";
    a.setAttribute("aria-label", "Profil Saya");

    const url = fotoUrl(u.foto_profil);
    if (url) {
      const img = document.createElement("img");
      img.alt = "";
      img.src = url;
      img.addEventListener("error", () => { img.remove(); a.textContent = inisial; });
      a.appendChild(img);
    } else {
      a.textContent = inisial;
    }

    let topbar = document.querySelector(".topbar");
    if (topbar) {
      const head = document.querySelector(".page > .page-head");
      if (head && !topbar.closest(".page-top")) {
        const top = document.createElement("div");
        top.className = "page-top";
        head.parentNode.insertBefore(top, head);
        top.append(head, topbar);
      }
      topbar.appendChild(a);
    } else {
      a.classList.add("fixed");
      (document.querySelector(".page") || document.body).appendChild(a);
    }
  }

  function renderSidebarUser() {
    const foot = document.querySelector(".sidebar-foot");
    if (!foot) return;
    let card = foot.querySelector(".sidebar-user");
    if (!card) {
      card = document.createElement("a");
      card.className = "sidebar-user";
      card.href = "profil-pembeli.html";
      card.setAttribute("aria-label", "Buka Profil Saya");
      const av = document.createElement("span");
      av.className = "sidebar-avatar";
      av.setAttribute("aria-hidden", "true");
      const meta = document.createElement("span");
      meta.className = "sidebar-user-meta";
      const nm = document.createElement("span");
      nm.className = "sidebar-user-name";
      const rl = document.createElement("span");
      rl.className = "sidebar-user-role";
      rl.textContent = "Pembeli";
      meta.append(nm, rl);
      card.append(av, meta);
      const logoutBtn = foot.querySelector("#btn-logout");
      foot.insertBefore(card, logoutBtn || null);
    }

    let u = {};
    try { u = JSON.parse(localStorage.getItem("user") || "{}"); } catch (_) {}
    const nama = String(u.nama || u.name || u.email || "Pembeli").trim();
    const inisial = nama.split(/\s+/).filter(Boolean).slice(0, 2).map((k) => k[0].toUpperCase()).join("") || "P";
    const av = card.querySelector(".sidebar-avatar");
    av.textContent = "";
    const url = fotoUrl(u.foto_profil);
    if (url) {
      const img = document.createElement("img");
      img.alt = "";
      img.src = url;
      img.addEventListener("error", () => { img.remove(); av.textContent = inisial; });
      av.appendChild(img);
    } else {
      av.textContent = inisial;
    }
    card.querySelector(".sidebar-user-name").textContent = nama;
  }

  function percantikSidebar() {
    const sidebar = document.querySelector(".sidebar");
    if (!sidebar || sidebar.dataset.enhanced === "1") return;
    sidebar.dataset.enhanced = "1";

    const brand = sidebar.querySelector(".brand");
    if (brand && !brand.querySelector(".brand-text")) {
      const titleText = brand.textContent.trim() || "SelaSI";
      brand.textContent = "";
      const wrap = document.createElement("span");
      wrap.className = "brand-text";
      const nm = document.createElement("span");
      nm.className = "brand-name";
      nm.textContent = titleText;
      const sub = document.createElement("span");
      sub.className = "brand-sub";
      sub.textContent = "Belanja Hidroponik";
      wrap.append(nm, sub);
      brand.appendChild(wrap);
    }

    const nav = sidebar.querySelector(".nav");
    if (nav && !nav.querySelector(".nav-group")) {
      [
        ["katalog-pembeli.html", "Belanja"],
        ["profil-pembeli.html", "Akun"],
      ].forEach(([href, label]) => {
        const link = nav.querySelector('a[href="' + href + '"]');
        if (!link) return;
        const heading = document.createElement("span");
        heading.className = "nav-group";
        heading.textContent = label;
        nav.insertBefore(heading, link);
      });
    }

    renderSidebarUser();
  }

  window.refreshSidebarUser = renderSidebarUser;

  function siap() {
    // Menu "Penjualan dan Transaksi" dari config.js khusus Pembudidaya, jadi dibuang dari sidebar Pembeli
    document.querySelectorAll('.sidebar .nav a[href="pesanan.html"]').forEach((a) => a.remove());

    // Hapus email di pojok kiri bawah (atas tombol Keluar)
    document.querySelectorAll("#user-email").forEach((el) => el.remove());

    percantikSidebar();
    pasangProfilPojok();

    const btn = document.getElementById("btn-logout");
    if (btn) btn.addEventListener("click", window.logout);
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", siap);
  else siap();
})();