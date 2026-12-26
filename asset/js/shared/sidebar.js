/* ===================================================
   PSU × IZN — Admin Sidebar
   Dropdown accordion + mobile off-canvas drawer
   =================================================== */

document.addEventListener("DOMContentLoaded", () => {

  /* ---- dropdown accordion ---- */
  const dropdowns = document.querySelectorAll(".sidebar-dropdown");

  dropdowns.forEach((dropdown) => {
    const toggle = dropdown.querySelector(".dropdown-toggle");
    if (!toggle) return;

    toggle.addEventListener("click", () => {
      dropdowns.forEach((item) => {
        if (item !== dropdown) setOpen(item, false);
      });
      setOpen(dropdown, !dropdown.classList.contains("open"));
    });
  });

  function setOpen(item, open) {
    item.classList.toggle("open", open);
    const button = item.querySelector(".dropdown-toggle[aria-expanded]");
    if (button) button.setAttribute("aria-expanded", String(open));
  }

  /* ---- "Find a page" box (admin menu only) ---- */
  const find = document.getElementById("menuFind");
  const menu = document.querySelector("#mainSidebar .sidebar-menu");
  if (find && menu) {
    const links = Array.from(menu.querySelectorAll("a"));
    const none = document.getElementById("menuNone");
    const search = () => {
      const q = find.value.trim().toLowerCase();
      menu.classList.toggle("is-finding", q !== "");
      let shown = 0;
      links.forEach((a) => {
        const words = (a.textContent + " " + (a.dataset.group || "") + " " + a.title.split(" (shows in")[0]).toLowerCase();
        a.hidden = q !== "" && !words.includes(q);
        if (!a.hidden) shown++;
      });
      Array.from(menu.children).forEach((li) => { li.hidden = q !== "" && !li.querySelector("a:not([hidden])"); });
      if (none) none.hidden = shown > 0;
    };
    find.addEventListener("input", search);
    find.addEventListener("keydown", (e) => {
      if (e.key === "Enter") {
        const first = find.value.trim() && links.find((a) => !a.hidden);
        if (first) first.click();
      } else if (e.key === "Escape" && find.value) {
        find.value = "";
        search();
      }
    });
  }

  /* ---- show the open page in a long admin menu ---- */
  const nowOpen = document.querySelector("#mainSidebar .sidebar-scroll a.active");
  const box = nowOpen && nowOpen.closest(".sidebar-scroll");
  if (box) box.scrollTop = Math.max(0, nowOpen.getBoundingClientRect().bottom - box.getBoundingClientRect().bottom + 60);

  /* ---- mobile off-canvas drawer ---- */
  const sidebar  = document.getElementById('mainSidebar');
  const overlay  = document.getElementById('sidebarOverlay');
  const openBtn  = document.getElementById('sidebarToggle'); // lives in topbar.php
  const closeBtn = document.getElementById('sidebarClose');  // lives in sidebar.php

  if (!sidebar) return;

  function toggleSidebar(open) {
    sidebar.classList.toggle('open', open);
    if (overlay) overlay.classList.toggle('visible', open);
    document.body.style.overflow = open ? 'hidden' : '';
  }

  if (openBtn) {
    openBtn.addEventListener('click', () => toggleSidebar(true));
  }

  if (closeBtn) {
    closeBtn.addEventListener('click', () => toggleSidebar(false));
  }

  if (overlay) {
    overlay.addEventListener('click', () => toggleSidebar(false));
  }

  // close the drawer automatically if the viewport is resized
  // back up to desktop while it's open
  window.addEventListener('resize', () => {
    if (window.innerWidth > 860) {
      toggleSidebar(false);
    }
  });
});