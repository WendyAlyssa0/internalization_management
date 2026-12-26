/* Script for admin/admin_partners.php */
document.addEventListener('DOMContentLoaded', () => {
    const CSRF = window.PARTNERS_DATA.CSRF;
    const ADDRESSES = window.PARTNERS_DATA.ADDRESSES;
    const INSTITUTIONS = window.PARTNERS_DATA.INSTITUTIONS;
    const OTHER_INST = '__other';
    const norm = s => (s || '').trim().toLowerCase();
    const uniq = a => [...new Set(a.filter(Boolean))].sort((x, y) => x.localeCompare(y));
    const SAFE_PATH = /^[A-Za-z0-9_./-]+$/;
    const PARTNERSHIP_LABELS = window.PARTNERS_DATA.PARTNERSHIP_LABELS;

    // Modal helpers
    const openModal = (id) => document.getElementById(id).classList.add('open');
    const closeModal = (id) => document.getElementById(id).classList.remove('open');
    document.querySelectorAll('[data-close]').forEach(btn => btn.addEventListener('click', () => closeModal(btn.dataset.close)));
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', function (e) { if (e.target === this) closeModal(this.id); });
    });

    /* Suggested institutions per country (cached for the visit) */
    const suggestionCache = {};
    function loadSuggestions(countryName) {
        const key = norm(countryName);
        if (!suggestionCache[key]) {
            const fd = new FormData();
            fd.append('action', 'institutions');
            fd.append('csrf_token', CSRF);
            fd.append('country', countryName);
            suggestionCache[key] = fetch('', { method: 'POST', body: fd })
                .then(r => r.json())
                .then(d => (d && d.success && Array.isArray(d.institutions)) ? d.institutions : [])
                .catch(() => { delete suggestionCache[key]; return []; });
        }
        return suggestionCache[key];
    }

    /* Region -> Province -> City -> Full address cascade, driven by the typed country.
       A level with no values for that country is skipped. */
    function initCascade(form) {
        const country  = form.querySelector('.country-input');
        const region   = form.querySelector('.addr-region');
        const province = form.querySelector('.addr-province');
        const city     = form.querySelector('.addr-city');
        const street   = form.querySelector('.addr-street');

        function setOptions(select, values, placeholder, keep) {
            select.replaceChildren(new Option(placeholder, ''));
            values.forEach(v => select.add(new Option(v, v)));
            select.disabled = values.length === 0;
            select.value = values.includes(keep) ? keep : '';
        }

        function update(preset) {
            const p = preset || {};
            const pick = (key, sel) => (p[key] !== undefined ? p[key] : sel.value);
            const all = ADDRESSES.filter(a => norm(a.country_name) === norm(country.value));

            const regions = uniq(all.map(r => r.region));
            setOptions(region, regions, regions.length ? 'Select region' : 'N/A', pick('region', region));
            let rows = regions.length ? all.filter(r => r.region === region.value) : all;

            const provinces = uniq(rows.map(r => r.province));
            setOptions(province, provinces, provinces.length ? 'Select province' : 'N/A', pick('province', province));
            rows = provinces.length ? rows.filter(r => r.province === province.value) : rows;

            const cities = uniq(rows.map(r => r.city));
            setOptions(city, cities, cities.length ? 'Select city' : 'N/A', pick('city', city));
            rows = cities.length ? rows.filter(r => r.city === city.value) : rows;

            const keepId = p.id !== undefined ? String(p.id) : street.value;
            street.replaceChildren(new Option(all.length ? 'Select full address' : 'No saved addresses for this country', ''));
            rows.forEach(r => street.add(new Option(
                [r.street_address, r.postal_code].filter(Boolean).join(', ') || '(no street recorded)', r.id)));
            street.disabled = rows.length === 0;
            street.required = all.length > 0;
            if ([...street.options].some(o => o.value === keepId)) street.value = keepId;
        }

        /* ---- Institution dropdown: every institution of the selected country ---- */
        const instSel   = form.querySelector('.inst-select');
        const instOther = form.querySelector('.inst-other');

        function showOther(on) {
            instOther.hidden = !on;
            instOther.required = on;
            if (on) instOther.focus();
        }

        let instToken = 0;
        function fillInstitutions(keepName) {
            const c = norm(country.value);
            const token = ++instToken;
            const keep = (keepName || '').trim();

            /* Saved institutions (addresses + partners already registered) */
            const byName = new Map();
            INSTITUTIONS.filter(i => norm(i.country) === c).forEach(i => {
                const k = norm(i.name);
                if (!byName.has(k) || (!byName.get(k).address_id && i.address_id)) byName.set(k, i);
            });
            const saved = [...byName.values()].sort((a, b) => a.name.localeCompare(b.name));

            function render(suggested, loading) {
                const current = instSel.value && instSel.value !== OTHER_INST ? instSel.value : '';
                instSel.replaceChildren(new Option(!c ? 'Select country first' : 'Select institution', ''));
                if (saved.length) {
                    const g = document.createElement('optgroup'); g.label = 'Saved institutions';
                    saved.forEach(i => { const o = new Option(i.name, i.name); o.dataset.addressId = i.address_id || ''; g.append(o); });
                    instSel.add(g);
                }
                const savedKeys = new Set(saved.map(i => norm(i.name)));
                const extra = (suggested || []).filter(i => !savedKeys.has(norm(i.name)));
                if (extra.length) {
                    const g = document.createElement('optgroup'); g.label = 'Suggested institutions in ' + country.value;
                    extra.forEach(i => { const o = new Option(i.name + (i.region ? ' (' + i.region + ')' : ''), i.name); o.dataset.web = i.web || ''; g.append(o); });
                    instSel.add(g);
                }
                if (loading) { const o = new Option('Loading suggestions…', ''); o.disabled = true; instSel.add(o); }
                if (c) instSel.add(new Option('+ Other (not in the list)…', OTHER_INST));
                instSel.disabled = !c;

                const want = keep || current;
                const match = want ? [...instSel.options].find(o => o.value && o.value !== OTHER_INST && norm(o.value) === norm(want)) : null;
                if (match) { instSel.value = match.value; instOther.value = match.value; showOther(false); }
                else if (keep && !loading) { instSel.value = OTHER_INST; instOther.value = keep; showOther(true); }
                else if (!want) { instSel.value = ''; instOther.value = ''; showOther(false); }
            }

            render([], !!c);
            if (!c) return;
            loadSuggestions(country.value).then(list => { if (token === instToken) render(list, false); });
        }

        instSel.addEventListener('change', () => {
            if (instSel.value === OTHER_INST) { instOther.value = ''; showOther(true); return; }
            instOther.value = instSel.value;
            showOther(false);
            const picked = instSel.selectedOptions[0];
            const web = form.querySelector('input[name="website_url"]');
            if (picked && picked.dataset.web && web && !web.value.trim()) web.value = picked.dataset.web;
            /* a saved address for this institution fills in Region / Province / City / Full address */
            const addrId = instSel.selectedOptions[0] && instSel.selectedOptions[0].dataset.addressId;
            const row = addrId ? ADDRESSES.find(a => String(a.id) === String(addrId)) : null;
            if (row) update({ region: row.region || '', province: row.province || '', city: row.city || '', id: row.id });
        });

        country.addEventListener('change', () => {
            update({ region: '', province: '', city: '', id: '' });
            fillInstitutions('');
        });
        [region, province, city].forEach(s => s.addEventListener('change', () => update()));
        form.updateAddress = update;
        form.fillInstitutions = fillInstitutions;
        update();
        fillInstitutions('');
    }
    document.querySelectorAll('#addForm, #editForm').forEach(initCascade);

    /* ---- Logo upload: preview + client-side check (server re-checks) ---- */
    const LOGO_MAX = window.PARTNERS_DATA.LOGO_MAX;
    const LOGO_TYPES = window.PARTNERS_DATA.LOGO_TYPES;
    const fileUrl = path => 'admin_open_file.php?path=' + encodeURIComponent(String(path).replace(/^\/+/, ''));

    /* One state per form: a newly picked file, else the saved logo (unless removed), else empty. */
    const logoUI = {};
    ['add', 'edit'].forEach(prefix => {
        const input = document.getElementById(prefix + 'Logo');
        if (!input) return;
        const ui = logoUI[prefix] = {
            input,
            drop:    document.getElementById(prefix + 'LogoPreview'),
            title:   document.getElementById(prefix + 'LogoTitle'),
            btnText: document.getElementById(prefix + 'LogoBtnText'),
            remove:  document.getElementById(prefix + 'LogoRemove'),
            removed: document.getElementById(prefix + 'RemoveLogo'),
            current: '', objectUrl: '',
        };

        ui.render = () => {
            const file = input.files && input.files[0];
            if (ui.objectUrl) { URL.revokeObjectURL(ui.objectUrl); ui.objectUrl = ''; }
            let src = '', title = 'No logo yet';
            if (file) { src = ui.objectUrl = URL.createObjectURL(file); title = file.name; }
            else if (ui.current && ui.removed.value !== '1') { src = ui.current; title = 'Current logo'; }
            else if (ui.current) { title = 'Logo will be removed when you save'; }

            ui.drop.replaceChildren();
            ui.drop.classList.toggle('has-img', !!src);
            if (src) {
                const img = document.createElement('img');
                img.src = src; img.alt = 'Logo preview';
                ui.drop.append(img);
            } else {
                const i = document.createElement('i');
                i.className = 'fa fa-cloud-arrow-up';
                ui.drop.append(i);
            }
            ui.title.textContent = title;
            ui.btnText.textContent = src ? 'Change logo' : 'Upload logo';
            ui.remove.hidden = !src;
        };

        ui.reset = (currentUrl) => {
            input.value = '';
            ui.current = currentUrl || '';
            ui.removed.value = '0';
            ui.render();
        };

        const accept = (file) => {
            if (!LOGO_TYPES.includes(file.type)) { AdminWin.error('The logo must be a PNG, JPG or WEBP image.'); return false; }
            if (file.size > LOGO_MAX) { AdminWin.error('The logo must be no larger than ' + (LOGO_MAX / 1048576) + ' MB.'); return false; }
            return true;
        };

        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            if (file && !accept(file)) input.value = '';
            if (input.files && input.files[0]) ui.removed.value = '0'; // a new file replaces, not removes
            ui.render();
        });

        ui.remove.addEventListener('click', () => {
            if (input.files && input.files[0]) input.value = '';   // drop the picked file first
            else if (ui.current) ui.removed.value = '1';           // then the saved one
            ui.render();
        });

        // click or drop an image on the preview box
        ui.drop.addEventListener('click', () => input.click());
        ['dragenter', 'dragover'].forEach(ev => ui.drop.addEventListener(ev, e => { e.preventDefault(); ui.drop.classList.add('dragover'); }));
        ['dragleave', 'drop'].forEach(ev => ui.drop.addEventListener(ev, () => ui.drop.classList.remove('dragover')));
        ui.drop.addEventListener('drop', e => {
            e.preventDefault();
            const file = e.dataTransfer.files && e.dataTransfer.files[0];
            if (!file || !accept(file)) return;
            const dt = new DataTransfer();
            dt.items.add(file);
            input.files = dt.files;
            ui.removed.value = '0';
            ui.render();
        });

        ui.render();
    });

    /* ---- Nature of partnership: read the uploaded MOA / MOU and tick what it covers ---- */
    const PDFJS_SRC = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js';
    const JSZIP_SRC = 'https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js';
    const scriptCache = {};
    const loadScript = src => scriptCache[src] || (scriptCache[src] = new Promise((ok, fail) => {
        const s = document.createElement('script');
        s.src = src; s.onload = ok; s.onerror = () => { delete scriptCache[src]; fail(new Error('load ' + src)); };
        document.head.append(s);
    }));

    async function moaText(file) {
        const name = file.name.toLowerCase();
        if (file.type === 'application/pdf' || name.endsWith('.pdf')) {
            await loadScript(PDFJS_SRC);
            pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS_SRC.replace('pdf.min.js', 'pdf.worker.min.js');
            const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
            let text = '';
            for (let i = 1; i <= Math.min(pdf.numPages, 40); i++) {
                const content = await (await pdf.getPage(i)).getTextContent();
                text += content.items.map(it => it.str).join(' ') + '\n';
            }
            return text;
        }
        if (name.endsWith('.docx')) {
            await loadScript(JSZIP_SRC);
            const zip = await JSZip.loadAsync(await file.arrayBuffer());
            const entry = zip.file('word/document.xml');
            if (!entry) return '';
            const xml = await entry.async('string');
            const doc = new DOMParser().parseFromString(xml.replace(/<\/w:p>/g, '</w:p>\n'), 'application/xml');
            return doc.documentElement.textContent || '';
        }
        return null; // old .doc files cannot be read in the browser
    }

    /* keyword rules for each nature of partnership (values match the checkboxes) */
    const NATURE_RULES = {
        'trainings':      /\btrainings?\b|\bworkshops?\b|\bseminars?\b|capacity[\s-]building/i,
        'conferences':    /\bconferences?\b|\bsymposi(?:um|a)\b|\bforums?\b|\bcongress(?:es)?\b|\bcolloqui(?:um|a)\b/i,
        'research':       /\bresearch\b|\bjoint\s+(?:stud(?:y|ies)|publications?|projects?)\b|\bco-?authorship\b/i,
        'staff exchange': /\b(?:staff|faculty|personnel|academic|employee)s?\s+(?:exchange|mobility)\b|\bexchange\s+of\s+(?:staff|faculty|personnel|academics?)\b|\bvisiting\s+(?:professors?|scholars?|faculty|lecturers?)\b/i,
        'student exchange':    /\bstudents?\s+(?:exchange|mobility|placements?|immersions?)\b|\bexchange\s+of\s+students\b|\binternships?\b|\bOJT\b|\bon[\s-]the[\s-]job\s+training\b|\bpracticum\b/i,
        'academic programs':   /\b(?:joint|dual|double)\s+degrees?\b|\bcurricul(?:um|a)\s+development\b|\bcredit\s+transfers?\b|\bacademic\s+programs?\b|\b(?:twinning|articulation|collaborative\s+degree)\s+programs?\b|\b2\s*\+\s*2\b/i,
        'community extension': /\bcommunity\s+(?:extension|service|engagement|development|outreach)\b|\bextension\s+(?:services?|programs?|projects?|activities|work)\b|\boutreach\b|\bcultural\s+exchange\b/i,
    };

    function detectAgreement(text) {
        const moa = text.search(/memorandum\s+of\s+agreement|\bMOA\b/i);
        const mou = text.search(/memorandum\s+of\s+understanding|\bMOU\b/i);
        if (moa < 0 && mou < 0) return null;
        return (mou < 0 || (moa >= 0 && moa < mou)) ? 'moa' : 'mou'; // the one named first is the document's own title
    }

    const moaTokens = {};
    function resetMoaDetect(prefix) {
        const el = document.getElementById(prefix + 'MoaDetect');
        if (!el) return;
        moaTokens[prefix] = (moaTokens[prefix] || 0) + 1;
        el.className = 'moa-detect';
        el.textContent = 'Ticked automatically from the MOA / MOU you upload. You can still adjust it.';
    }

    ['add', 'edit'].forEach(prefix => {
        const input = document.getElementById(prefix + 'Moa');
        const status = document.getElementById(prefix + 'MoaDetect');
        if (!input || !status) return;
        const say = (msg, cls) => { status.className = 'moa-detect' + (cls ? ' ' + cls : ''); status.textContent = msg; };

        input.addEventListener('change', async () => {
            const file = input.files && input.files[0];
            const token = moaTokens[prefix] = (moaTokens[prefix] || 0) + 1;
            if (!file) { resetMoaDetect(prefix); return; }
            say('Reading the MOA / MOU…');
            let text;
            try { text = await moaText(file); }
            catch (err) { if (token === moaTokens[prefix]) say('Could not read this file. Please tick the nature of partnership yourself.', 'warn'); return; }
            if (token !== moaTokens[prefix]) return; // a newer file was picked meanwhile
            if (text === null) { say('Old .doc files cannot be read automatically. Save it as PDF or DOCX, or tick the boxes yourself.', 'warn'); return; }
            if (!text.trim()) { say('No text found in this file (it may be a scanned image). Please tick the nature of partnership yourself.', 'warn'); return; }

            const found = Object.keys(NATURE_RULES).filter(k => NATURE_RULES[k].test(text));
            const boxes = document.querySelectorAll('#' + prefix + 'CollaborationAreas input[name="collaboration_areas[]"]');
            if (found.length) boxes.forEach(cb => { cb.checked = found.includes(cb.value); });

            // agreement type: pick the matching option if the list has one
            let agreementNote = '';
            const kind = detectAgreement(text);
            const sel = document.getElementById(prefix + 'Agreement');
            if (kind && sel) {
                const words = kind === 'moa' ? /agreement|\bmoa\b/i : /understanding|\bmou\b/i;
                const opt = [...sel.options].find(o => o.value && words.test(o.value));
                if (opt) { sel.value = opt.value; agreementNote = ' Agreement type set to ' + opt.value + '.'; }
            }

            const labels = [...boxes].filter(cb => cb.checked).map(cb => cb.parentNode.textContent.trim());
            if (found.length) say('From the MOA / MOU: ' + labels.join(', ') + '.' + agreementNote + ' You can still adjust it.', 'ok');
            else say('No nature of partnership was found in the MOA / MOU. Please tick it yourself.' + agreementNote, 'warn');
        });
    });

    document.getElementById('btnAddPartner').addEventListener('click', () => {
        const f = document.getElementById('addForm');
        f.reset();
        f.updateAddress({ region: '', province: '', city: '', id: '' });
        f.fillInstitutions('');
        if (logoUI.add) logoUI.add.reset('');
        resetMoaDetect('add');
        openModal('addModal');
    });

    // AJAX submit (Save / Update / Save & Add Program)
    const handleFormSubmit = (e) => {
        e.preventDefault();
        const form = e.target;
        const nextPage = e.submitter && e.submitter.dataset.next;
        const formData = new FormData(form);
        const buttons = form.querySelectorAll('[type="submit"]');
        const saved = Array.from(buttons, b => b.innerHTML);
        buttons.forEach(b => b.disabled = true);
        if (e.submitter) e.submitter.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';
        const restore = () => buttons.forEach((b, i) => { b.disabled = false; b.innerHTML = saved[i]; });

        fetch('', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (nextPage === 'programs') {
                        window.location.href = 'admin_dashboard.php?page=programs&partner_id=' + encodeURIComponent(data.id);
                    } else {
                        AdminWin.say('success', data.message || 'The partner is saved.');
                        location.reload();
                    }
                } else {
                    AdminWin.error(data.message || 'Error saving partner.');
                    restore();
                }
            })
            .catch(() => { AdminWin.error('Server error. The response was not valid JSON — check the server log.'); restore(); });
    };
    document.getElementById('addForm').addEventListener('submit', handleFormSubmit);
    document.getElementById('editForm').addEventListener('submit', handleFormSubmit);

    // Table actions
    document.getElementById('tableBody').addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-act]');
        if (!btn) return;
        const tr = btn.closest('tr');
        const act = btn.dataset.act;
        let data = {};
        try { data = JSON.parse(tr.dataset.partner || '{}'); } catch (error) { return; }

        if (act === 'view') {
            const set = (id, v) => { document.getElementById(id).textContent = v; };
            set('viewInstitution', data.institution_name);
            const logoWrap = document.getElementById('viewLogoWrap');
            if (data.logo_path && SAFE_PATH.test(data.logo_path)) {
                document.getElementById('viewLogo').src = fileUrl(data.logo_path);
                logoWrap.style.display = '';
            } else {
                document.getElementById('viewLogo').removeAttribute('src');
                logoWrap.style.display = 'none';
            }
            set('viewCountry', data.country_name || 'N/A');
            set('viewAddress', [data.region, data.province, data.city, data.street_address, data.postal_code].filter(Boolean).join(', ')
                || (/^Address:/.test(data.notes || '') ? 'See Notes' : 'N/A'));
            const web = document.getElementById('viewWebsite');
            web.replaceChildren();
            if (data.website_url && /^https?:\/\//i.test(data.website_url)) {
                const a = document.createElement('a');
                a.href = data.website_url; a.target = '_blank'; a.rel = 'noopener noreferrer';
                a.textContent = data.website_url;
                web.append(a);
            } else web.textContent = 'N/A';
            set('viewTagline', data.tagline || 'N/A');
            set('viewAgreement', data.agreement_name || 'N/A');
            set('viewStatus', data.status || 'N/A');
            set('viewExpiry', data.expiry_date || 'N/A');
            set('viewContactName', [data.contact_first_name,
                data.contact_middle_name ? data.contact_middle_name.toUpperCase() + '.' : '',
                data.contact_last_name].filter(Boolean).join(' ') || 'N/A');
            set('viewContactEmail', data.contact_email || 'N/A');
            set('viewNotes', data.notes || 'No notes provided.');
            set('viewBackground', data.background || 'N/A');
            set('viewOfferings', data.offerings || 'N/A');
            let areas = [], photos = [];
            try { areas = JSON.parse(data.collaboration_areas || '[]'); } catch (error) {}
            try { photos = JSON.parse(data.profile_photos || '[]'); } catch (error) {}
            set('viewCollaboration', areas.length ? areas.map(a => PARTNERSHIP_LABELS[a] || a).join(', ') : 'N/A');
            const fileContainer = document.getElementById('viewPartnerFiles');
            fileContainer.replaceChildren();
            [['Logo', data.logo_path], ['Brochure', data.brochure_path], ['MOA / MOU', data.moa_path],
             ...photos.map((path, i) => ['Photo ' + (i + 1), path])].forEach(([label, path]) => {
                if (!path || !SAFE_PATH.test(path)) return;
                const link = document.createElement('a');
                link.href = 'admin_open_file.php?path=' + encodeURIComponent(path.replace(/^\/+/, ''));
                link.target = '_blank';
                link.rel = 'noopener';
                link.textContent = label;
                fileContainer.append(link, document.createElement('br'));
            });
            openModal('viewModal');
        }

        if (act === 'edit') {
            const form = document.getElementById('editForm');
            const val = (id, v) => { document.getElementById(id).value = v || ''; };
            val('editId', data.id);
            const countrySel = document.getElementById('editCountry');
            const savedCountry = (data.country_name || '').trim();
            const match = [...countrySel.options].find(o => o.value && norm(o.value) === norm(savedCountry));
            if (match) countrySel.value = match.value;
            else if (savedCountry) { countrySel.add(new Option(savedCountry, savedCountry)); countrySel.value = savedCountry; }
            else countrySel.value = '';
            const row = ADDRESSES.find(a => String(a.id) === String(data.address_record_id));
            form.updateAddress(row
                ? { region: row.region || '', province: row.province || '', city: row.city || '', id: row.id }
                : { region: '', province: '', city: '', id: '' });
            form.fillInstitutions(data.institution_name || '');
            val('editTagline', data.tagline);
            if (document.getElementById('editWebsite')) val('editWebsite', data.website_url);
            if (logoUI.edit) {
                logoUI.edit.reset(data.logo_path && SAFE_PATH.test(data.logo_path) ? fileUrl(data.logo_path) : '');
            }
            val('editBackground', data.background);
            val('editOfferings', data.offerings);
            val('editAgreement', data.agreement_name);
            val('editStatus', data.status || 'Active');
            val('editContactFirst', data.contact_first_name);
            val('editContactMi', data.contact_middle_name);
            val('editContactLast', data.contact_last_name);
            val('editEmail', data.contact_email);
            val('editExpiry', data.expiry_date);
            val('editNotes', data.notes);
            let selectedAreas = [], photos = [];
            try { selectedAreas = JSON.parse(data.collaboration_areas || '[]'); } catch (error) {}
            try { photos = JSON.parse(data.profile_photos || '[]'); } catch (error) {}
            document.querySelectorAll('#editCollaborationAreas input[name="collaboration_areas[]"]').forEach(input => {
                input.checked = selectedAreas.includes(input.value);
            });

            // existing photos with a "remove" tick box
            const box = document.getElementById('editExistingPhotos');
            box.replaceChildren();
            const valid = photos.filter(p => SAFE_PATH.test(p));
            if (valid.length) {
                const title = document.createElement('small');
                title.textContent = 'Current photos (tick to remove)';
                box.append(title, document.createElement('br'));
                valid.forEach((path, i) => {
                    const label = document.createElement('label');
                    label.style.marginRight = '12px';
                    const cb = document.createElement('input');
                    cb.type = 'checkbox'; cb.name = 'remove_photos[]'; cb.value = path;
                    const a = document.createElement('a');
                    a.href = 'admin_open_file.php?path=' + encodeURIComponent(path.replace(/^\/+/, '')); a.target = '_blank'; a.rel = 'noopener';
                    a.textContent = ' Photo ' + (i + 1);
                    label.append(cb, a);
                    box.append(label);
                });
            }
            resetMoaDetect('edit');
            openModal('editModal');
        }

        if (act === 'deactivate' || act === 'activate') {
            const name = data.institution_name || 'this partner';
            const question = act === 'deactivate'
                ? `Hide ${name} from the website? The record stays here. You can show it again at any time.`
                : `Show ${name} on the website?`;
            if (!await AdminWin.ask(question, { danger: false, icon: act === 'deactivate' ? 'fa-eye-slash' : 'fa-eye', yes: act === 'deactivate' ? 'Yes, hide it' : 'Yes, show it' })) return;
            const formData = new FormData();
            formData.append('action', act);
            formData.append('id', tr.dataset.id);
            formData.append('csrf_token', CSRF);
            btn.disabled = true;
            fetch('', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(res => {
                    if (res.success) { AdminWin.say('success', name + (act === 'deactivate' ? ' is hidden from the website now.' : ' shows on the website now.'), act === 'deactivate' ? 'Hidden' : 'On the website'); location.reload(); }
                    else { AdminWin.error(res.message || 'Unable to update partner status.'); btn.disabled = false; }
                })
                .catch(() => { AdminWin.error('Server error.'); btn.disabled = false; });
        }
    });
});
