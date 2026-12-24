document.addEventListener("DOMContentLoaded", () => {
  // ---- Account dropdown ----
  const accountMenu    = document.querySelector(".account-menu");
  const accountTrigger = document.querySelector(".account-trigger");

  if (accountMenu && accountTrigger) {
    const setAccountOpen = (open) => {
      accountMenu.classList.toggle("open", open);
      accountTrigger.setAttribute("aria-expanded", String(open));
    };
    accountTrigger.setAttribute("aria-expanded", "false");
    accountTrigger.setAttribute("aria-haspopup", "true");

    accountTrigger.addEventListener("click", (e) => {
      e.stopPropagation();
      setAccountOpen(!accountMenu.classList.contains("open"));
    });

    document.addEventListener("click", (e) => {
      if (!accountMenu.contains(e.target)) setAccountOpen(false);
    });
  }

  // ---- Mobile sidebar ----
  const mobileMenuBtn = document.querySelector(".mobile-menu");
  const sidebar       = document.getElementById("sidebar");
  const body          = document.body;

  if (mobileMenuBtn && sidebar) {
    const setSidebarOpen = (open) => {
      sidebar.classList.toggle("is-open", open);
      body.classList.toggle("sidebar-open", open);
      mobileMenuBtn.setAttribute("aria-expanded", String(open));
    };
    mobileMenuBtn.setAttribute("aria-expanded", "false");

    mobileMenuBtn.addEventListener("click", (e) => {
      e.stopPropagation();
      setSidebarOpen(!sidebar.classList.contains("is-open"));
    });

    document.addEventListener("click", (e) => {
      if (!body.classList.contains("sidebar-open")) return;
      if (sidebar.contains(e.target) || mobileMenuBtn.contains(e.target)) return;
      setSidebarOpen(false);
    });
  }

  // ---- Escape closes both ----
  document.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    accountMenu?.classList.remove("open");
    accountTrigger?.setAttribute("aria-expanded", "false");
    if (body.classList.contains("sidebar-open")) {
      sidebar.classList.remove("is-open");
      body.classList.remove("sidebar-open");
      mobileMenuBtn?.setAttribute("aria-expanded", "false");
    }
  });
});