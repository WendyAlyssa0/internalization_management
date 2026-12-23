/* Script for public/user_login.php */
      const rawPrograms = window.USER_LOGIN_PROGRAMS_DATA.rawPrograms;
      // Line icons (no emoji), same set as the homepage
      const ICONS = {"exchange": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m17 1 4 4-4 4\"/><path d=\"M3 11V9a4 4 0 0 1 4-4h14\"/><path d=\"m7 23-4-4 4-4\"/><path d=\"M21 13v2a4 4 0 0 1-4 4H3\"/></svg>", "internship": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"2\" y=\"7\" width=\"20\" height=\"14\" rx=\"2\"/><path d=\"M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2\"/></svg>", "research": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M9 3h6\"/><path d=\"M10 3v6L4 19a2 2 0 0 0 2 3h12a2 2 0 0 0 2-3l-6-10V3\"/><path d=\"M7 15h10\"/></svg>", "training": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M4 19.5A2.5 2.5 0 0 1 6.5 17H20\"/><path d=\"M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\"/></svg>", "cap": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 10 12 5 2 10l10 5 10-5z\"/><path d=\"M6 12v5c3 2 9 2 12 0v-5\"/></svg>", "clock": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"13\" r=\"8\"/><path d=\"M12 9v4l2.5 2\"/><path d=\"M9 2h6\"/></svg>"};
      const TYPE_ICON = { exchange: ICONS.exchange, internship: ICONS.internship, research: ICONS.research, training: ICONS.training };
      const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

      function formatDate(dateStr) {
        if (!dateStr) return 'TBA';
        const d = new Date(dateStr);
        if (isNaN(d)) return 'TBA';
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
      }

      function computeDuration(start, end) {
        if (!start || !end) return 'Flexible';
        const s = new Date(start), e = new Date(end);
        if (isNaN(s) || isNaN(e)) return 'Flexible';
        const months = Math.max(1, Math.round((e - s) / (1000 * 60 * 60 * 24 * 30)));
        if (months >= 10) return '1 academic year';
        if (months >= 5) return '1 semester';
        if (months >= 4) return '4 – 6 months';
        return '1 – 3 months';
      }

      function isUrgent(endDate) {
        if (!endDate) return false;
        const days = (new Date(endDate) - new Date()) / (1000 * 60 * 60 * 24);
        return days >= 0 && days <= 14;
      }

      const programs = rawPrograms.map(p => {
        const type = (p.program_type || '').toLowerCase();
        return {
            id: p.id, title: p.program_name, type: type,
            desc: p.description || 'No description available.',
            institution: p.institution_name || 'Partner Institution',
            country: p.country_name || 'Unknown',
            startDate: p.start_date, endDate: p.end_date,
            deadline: formatDate(p.end_date),
            duration: computeDuration(p.start_date, p.end_date),
            emoji: TYPE_ICON[type] || ICONS.cap,
            featured: false, urgent: isUrgent(p.end_date)
        };
      });

      const PER_PAGE = 8;
      let currentPage = 1;
      let filteredPrograms = [...programs];

      function renderPrograms(list, page) {
        currentPage = page || 1;
        filteredPrograms = list;
        const total = list.length;
        const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
        const start = (currentPage - 1) * PER_PAGE;
        const pageItems = list.slice(start, start + PER_PAGE);
        const container = document.getElementById('programList');
        container.innerHTML = '';

        if (total === 0) {
          container.innerHTML = '<div style="text-align:center;padding:60px 0;color:var(--gray-500);">No programs match your filters. Try adjusting your search.</div>';
          renderPagination(0, 1);
          document.getElementById('resultCount').textContent = 'No programs found';
          return;
        }

        pageItems.forEach(p => {
            const desc = p.desc.length > 120 ? p.desc.substring(0, 120) + "..." : p.desc;
            const card = document.createElement('div');
            card.className = 'program-card' + (p.featured ? ' featured' : '');
            card.onclick = () => openModal(p);

            card.innerHTML = `
                <div class="card-logo">${p.emoji}</div>
                <div class="card-body">
                    <div class="card-top">
                        <div>
                            <div class="card-title">${esc(p.title)}</div>
                            <div class="card-institution">${esc(p.institution)} · ${esc(p.country)}</div>
                        </div>
                        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;flex-shrink:0;">
                            ${p.featured ? '<span class="featured-badge">FEATURED</span>' : ''}
                            <span class="card-deadline${p.urgent ? ' urgent' : ''}">Deadline: ${p.deadline}</span>
                        </div>
                    </div>
                    <div class="card-desc">${esc(desc)}</div>
                    <div class="card-tags">
                        <span class="tag type-${esc(p.type)}">${esc(capitalize(p.type))}</span>
                        <span class="tag">${ICONS.clock} ${esc(p.duration)}</span>
                    </div>
                </div>
            `;
            container.appendChild(card);
        });

        document.getElementById('resultCount').textContent =
          `Showing ${start + 1}–${Math.min(start + PER_PAGE, total)} of ${total} programs`;
        renderPagination(totalPages, currentPage);
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }

      function renderPagination(totalPages, active) {
        const pg = document.getElementById('paginationBar');
        pg.innerHTML = '';
        if (totalPages <= 1) return;

        const btn = (label, page, disabled, isActive) => {
          const b = document.createElement('button');
          b.className = 'page-btn' + (isActive ? ' active' : '');
          b.textContent = label;
          b.disabled = disabled;
          if (!disabled && !isActive) b.onclick = () => renderPrograms(filteredPrograms, page);
          return b;
        };

        pg.appendChild(btn('‹', active - 1, active === 1, false));
        let pages = [];
        if (totalPages <= 7) {
          pages = Array.from({length: totalPages}, (_, i) => i + 1);
        } else {
          pages = [1];
          if (active > 3) pages.push('…');
          for (let i = Math.max(2, active - 1); i <= Math.min(totalPages - 1, active + 1); i++) pages.push(i);
          if (active < totalPages - 2) pages.push('…');
          pages.push(totalPages);
        }
        pages.forEach(p => {
          if (p === '…') {
            const s = document.createElement('span');
            s.textContent = '…';
            s.style.cssText = 'padding:0 6px;color:var(--gray-500);line-height:36px;';
            pg.appendChild(s);
          } else {
            pg.appendChild(btn(p, p, false, p === active));
          }
        });
        pg.appendChild(btn('›', active + 1, active === totalPages, false));
      }

      function openModal(p) {
        document.getElementById('modalLogo').innerHTML = p.emoji;
        document.getElementById('modalTitle').textContent = p.title;
        document.getElementById('modalInstitution').textContent = p.institution + ' · ' + p.country;
        document.getElementById('modalTags').innerHTML = `
          <span class="tag type-${esc(p.type)}">${esc(capitalize(p.type))}</span>
          <span class="tag">${ICONS.clock} ${esc(p.duration)}</span>`;
        document.getElementById('modalDesc').textContent = p.desc;
        document.getElementById('modalMeta').innerHTML = `
          <div class="meta-item"><div class="label">Duration</div><div class="value">${esc(p.duration)}</div></div>
          <div class="meta-item"><div class="label">Application Deadline</div><div class="value">${esc(p.deadline)}</div></div>
          <div class="meta-item"><div class="label">Country</div><div class="value">${esc(p.country)}</div></div>`;
        document.getElementById('applyLink').href = '?page=apply_program&program_id=' + p.id;
        document.getElementById('modalOverlay').classList.add('open');
      }

      function closeModal(e) {
        if (e.target === document.getElementById('modalOverlay')) closeModalDirect();
      }
      function closeModalDirect() {
        document.getElementById('modalOverlay').classList.remove('open');
      }

      function applySearch() {
        const q = document.getElementById('searchInput').value.toLowerCase();
        const type = document.getElementById('typeFilter').value;
        const checkedTypes = [...document.querySelectorAll('.filter-group input[type=checkbox][data-filter=type]:checked')].map(c => c.value);
        const countryVal = document.getElementById('countryFilter').value;

        const filtered = programs.filter(p => {
          const matchQ = !q || p.title.toLowerCase().includes(q) || p.country.toLowerCase().includes(q) || p.institution.toLowerCase().includes(q);
          const matchType = (!type || p.type === type) && (checkedTypes.length === 0 || checkedTypes.includes(p.type));
          const matchCountry = !countryVal || p.country === countryVal;
          return matchQ && matchType && matchCountry;
        });
        renderPrograms(filtered, 1);
      }

      function filterCards() { applySearch(); }

      function clearFilters() {
        document.querySelectorAll('.filter-group input[type=checkbox]').forEach(cb => cb.checked = false);
        document.getElementById('searchInput').value = '';
        document.getElementById('typeFilter').value = '';
        document.getElementById('countryFilter').value = '';
        renderPrograms(programs, 1);
      }

      function capitalize(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : ''; }

      document.getElementById('searchInput').addEventListener('keydown', e => {
        if (e.key === 'Enter') applySearch();
      });

      document.getElementById('sortSelect').addEventListener('change', function() {
        const val = this.value;
        const sorted = [...filteredPrograms];
        sorted.sort((a, b) => {
          const da = a.endDate ? new Date(a.endDate) : new Date(8640000000000000);
          const db = b.endDate ? new Date(b.endDate) : new Date(8640000000000000);
          return da - db;
        });
        if (val === 'az') sorted.sort((a, b) => a.title.localeCompare(b.title));
        renderPrograms(sorted, 1);
      });

      renderPrograms(programs, 1);
