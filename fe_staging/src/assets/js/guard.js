// Dipasang di halaman yang butuh login (dashboard, dll).
// Kalau belum login atau bukan Pembudidaya, lempar balik ke halaman Login.
(function () {
  const token = localStorage.getItem("token");
  const role = localStorage.getItem("role");

  if (!token || role !== ROLE_PEMBUDIDAYA) {
    window.location.replace(LOGIN_URL);
    return;
  }

  function fotoUrl(path) {
    if (!path) return "";
    if (/^(https?:|data:|blob:|\.\.\/|\/)/.test(path)) return path;
    return (typeof STORAGE_BASE_URL !== "undefined" ? STORAGE_BASE_URL : "") + String(path).replace(/^\/+/, "");
  }

  function bacaUser() {
    try { return JSON.parse(localStorage.getItem("user") || "{}"); } catch (_) { return {}; }
  }

  function renderSidebarUser() {
    const foot = document.querySelector(".sidebar-foot");
    if (!foot) return;
    let card = foot.querySelector(".sidebar-user");
    if (!card) {
      card = document.createElement("a");
      card.className = "sidebar-user";
      card.href = "profil.html";
      card.setAttribute("aria-label", "Buka Akun Saya");
      const av = document.createElement("span");
      av.className = "sidebar-avatar";
      av.setAttribute("aria-hidden", "true");
      const meta = document.createElement("span");
      meta.className = "sidebar-user-meta";
      const nm = document.createElement("span");
      nm.className = "sidebar-user-name";
      const rl = document.createElement("span");
      rl.className = "sidebar-user-role";
      rl.textContent = "Pembudidaya";
      meta.append(nm, rl);
      card.append(av, meta);
      const logoutBtn = foot.querySelector("#btn-logout");
      foot.insertBefore(card, logoutBtn || null);
    }

    const u = bacaUser();
    const nama = String(u.nama || u.name || u.email || "Pembudidaya").trim();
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
      sub.textContent = "Portal Pembudidaya";
      wrap.append(nm, sub);
      brand.appendChild(wrap);
    }

    const nav = sidebar.querySelector(".nav");
    if (nav && !nav.querySelector(".nav-group")) {
      const groups = [
        ["dashboard.html", "Ringkasan"],
        ["budidaya.html", "Budidaya & Penjualan"],
        ["prediksi-panen.html", "Prediksi & Aktivitas"],
        ["profil.html", "Pengaturan"],
      ];
      groups.forEach(([href, label]) => {
        const link = nav.querySelector('a[href="' + href + '"]');
        if (!link) return;
        const heading = document.createElement("span");
        heading.className = "nav-group";
        heading.textContent = label;
        nav.insertBefore(heading, link);
      });
    }

    renderSidebarUser();

    const btnLogout = document.getElementById("btn-logout");
    if (btnLogout) btnLogout.addEventListener("click", logout);
  }

  window.refreshSidebarUser = renderSidebarUser;
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", percantikSidebar);
  else percantikSidebar();
})();

async function logout() {
  const token = localStorage.getItem("token");
  if (token) {
    try {
      await fetch(API_BASE_URL + ENDPOINTS.logout, {
        method: "POST",
        headers: { Accept: "application/json", Authorization: "Bearer " + token },
      });
    } catch (_) {
      // Abaikan error jaringan saat logout; tetap hapus sesi lokal
    }
  }
  localStorage.removeItem("token");
  localStorage.removeItem("role");
  localStorage.removeItem("user");
  window.location.href = LOGIN_URL;
}