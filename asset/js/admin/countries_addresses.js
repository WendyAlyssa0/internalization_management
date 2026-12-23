/* Script for admin/countries_addresses.php */
document.addEventListener("DOMContentLoaded", () => {
  const csrfToken = window.COUNTRIES_CSRF;
const endpoint = window.location.pathname + '?page=countries_addresses';
  /* ---------- DATA ---------- */
  const COUNTRIES = "Afghanistan,Albania,Algeria,Andorra,Angola,Antigua and Barbuda,Argentina,Armenia,Australia,Austria,Azerbaijan,Bahamas,Bahrain,Bangladesh,Barbados,Belarus,Belgium,Belize,Benin,Bhutan,Bolivia,Bosnia and Herzegovina,Botswana,Brazil,Brunei,Bulgaria,Burkina Faso,Burundi,Cabo Verde,Cambodia,Cameroon,Canada,Central African Republic,Chad,Chile,China,Colombia,Comoros,Congo,Costa Rica,Croatia,Cuba,Cyprus,Czech Republic,Denmark,Djibouti,Dominica,Dominican Republic,Ecuador,Egypt,El Salvador,Equatorial Guinea,Eritrea,Estonia,Eswatini,Ethiopia,Fiji,Finland,France,Gabon,Gambia,Georgia,Germany,Ghana,Greece,Grenada,Guatemala,Guinea,Guinea-Bissau,Guyana,Haiti,Honduras,Hungary,Iceland,India,Indonesia,Iran,Iraq,Ireland,Israel,Italy,Ivory Coast,Jamaica,Japan,Jordan,Kazakhstan,Kenya,Kiribati,Kuwait,Kyrgyzstan,Laos,Latvia,Lebanon,Lesotho,Liberia,Libya,Liechtenstein,Lithuania,Luxembourg,Madagascar,Malawi,Malaysia,Maldives,Mali,Malta,Marshall Islands,Mauritania,Mauritius,Mexico,Micronesia,Moldova,Monaco,Mongolia,Montenegro,Morocco,Mozambique,Myanmar,Namibia,Nauru,Nepal,Netherlands,New Zealand,Nicaragua,Niger,Nigeria,North Korea,North Macedonia,Norway,Oman,Pakistan,Palau,Palestine,Panama,Papua New Guinea,Paraguay,Peru,Philippines,Poland,Portugal,Qatar,Romania,Russia,Rwanda,Saint Kitts and Nevis,Saint Lucia,Saint Vincent and the Grenadines,Samoa,San Marino,Sao Tome and Principe,Saudi Arabia,Senegal,Serbia,Seychelles,Sierra Leone,Singapore,Slovakia,Slovenia,Solomon Islands,Somalia,South Africa,South Korea,South Sudan,Spain,Sri Lanka,Sudan,Suriname,Sweden,Switzerland,Syria,Taiwan,Tajikistan,Tanzania,Thailand,Timor-Leste,Togo,Tonga,Trinidad and Tobago,Tunisia,Turkey,Turkmenistan,Tuvalu,Uganda,Ukraine,United Arab Emirates,United Kingdom,United States,Uruguay,Uzbekistan,Vanuatu,Vatican City,Venezuela,Vietnam,Yemen,Zambia,Zimbabwe".split(",");

  /* Countries that have no province/state subdivision in the UI. */
  const NO_PROVINCE_COUNTRIES = new Set([
    "singapore","monaco","vatican city","san marino","liechtenstein","andorra",
    "malta","luxembourg","bahrain","nauru","tuvalu","marshall islands","palau",
    "kiribati","maldives","seychelles","mauritius","comoros","sao tome and principe",
    "antigua and barbuda","barbados","grenada","dominica","saint kitts and nevis",
    "saint lucia","saint vincent and the grenadines","trinidad and tobago","brunei",
    "timor-leste","djibouti"
  ]);

  // Country -> Region -> Province -> [Cities]  (Philippines built-in)
  const LOCATIONS = {
    "Philippines": {
      "Metro Manila": {
        "Capital District (1st District)": ["Manila"],
        "Eastern Manila District (2nd District)": ["Mandaluyong","Marikina","Pasig","Quezon City","San Juan"],
        "Northern Manila District (3rd District)": ["Caloocan","Malabon","Navotas","Valenzuela"],
        "Southern Manila District (4th District)": ["Las Piñas","Makati","Muntinlupa","Parañaque","Pasay","Pateros","Taguig"]
      },
      "Ilocos Region": { "Ilocos Norte": ["Laoag","Batac"], "Ilocos Sur": ["Vigan","Candon"], "La Union": ["San Fernando","Bauang"], "Pangasinan": ["Agno","Aguilar","Alcala","Anda","Asingan","Balungao","Bani","Basista","Bautista","Bayambang","Binalonan","Binmaley","Bolinao","Bugallon","Burgos","Calasiao","Dasol","Infanta","Labrador","Laoac","Lingayen","Mabini","Malasiqui","Manaoag","Mangaldan","Mangatarem","Mapandan","Natividad","Pozorrubio","Rosales","San Fabian","San Jacinto","San Manuel","San Nicolas","San Quintin","Santa Barbara","Santa Maria","Santo Tomas","Sison","Sual","Umingan","Urbiztondo","Villasis"] },
      "Cagayan Valley": { "Batanes": [], "Cagayan": ["Tuguegarao"], "Isabela": ["Ilagan","Cauayan","Santiago"], "Nueva Vizcaya": ["Bayombong"], "Quirino": [] },
      "Central Luzon": { "Aurora": [], "Bataan": ["Balanga"], "Bulacan": ["Malolos","Meycauayan","San Jose del Monte"], "Nueva Ecija": ["Cabanatuan","Gapan","Palayan","San Jose"], "Pampanga": ["Angeles","San Fernando","Mabalacat"], "Tarlac": ["Tarlac City"], "Zambales": ["Olongapo"] },
      "Calabarzon": { "Batangas": ["Batangas City","Lipa","Tanauan"], "Cavite": ["Bacoor","Cavite City","Dasmariñas","Imus","Naic","Tagaytay","Trece Martires","General Trias","Carmona"], "Laguna": ["Calamba","San Pablo","Santa Rosa","Biñan","Cabuyao","San Pedro"], "Quezon": ["Lucena","Tayabas"], "Rizal": ["Antipolo"] },
      "Mimaropa": { "Marinduque": [], "Occidental Mindoro": [], "Oriental Mindoro": ["Calapan"], "Palawan": ["Puerto Princesa"], "Romblon": [] },
      "Bicol Region": { "Albay": ["Legazpi","Ligao","Tabaco"], "Camarines Norte": [], "Camarines Sur": ["Naga","Iriga"], "Catanduanes": [], "Masbate": [], "Sorsogon": ["Sorsogon City"] },
      "Western Visayas": { "Aklan": [], "Antique": [], "Capiz": ["Roxas"], "Guimaras": [], "Iloilo": ["Iloilo City","Passi"], "Negros Occidental": ["Bacolod","Bago","Kabankalan"] },
      "Central Visayas": { "Bohol": ["Tagbilaran"], "Cebu": ["Cebu City","Lapu-Lapu","Mandaue","Talisay"], "Negros Oriental": ["Dumaguete"], "Siquijor": [] },
      "Eastern Visayas": { "Biliran": [], "Eastern Samar": [], "Leyte": ["Tacloban","Ormoc"], "Northern Samar": [], "Samar": [], "Southern Leyte": [] },
      "Zamboanga Peninsula": { "Zamboanga del Norte": ["Dipolog","Dapitan"], "Zamboanga del Sur": ["Pagadian"], "Zamboanga Sibugay": [] },
      "Northern Mindanao": { "Bukidnon": ["Malaybalay","Valencia"], "Camiguin": [], "Lanao del Norte": ["Iligan"], "Misamis Occidental": ["Oroquieta","Ozamiz"], "Misamis Oriental": ["Cagayan de Oro"] },
      "Davao Region": { "Davao de Oro": [], "Davao del Norte": ["Tagum"], "Davao del Sur": ["Davao City","Digos"], "Davao Occidental": [], "Davao Oriental": ["Mati"] },
      "Soccsksargen": { "Cotabato": ["Kidapawan"], "Sarangani": [], "South Cotabato": ["General Santos","Koronadal"], "Sultan Kudarat": [] },
      "Caraga": { "Agusan del Norte": ["Butuan"], "Agusan del Sur": [], "Dinagat Islands": [], "Surigao del Norte": ["Surigao City"], "Surigao del Sur": ["Tandag","Bislig"] },
      "Cordillera Administrative Region": { "Abra": [], "Apayao": [], "Benguet": ["Baguio"], "Ifugao": [], "Kalinga": [], "Mountain Province": [] },
      "BARMM": { "Basilan": [], "Lanao del Sur": ["Marawi"], "Maguindanao del Norte": [], "Maguindanao del Sur": [], "Sulu": [], "Tawi-Tawi": [] }
    }
  };

  /* ---------- ELEMENTS ---------- */
  const addBtn = document.getElementById("btnAddCountry");
  const tableBody = document.getElementById("countriesBody");
  const searchForm = document.getElementById("searchForm");
  const searchInput = document.getElementById("searchInput");

  const form = document.getElementById("countryForm");
  const formAction = document.getElementById("formAction");
  const formId = document.getElementById("formId");
  const submitLabel = document.getElementById("formSubmitLabel");

  const postalInput = document.getElementById("postal_code");
  const addressInput = document.getElementById("address");

  const modal = document.getElementById("countryModal");
  const deleteModal = document.getElementById("deleteModal");
  const modalTitle = document.getElementById("modalTitle");
  const modalSubtitle = document.getElementById("modalSubtitle");
  const modalIcon = document.getElementById("modalIcon");

  const toast = document.getElementById("toast");
  const toastMessage = document.getElementById("toastMessage");

  const regionStar = document.getElementById("regionStar");
  const provinceStar = document.getElementById("provinceStar");

  let deleteId = null;
  let toastTimer = null;

  /* ---------- TYPE-AHEAD DROPDOWNS ---------- */
  const LEVELS = ["country", "region", "province", "city"];
  const IDS = { country: "country_name", region: "region", province: "province", city: "city" };
  const LABELS = { country: "Country", region: "Region", province: "Province/State", city: "City" };
  const combos = {};
  LEVELS.forEach((l) => {
    combos[l] = {
      input: document.getElementById(IDS[l]),
      list: document.getElementById(l + "_list"),
      label: LABELS[l],
      items: [],
      active: -1
    };
  });
  const countryInput = combos.country.input;
  let original = { country: "", region: "", province: "", city: "" };

  function esc(s) {
    return String(s).replace(/&/g, "&amp;").replace(/"/g, "&quot;").replace(/</g, "&lt;").replace(/>/g, "&gt;");
  }

  /* ---------- WORLD DATA ---------- */
  const API = "https://countriesnow.space/api/v0.1";
  const remote = { states: {}, cities: {} };
  const pending = {};
  const failed = {};

  let OFFLINE = null;
  let offlinePromise = null;
  function loadOffline() {
    if (OFFLINE) return Promise.resolve(OFFLINE);
    if (!offlinePromise) {
      offlinePromise = fetch('../asset/data/locations-full.json')
        .then(r => r.ok ? r.json() : {})
        .then(j => { OFFLINE = j || {}; return OFFLINE; })
        .catch(() => (OFFLINE = {}));
    }
    return offlinePromise;
  }

  const val = (l) => combos[l].input.value.trim();
  const hasBuiltIn = (c) => Object.prototype.hasOwnProperty.call(LOCATIONS, c);
  const sortAZ = (arr) => arr.filter(Boolean).sort((a, b) => a.localeCompare(b));
  const hasNoProvinces = (c) => NO_PROVINCE_COUNTRIES.has((c || "").toLowerCase());

  async function postJSON(path, payload) {
    const res = await fetch(API + path, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload)
    });
    if (!res.ok) throw new Error("HTTP " + res.status);
    const text = await res.text();
    try {
      return JSON.parse(text);   // callers read .states / the city array from this
    } catch {
      console.error("Location lookup returned invalid JSON:", text);
      throw new Error("invalid JSON");   // falls back to locations-full.json
    }
  }

  function refreshOpenLists() {
    LEVELS.forEach((l) => { if (combos[l].list.classList.contains("open")) renderList(l); });
  }

  function loadStates(country) {
    const key = "s|" + country;
    if (!country || !COUNTRIES.includes(country) || hasBuiltIn(country) ||
        hasNoProvinces(country) ||
        remote.states[country] || pending[key] || failed[key]) return;
    pending[key] = true;

    postJSON("/countries/states", { country })
      .then(d => {
        const raw = (d && d.data && d.data.states) || (d && d.states) || [];
        const states = sortAZ(raw.map(x => x.name));
        if (states.length) remote.states[country] = states;
        else failed[key] = true;
      })
      .catch(async (err) => {
        const off = await loadOffline();
        const entry = off[country];
        if (entry) {
          remote.states[country] = sortAZ(Object.keys(entry));
        } else if (err.message && /^HTTP 4/.test(err.message)) {
          failed[key] = true; // permanent 4xx — no point retrying
        }
        // network / 5xx: leave uncached so a later focus retries
      })
      .finally(() => { delete pending[key]; refreshOpenLists(); });
  }

  function stripSuffix(n) {
    return n.replace(/\s+(Prefecture|Province|State|Region|Department|County|District|Governorate)$/i, "");
  }

  function loadCities(country, state) {
    const key = "c|" + country + "|" + state;
    if (!country || !state || !COUNTRIES.includes(country) || hasBuiltIn(country) ||
        remote.cities[country + "|" + state] || pending[key] || failed[key]) return;
    pending[key] = true;

    const attempt = (st) => postJSON("/countries/state/cities", { country, state: st });
    attempt(state)
      .catch(() => {
        const alt = stripSuffix(state);
        if (alt === state) throw new Error("no cities");
        return attempt(alt);
      })
      .then(d => {
        const cities = sortAZ(Array.isArray(d) ? d : (d && Array.isArray(d.data) ? d.data : []));
        if (cities.length) {
          remote.cities[country + "|" + state] = cities;
        } else {
          throw new Error("empty");
        }
      })
      .catch(async (err) => {
        const off = await loadOffline();
        const entry = off[country] && off[country][state];
        if (Array.isArray(entry)) {
          remote.cities[country + "|" + state] = sortAZ(entry);
        } else if (err.message && /^HTTP 4/.test(err.message)) {
          failed[key] = true;
        }
        // else: leave uncached to retry later
      })
      .finally(() => { delete pending[key]; refreshOpenLists(); });
  }

  function isLoading(level) {
    const c = val("country"), p = val("province");
    if (hasBuiltIn(c) || hasNoProvinces(c)) return false;
    if (level === "province") return !!pending["s|" + c];
    if (level === "city") return !!pending["c|" + c + "|" + p];
    return false;
  }

  function optionsFor(level) {
    const c = val("country"), r = val("region"), p = val("province");
    if (level === "country") return COUNTRIES;

    if (hasBuiltIn(c)) {
      const d = LOCATIONS[c];
      if (level === "region")   return Object.keys(d);
      if (level === "province") return d[r] ? Object.keys(d[r]) : [];
      if (level === "city")     return (d[r] && d[r][p]) ? d[r][p].filter(Boolean) : [];
      return [];
    }

    if (hasNoProvinces(c)) {
      // No subdivisions — user types city directly.
      if (level === "province") return [];
      if (level === "city")     return remote.cities[c + "|" + c] || [];
      return [];
    }

    if (level === "province") { loadStates(c); return remote.states[c] || []; }
    if (level === "city")     { loadCities(c, p); return remote.cities[c + "|" + p] || []; }
    return [];
  }

  function canonical(level, value) {
    const v = value.trim().toLowerCase();
    return optionsFor(level).find((o) => o.toLowerCase() === v) || null;
  }

  function suggest(level, term) {
    const all = optionsFor(level);
    const t = term.trim().toLowerCase();
    if (!t) return all;
    const starts = [], wordStarts = [];
    all.forEach((o) => {
      const low = o.toLowerCase();
      if (low.startsWith(t)) starts.push(o);
      else if (low.split(/[\s\-\/]+/).some((w) => w.startsWith(t))) wordStarts.push(o);
    });
    return starts.concat(wordStarts);
  }

  function highlight(level) {
    const c = combos[level];
    [...c.list.querySelectorAll("li[data-i]")].forEach((li, i) => {
      li.classList.toggle("active", i === c.active);
      if (i === c.active) li.scrollIntoView({ block: "nearest" });
    });
  }

  function closeList(level) {
    combos[level].list.classList.remove("open");
    combos[level].active = -1;
  }

  function renderList(level) {
    const c = combos[level];
    const term = c.input.value.trim();
    c.items = suggest(level, term);
    c.active = (term && c.items.length) ? 0 : -1;

    if (!c.items.length) {
      let msg;
      if (isLoading(level)) msg = "Loading…";
      else if (level === "country") msg = "No matching country";
      else if (level === "region" && !hasBuiltIn(val("country"))) msg = "Optional for this country — leave blank or type it";
      else if (level === "province" && hasNoProvinces(val("country"))) msg = "Not used for this country — optional";
      else if (!optionsFor(level).length) msg = "No list available — type it manually";
      else msg = "No match — you can type it manually";
      c.list.innerHTML = '<li class="combo-empty">' + msg + "</li>";
    } else {
      c.list.innerHTML = c.items.map((o, i) => '<li data-i="' + i + '">' + esc(o) + "</li>").join("");
    }
    c.list.classList.add("open");
    highlight(level);
  }

  function clearChildren(level) {
    LEVELS.slice(LEVELS.indexOf(level) + 1).forEach((l) => {
      if (combos[l].input.value !== "") {
        combos[l].input.value = "";
      }
      closeList(l);
    });
  }

  function choose(level, value) {
    const c = combos[level];
    const changed = c.input.value !== value;
    c.input.value = value;
    closeList(level);
    if (changed) clearChildren(level);
    afterChange(level);
  }

  LEVELS.forEach((level) => {
    const c = combos[level];

    c.input.addEventListener("focus", () => renderList(level));

    c.input.addEventListener("input", () => {
      // Only clear children when the parent value actually changes meaningfully
      if (level !== "city") clearChildren(level);
      renderList(level);
      afterChange(level);
    });

    c.input.addEventListener("keydown", (e) => {
      const open = c.list.classList.contains("open");
      if (e.key === "ArrowDown") {
        e.preventDefault();
        if (!open) { renderList(level); return; }
        if (c.items.length) { c.active = (c.active + 1) % c.items.length; highlight(level); }
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        if (open && c.items.length) { c.active = (c.active - 1 + c.items.length) % c.items.length; highlight(level); }
      } else if (e.key === "Enter") {
        if (open && c.active >= 0 && c.items[c.active]) {
          e.preventDefault();
          choose(level, c.items[c.active]);
        }
      } else if (e.key === "Escape") {
        if (open) { e.stopPropagation(); closeList(level); }
      } else if (e.key === "Tab") {
        closeList(level);
      }
    });

    c.input.addEventListener("blur", () => {
      closeList(level);
      const canon = canonical(level, c.input.value);
      if (canon) c.input.value = canon;
      afterChange(level);
    });

    c.list.addEventListener("mousedown", (e) => {
      e.preventDefault();
      const li = e.target.closest("li[data-i]");
      if (li) choose(level, c.items[Number(li.dataset.i)]);
    });
  });

  function setLocation(country, region, province, city) {
    combos.country.input.value = country || "";
    combos.region.input.value = region || "";
    combos.province.input.value = province || "";
    combos.city.input.value = city || "";
    original = { country: country || "", region: region || "", province: province || "", city: city || "" };
    LEVELS.forEach(closeList);
    loadStates(val("country"));
    loadCities(val("country"), val("province"));
    updateRequiredStars();
  }

  /* ---------- COMPLETE ADDRESS GENERATOR ---------- */
  const streetInput = document.getElementById("street_part");
  const regenBtn = document.getElementById("btnRegen");
  let addrManual = false;

  function updateRequiredStars() {
    const c = val("country");
    // Region required only for built-in (PH) list, optional elsewhere
    regionStar.style.display = (!c || hasBuiltIn(c)) ? "" : "none";
    // Province required unless the country has no provinces
    provinceStar.style.display = (!c || hasNoProvinces(c)) ? "none" : "";
  }

  function buildAddress() {
    const parts = [streetInput.value.trim(), val("city"), val("province"), val("region"), postalInput.value.trim(), val("country")];
    const seen = new Set();
    return parts.filter((p) => {
      if (!p) return false;
      const k = p.toLowerCase();
      if (seen.has(k)) return false;
      seen.add(k);
      return true;
    }).join(", ");
  }

  function autoAddress() {
    if (!addrManual) addressInput.value = buildAddress();
  }

  function afterChange(level) {
    if (level === "country") loadStates(val("country"));
    if (level === "province") loadCities(val("country"), val("province"));
    updateRequiredStars();
    autoAddress();
  }

  streetInput.addEventListener("input", autoAddress);
  postalInput.addEventListener("input", autoAddress);
  addressInput.addEventListener("input", () => { addrManual = addressInput.value.trim() !== ""; });
  regenBtn.addEventListener("click", () => {
    addrManual = false;
    autoAddress();
    showToast("Address generated.");
  });

  /* ---------- UI HELPERS ---------- */
  function showToast(message, type = "success") {
    toastMessage.textContent = message;
    toast.classList.remove("toast--success", "toast--error");
    toast.classList.add(type === "error" ? "toast--error" : "toast--success");
    toast.querySelector("i").className = type === "error" ? "fa-solid fa-circle-exclamation" : "fa-solid fa-circle-check";
    toast.classList.add("toast--show");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove("toast--show"), 3200);
  }

  const openModal = () => modal.classList.add("open");
  const closeModal = () => modal.classList.remove("open");
  const openDeleteModal = () => deleteModal.classList.add("open");
  const closeDeleteModal = () => deleteModal.classList.remove("open");

  function resetForm() {
    form.reset();
    formId.value = "";
    formAction.value = "add";
    addrManual = false;
    setLocation("", "", "", "");
  }

  /* ---------- EVENTS ---------- */
  addBtn.addEventListener("click", () => {
    resetForm();
    modalTitle.textContent = "Add Country / Address";
    modalSubtitle.textContent = "Create a new country record";
    modalIcon.className = "fa-solid fa-earth-americas";
    submitLabel.textContent = "Save";
    openModal();
    countryInput.focus();
  });

  tableBody.addEventListener("click", (e) => {
    const editBtn = e.target.closest(".edit-btn");
    const deleteBtn = e.target.closest(".delete-btn");
    const statusBtn = e.target.closest(".status-toggle");

    if (editBtn) {
      resetForm();
      formAction.value = "edit";
      formId.value = editBtn.dataset.id;

      setLocation(
        editBtn.dataset.country || "",
        editBtn.dataset.region || "",
        editBtn.dataset.province || "",
        editBtn.dataset.city || ""
      );
      postalInput.value = editBtn.dataset.postal || "";
      addressInput.value = editBtn.dataset.address || "";
      addrManual = addressInput.value.trim() !== "";

      modalTitle.textContent = "Edit Country / Address";
      modalSubtitle.textContent = "Update existing record";
      modalIcon.className = "fa-solid fa-pen";
      submitLabel.textContent = "Update";
      openModal();
      return;
    }

    if (deleteBtn) {
      deleteId = deleteBtn.dataset.id;
      openDeleteModal();
      return;
    }

    if (statusBtn) {
      statusBtn.disabled = true;
      const body = new URLSearchParams({ action: "toggle_status", id: statusBtn.dataset.id, csrf_token: csrfToken });
      fetch(endpoint, { method: "POST", body }).then(res => res.json()).then(data => {
        if (data.ok) {
          statusBtn.textContent = data.status;
          statusBtn.classList.toggle("status-active", data.status === "Active");
          statusBtn.classList.toggle("status-inactive", data.status !== "Active");
          statusBtn.title = data.status === "Active" ? "Click to deactivate" : "Click to activate";
        }
        statusBtn.disabled = false;
      }).catch(() => {
        statusBtn.disabled = false;
        showToast("Network error.", "error");
      });
    }
  });

  form.addEventListener("submit", async (e) => {
    e.preventDefault();

    for (const lvl of LEVELS) {
      const c = combos[lvl];
      const v = c.input.value.trim();
      if (!v) {
        const noProv = lvl === "province" && hasNoProvinces(val("country"));
        if (lvl === "city"
            || (lvl === "region" && !hasBuiltIn(val("country")))
            || noProv) continue;
        showToast(c.label + " is required.", "error");
        c.input.focus();
        return;
      }
      const canon = canonical(lvl, v);
      if (canon) {
        c.input.value = canon;
      } else if (optionsFor(lvl).length && v !== original[lvl]) {
        showToast("Please choose a valid " + c.label + " from the list.", "error");
        c.input.focus();
        return;
      }
    }

    const submitBtn = document.getElementById("formSubmit");
    submitBtn.disabled = true;

    try {
      const body = new URLSearchParams(new FormData(form));
      const res = await fetch(endpoint, { method: "POST", body });
      const data = await res.json();

      if (!data.ok) {
        showToast(data.error || "Something went wrong.", "error");
        return;
      }
      showToast("Saved successfully!");
      setTimeout(() => location.reload(), 700);
        } catch (err) {
      console.error("Fetch Error Details:", err); // <--- ADD THIS
      showToast("Network error: " + err.message, "error");
    } finally {
      submitBtn.disabled = false;
    }
  });

  document.getElementById("deleteConfirm").addEventListener("click", async () => {
    if (!deleteId) return;
    const confirmBtn = document.getElementById("deleteConfirm");
    confirmBtn.disabled = true;

    try {
      const body = new URLSearchParams({ action: "delete", id: deleteId, csrf_token: csrfToken });
      const res = await fetch(endpoint, { method: "POST", body });
      const data = await res.json();

      if (data.ok) {
        closeDeleteModal();
        showToast("Record deleted.");
        setTimeout(() => location.reload(), 700);
      } else {
        showToast(data.error || "Could not delete.", "error");
      }
    } catch (err) {
      showToast("Network error.", "error");
    } finally {
      confirmBtn.disabled = false;
      deleteId = null;
    }
  });

  document.getElementById("modalClose").onclick = closeModal;
  document.getElementById("modalCancel").onclick = closeModal;
  document.getElementById("deleteModalClose").onclick = closeDeleteModal;
  document.getElementById("deleteCancel").onclick = closeDeleteModal;

  /* ---------- SERVER-SIDE SEARCH (debounced GET) ---------- */
  let searchTimer = null;
  searchInput.addEventListener("input", () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      searchForm.submit();
    }, 450);
  });
});
