/* Available Programs — UI behaviour only.
   Keeps the original endpoint (user_program_window.php), function names
   (openProgramModal / closeProgramModal) and element IDs. */
(function () {
    'use strict';

    var modal         = document.getElementById('programModal');
    var modalBody     = document.getElementById('modalBody');
    var modalFooter   = document.getElementById('modalFooter');
    var modalTitle    = document.getElementById('modalTitle');
    var modalLocation = document.getElementById('modalLocation');
    var applyLink     = document.getElementById('applyLink');
    var lastFocus     = null;

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c];
        });
    }

    function fmtDate(value) {
        if (!value) return 'TBA';
        var d = new Date(value);
        if (isNaN(d)) return 'TBA';
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function durationText(start, end) {
        var a = new Date(start), b = new Date(end);
        if (!start || !end || isNaN(a) || isNaN(b) || b < a) return 'TBA';
        var days = Math.round((b - a) / 86400000) + 1;
        if (days < 14) return days + (days === 1 ? ' day' : ' days');
        if (days < 60) return Math.round(days / 7) + ' weeks';
        var months = Math.round(days / 30.4);
        return months + (months === 1 ? ' month' : ' months');
    }

    /* ---------- Modal ---------- */
    window.openProgramModal = async function (id) {
        lastFocus = document.activeElement;
        modal.classList.add('active');
        document.body.style.overflow = 'hidden';

        modalTitle.textContent = 'Loading...';
        modalLocation.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Please wait';
        modalBody.innerHTML = '<div class="ap-loader"><div class="ap-spinner"></div></div>';
        modalFooter.style.display = 'none';

        try {
            var response = await fetch('user_program_window.php?id=' + id);
            if (!response.ok) throw new Error('HTTP Error: ' + response.status);
            var result = await response.json();

            if (!result.success) {
                modalBody.innerHTML = '<p class="ap-error">' + escapeHtml(result.message) + '</p>';
                return;
            }

            var data = result.data;
            modalTitle.textContent = data.program_name;
            modalLocation.innerHTML = '<i class="fa-solid fa-location-dot"></i> ' + escapeHtml(data.country_name || 'Location TBA');

            var list = function (items, empty) {
                return items && items.length ? escapeHtml(items.join(', ')) : empty;
            };
            var slotsText = 'Not limited';
            if (data.slots) {
                slotsText = data.slots.left + ' of ' + data.slots.total + ' remaining';
            }
            var period = 'Open now';
            if (data.application_start || data.application_end) {
                period = fmtDate(data.application_start) + ' – ' + fmtDate(data.application_end);
            }
            var scope = [];
            if (data.eligible_campuses && data.eligible_campuses.length) scope.push('Campuses: ' + data.eligible_campuses.join(', '));
            if (data.eligible_degrees && data.eligible_degrees.length) scope.push('Programs: ' + data.eligible_degrees.join(', '));

            var reqHtml;
            if (data.requirements && data.requirements.length > 0) {
                reqHtml = data.requirements.map(function (r) {
                    var when = r.submit_with_application
                        ? '<span class="ap-req-tag ap-req-now">Submit with application</span>'
                        : '<span class="ap-req-tag">After approval</span>';
                    var need = r.is_required ? '' : ' <span class="ap-req-tag">Optional</span>';
                    return '<li class="ap-req">' +
                        '<div class="ap-req-tick"><i class="fa-solid ' + (r.submit_with_application ? 'fa-paper-plane' : 'fa-check') + '"></i></div>' +
                        '<div class="ap-req-text"><strong>' + escapeHtml(r.requirement_name) + ' ' + when + need + '</strong>' +
                        '<small>' + escapeHtml(r.description || 'No additional details provided.') + '</small></div></li>';
                }).join('');
            } else {
                reqHtml = '<li class="ap-req ap-req-none">No specific requirements listed.</li>';
            }

            modalBody.innerHTML =
                '<div class="ap-modal-title">Program Overview</div>' +
                '<p class="ap-modal-desc">' + escapeHtml(data.description || 'No description provided.') + '</p>' +
                '<div class="ap-info-grid">' +
                    '<div class="ap-info"><small>Eligible Participants</small><strong>' + list(data.participant_groups, 'All participants') + '</strong></div>' +
                    '<div class="ap-info"><small>Program Type</small><strong>' + list(data.types, 'Not specified') + '</strong></div>' +
                    '<div class="ap-info"><small>Nature of Partnership</small><strong>' + escapeHtml(data.nature || 'Not specified') + '</strong></div>' +
                    '<div class="ap-info"><small>Partner Institution</small><strong>' + escapeHtml(data.partner_institution || 'Not specified') + '</strong></div>' +
                    '<div class="ap-info"><small>Program Dates</small><strong>' + fmtDate(data.start_date) + ' – ' + fmtDate(data.end_date) + '</strong></div>' +
                    '<div class="ap-info"><small>Duration</small><strong>' + escapeHtml(data.duration || 'TBA') + '</strong></div>' +
                    '<div class="ap-info"><small>Application Period</small><strong>' + period + '</strong></div>' +
                    '<div class="ap-info"><small>Available Slots</small><strong>' + escapeHtml(slotsText) + '</strong></div>' +
                '</div>' +
                (scope.length ? '<p class="ap-modal-desc"><i class="fa-solid fa-user-check"></i> Open to: ' + escapeHtml(scope.join(' · ')) + '</p>' : '') +
                '<div class="ap-modal-title">Requirements Checklist</div>' +
                '<ul class="ap-req-list">' + reqHtml + '</ul>';

            if (data.application) {
                applyLink.href = '?page=my_application_detail&id=' + encodeURIComponent(data.application.id);
                applyLink.innerHTML = 'View My Application <i class="fa-solid fa-arrow-right"></i>';
            } else if (data.slots_full) {
                applyLink.removeAttribute('href');
                applyLink.setAttribute('aria-disabled', 'true');
                applyLink.classList.add('is-disabled');
                applyLink.innerHTML = 'No slots left';
            } else {
                applyLink.href = '?page=apply&program_id=' + encodeURIComponent(data.id);
                applyLink.removeAttribute('aria-disabled');
                applyLink.classList.remove('is-disabled');
                applyLink.innerHTML = 'Apply Now <i class="fa-solid fa-arrow-right"></i>';
            }
            modalFooter.style.display = 'flex';
            applyLink.focus();
        } catch (error) {
            console.error('Fetch Error:', error);
            modalBody.innerHTML = '<p class="ap-error">' + escapeHtml(error.message) + '</p>';
        }
    };

    window.closeProgramModal = function () {
        modal.classList.remove('active');
        document.body.style.overflow = '';
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    };

    modal.addEventListener('click', function (e) {
        if (e.target === modal) window.closeProgramModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && modal.classList.contains('active')) window.closeProgramModal();
    });

    /* ---------- Card durations, search & filter ---------- */
    var cards = Array.prototype.slice.call(document.querySelectorAll('#apGrid > article'));
    if (!cards.length) return;

    cards.forEach(function (card) {
        var el = card.querySelector('.ap-duration');
        if (el) el.textContent = durationText(card.dataset.start, card.dataset.end);
    });

    var search  = document.getElementById('apSearch');
    var count   = document.getElementById('apCount');
    var noMatch = document.getElementById('apNoMatch');
    var buttons = Array.prototype.slice.call(document.querySelectorAll('.ap-filter-btn'));
    var mode    = 'all';

    function apply() {
        var q = (search.value || '').trim().toLowerCase();
        var shown = 0;
        cards.forEach(function (card) {
            var applied = card.dataset.applied === '1';
            var okMode  = mode === 'all' || (mode === 'applied' ? applied : !applied);
            var okText  = !q || card.dataset.search.indexOf(q) > -1;
            var show    = okMode && okText;
            card.style.display = show ? '' : 'none';
            if (show) shown++;
        });
        count.textContent = shown + (shown === 1 ? ' program' : ' programs');
        noMatch.hidden = shown !== 0;
    }

    search.addEventListener('input', apply);
    buttons.forEach(function (b) {
        b.addEventListener('click', function () {
            mode = b.dataset.filter;
            buttons.forEach(function (x) { x.classList.toggle('is-active', x === b); x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
            apply();
        });
    });
    apply();
})();