/* Script for admin/site_content.php */
(function () {
    const form = document.getElementById('scForm'), anchor = document.getElementById('scAnchor');
    const cards = [...form.querySelectorAll('.sc-card')];
    const fields = [...form.querySelectorAll('.sc-input, .sc-textarea')];
    const start = new Map(fields.map(el => [el, el.value]));
    const draft = window.SITE_CONTENT_DATA.dirty;
    let submitting = false;

    const make = (tag, cls, html) => {
        const el = document.createElement(tag);
        el.className = cls;
        el.innerHTML = html || '';
        return el;
    };

    /* Collapsible cards */
    const setOpen = (card, open) => {
        card.classList.toggle('is-closed', !open);
        card.querySelector('.sc-toggle').setAttribute('aria-expanded', open);
    };
    cards.forEach(card => {
        const title = card.querySelector('.sc-card-title');
        const btn = make('button', 'sc-toggle');
        btn.type = 'button';
        btn.textContent = title.textContent;
        title.textContent = '';
        title.append(btn);
        btn.addEventListener('click', () => setOpen(card, card.classList.contains('is-closed')));
        setOpen(card, false);
    });
    const first = document.getElementById(location.hash.slice(1));
    const target = first && first.classList.contains('sc-card') ? first : cards[0];
    if (target) setOpen(target, true);
    if (draft) cards.forEach(c => setOpen(c, true));
    if (first) first.scrollIntoView();

    /* Search and open/close all */
    const tools = make('div', 'sc-tools',
        '<input type="search" class="sc-input sc-search" placeholder="Search a label or any text on this page" aria-label="Search">' +
        '<button type="button" class="sc-tool" data-open="1">Open all</button>' +
        '<button type="button" class="sc-tool" data-open="">Close all</button>' +
        '<p class="sc-none" hidden>No field matches. Try a shorter word.</p>');
    form.before(tools);
    const search = tools.querySelector('.sc-search');
    tools.querySelectorAll('.sc-tool').forEach(b => b.addEventListener('click', () =>
        cards.forEach(c => setOpen(c, !!b.dataset.open))));
    let before = null; // open state before searching
    search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        if (q && !before) before = cards.map(c => !c.classList.contains('is-closed'));
        cards.forEach((card, i) => {
            const inTitle = card.querySelector('.sc-card-head').textContent.toLowerCase().includes(q);
            let hits = 0;
            card.querySelectorAll('.sc-field').forEach(f => {
                const hay = (f.querySelector('.sc-label').textContent + ' ' + f.querySelector('.sc-input, .sc-textarea').value).toLowerCase();
                f.hidden = !(inTitle || hay.includes(q));
                if (!f.hidden) hits++;
            });
            card.hidden = !hits;
            if (q) setOpen(card, true);
            else if (before) setOpen(card, before[i]);
        });
        if (!q) before = null;
        form.querySelectorAll('.sc-module').forEach(m => { m.hidden = !m.querySelector('.sc-card:not([hidden])'); });
        tools.querySelector('.sc-none').hidden = cards.some(c => !c.hidden);
    });

    /* Unsaved changes */
    const save = form.querySelector('.sc-save');
    const state = make('span', 'sc-state');
    state.setAttribute('aria-live', 'polite');
    save.before(state);
    const count = () => fields.filter(el => el.value !== start.get(el)).length;
    function refresh() {
        fields.forEach(el => el.closest('.sc-field').classList.toggle('is-changed', el.value !== start.get(el)));
        cards.forEach(c => c.classList.toggle('has-changes', !!c.querySelector('.is-changed')));
        const n = count();
        state.textContent = draft ? 'Not saved yet' : n ? n + (n === 1 ? ' unsaved change' : ' unsaved changes') : 'No changes';
    }
    form.addEventListener('input', refresh);
    form.querySelectorAll('.sc-reset').forEach(btn => btn.addEventListener('click', () => {
        const el = document.getElementById(btn.dataset.target);
        if (el) { el.value = el.dataset.default || ''; el.focus(); refresh(); }
    }));
    document.addEventListener('keydown', e => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); form.requestSubmit(); }
    });

    /* Come back to the section that was being edited after saving */
    form.addEventListener('focusin', e => {
        const card = e.target.closest('.sc-card');
        if (card) anchor.value = card.id;
    });
    form.addEventListener('submit', () => { submitting = true; });
    window.addEventListener('beforeunload', e => {
        if ((draft || count()) && !submitting) { e.preventDefault(); e.returnValue = ''; }
    });
    refresh();
})();