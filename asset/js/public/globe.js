/* Moving background: a dotted globe with flight lines from the Philippines, and small drifting dots.
   Draws on <canvas id="globeBg">. Used by public/user_register.php, user_login.php and user_forgot_pass.php,
   and by the top banner of public/website.php (<canvas id="globeBg" data-place="banner">).
   data-side="edge" puts the globe at the right edge, so it does not cover text in the middle.
   Applicant portal (config/trip_ui.php): data-place="trip", and data-to="Thailand" draws one line to that country.
   - Stands still for people who turned off animations, and stops while the tab is hidden.
   - The globe shows only when there is room beside the card (GLOBE_MIN_WIDTH). */
(function () {
    'use strict';
    const canvas = document.getElementById('globeBg');
    if (!canvas || !canvas.getContext) return;
    const ctx = canvas.getContext('2d');
    const trip = canvas.dataset.place === 'trip';
    const banner = trip || canvas.dataset.place === 'banner'; // fills the banner instead of the whole window
    const GLOBE_MIN_WIDTH = trip ? 0 : (banner ? 1025 : 1180);
    const HOME = [121.8, 12.9];                               // Philippines [longitude, latitude]
    /* Middle of each country, for the line of one trip. A country that is not here shows the usual globe. */
    const COUNTRIES = { 'thailand': [100.5, 15], 'vietnam': [105.8, 17], 'viet nam': [105.8, 17], 'indonesia': [107, -6], 'malaysia': [101.7, 3.5], 'singapore': [103.8, 1.4], 'brunei': [114.7, 4.6],
        'cambodia': [104.9, 12], 'laos': [102.6, 18.5], 'myanmar': [96, 19], 'timor-leste': [125.6, -8.8], 'japan': [139, 36], 'south korea': [127.5, 36.5], 'korea': [127.5, 36.5], 'taiwan': [121, 24],
        'china': [112, 32], 'hong kong': [114.2, 22.3], 'macau': [113.5, 22.2], 'mongolia': [106.9, 47.9], 'india': [78, 22], 'sri lanka': [80.7, 7.5], 'nepal': [85.3, 27.7], 'bangladesh': [90.4, 23.8],
        'pakistan': [73, 31], 'kazakhstan': [71, 50], 'uzbekistan': [65, 41.5], 'united arab emirates': [54.4, 24.5], 'qatar': [51.5, 25.3], 'saudi arabia': [46.7, 24.7], 'israel': [35, 31.5], 'turkey': [33, 39],
        'australia': [146, -30], 'new zealand': [174, -40], 'guam': [144.8, 13.4], 'papua new guinea': [145, -6], 'russia': [90, 60], 'germany': [10, 51], 'france': [2.5, 47], 'spain': [-3.7, 40], 'portugal': [-8.5, 39.5],
        'italy': [12.5, 42.5], 'switzerland': [8, 47], 'austria': [14.5, 47.5], 'poland': [19.5, 52], 'czech republic': [15, 50], 'hungary': [19.3, 47], 'netherlands': [5.3, 52], 'belgium': [4.5, 50.7],
        'united kingdom': [-1.5, 52.5], 'england': [-1.5, 52.5], 'ireland': [-7.7, 53.3], 'sweden': [16, 61], 'norway': [9, 61], 'finland': [26, 63], 'denmark': [9.7, 56], 'egypt': [30, 27], 'south africa': [25, -29],
        'kenya': [37.5, 0.3], 'united states': [-100, 39], 'united states of america': [-100, 39], 'usa': [-100, 39], 'canada': [-105, 55], 'mexico': [-102, 23], 'brazil': [-50, -12] };
    const goal = trip ? COUNTRIES[(canvas.dataset.to || '').trim().toLowerCase()] : null;
    const PLACES = goal ? [goal] : [[139.7, 35.7], [127, 37.5], [121.5, 25], [105.8, 21], [100.5, 13.7], [106.8, -6.2], [101.7, 3.1], [77.2, 28.6], [151.2, -33.9]];
    /* Land dots: each row is [latitude, longitude, longitude, ...] */
    const LAND = [[78,-85,-66,-47,-28],[74,-122,-94,-50,-36,-22,94,108],[70,-157,-145,-110,-75,-52,-41,-29,29,75,87,99,110,122,134,145,157],[66,-180,-170,-161,-151,-141,-131,-122,-112,-102,-92,-73,-63,-44,15,24,34,44,54,63,73,83,92,102,112,122,131,141,151,161,170],[62,-163,-154,-146,-137,-129,-120,-111,-103,-94,-77,-43,9,17,26,34,43,51,60,69,77,86,94,103,111,120,129,137,146,154,163,171],[58,-157,-127,-120,-112,-105,-97,-75,-67,15,30,38,45,53,60,68,75,83,90,98,105,113,120,128,135],[54,-132,-126,-119,-112,-105,-98,-92,-85,-78,-71,-65,-58,10,17,24,31,37,44,51,58,65,71,78,85,92,98,105,112,119,126,132,139,160],[50,-124,-118,-112,-106,-99,-93,-87,-81,-74,-68,-56,6,12,19,25,31,37,43,50,56,62,68,74,81,87,93,99,106,112,118,124,130,137,143],[46,-123,-117,-111,-106,-100,-94,-89,-83,-77,-71,-66,-60,3,9,14,20,26,43,49,54,60,66,71,77,83,89,94,100,106,111,117,123,129,134],[42,-121,-116,-110,-105,-99,-94,-89,-83,-78,-73,-8,-3,3,13,24,35,46,56,62,67,73,78,83,89,94,99,105,110,116,121,126],[38,-119,-114,-109,-104,-99,-94,-89,-84,-79,-8,-3,13,23,28,33,38,43,48,58,63,68,74,79,84,89,94,99,104,109,114,139],[34,-118,-113,-108,-103,-98,-94,-89,-84,-79,-2,2,7,36,41,46,50,55,60,65,70,74,79,84,89,94,98,103,108,113,118,132],[30,-115,-111,-106,-102,-97,-92,-83,-9,-5,0,5,9,14,18,23,28,32,37,42,46,51,55,60,65,69,74,78,83,88,92,97,102,106,111,115,120],[26,-109,-104,-100,-11,-7,-2,2,7,11,16,20,24,29,33,38,42,47,51,60,64,69,73,78,82,87,91,96,100,104,109,113,118],[22,-102,-85,-80,-15,-11,-7,-2,2,7,11,15,20,24,28,33,41,46,50,54,59,72,76,80,85,89,93,98,102,106,111],[18,-100,-96,-92,-67,-13,-8,-4,0,4,8,13,17,21,25,29,33,38,42,46,50,54,75,80,96,100,105,121],[14,-89,-85,-14,-10,-6,-2,2,6,10,14,19,23,27,31,35,39,43,48,77,101,106,122],[10,-75,-71,-67,-63,-14,-10,-6,-2,2,6,10,14,18,22,26,30,34,38,42,47,51,79,99,123],[6,-76,-72,-68,-64,-60,-8,-4,0,8,12,16,20,24,28,32,36,40,44,48],[2,-76,-72,-68,-64,-60,-56,-52,12,16,20,24,28,32,36,40,44,100,104,112,116],[-2,-80,-76,-72,-68,-64,-60,-56,-52,-48,12,16,20,24,28,32,36,40,104,112,116,120],[-6,-80,-76,-72,-68,-64,-60,-56,-52,-48,-44,-40,-36,16,20,24,28,32,36,140,144],[-10,-75,-71,-67,-63,-59,-55,-51,-47,-42,-38,14,18,22,26,30,34,38],[-14,-72,-68,-64,-60,-56,-52,-48,-43,-39,14,19,23,27,31,35,39,130,134,143],[-18,-67,-63,-59,-54,-50,-46,-42,13,17,21,25,29,33,46,126,130,134,138,142],[-22,-67,-63,-59,-54,-50,-46,-41,15,20,24,28,33,46,115,119,124,128,132,137,141,145],[-26,-69,-64,-60,-56,-51,16,20,24,29,118,122,127,131,136,140,144,149],[-30,-69,-65,-60,-55,-51,18,23,28,115,120,125,129,134,138,143,148,152],[-34,-70,-65,-60,-55,22,118,142,146,151],[-38,-74,-68,-63,-58,145,175],[-42,-73,-67,148],[-46,-71,169],[-50,-74,-68]];
    const RAD = Math.PI / 180;
    const vec = (lon, lat) => { const a = lon * RAD, b = lat * RAD; return [Math.cos(b) * Math.sin(a), Math.sin(b), Math.cos(b) * Math.cos(a)]; };
    const land = [];
    LAND.forEach(r => { for (let i = 1; i < r.length; i++) land.push(vec(r[i], r[0])); });
    const home = vec(HOME[0], HOME[1]);

    /* A flight line: points on the way from home to a place, lifted above the ground */
    const flights = PLACES.map((p, n) => {
        const b = vec(p[0], p[1]);
        const ang = Math.acos(Math.min(1, home[0] * b[0] + home[1] * b[1] + home[2] * b[2]));
        const pts = [];
        for (let i = 0; i <= 40; i++) {
            const t = i / 40, s1 = Math.sin((1 - t) * ang) / Math.sin(ang), s2 = Math.sin(t * ang) / Math.sin(ang);
            const lift = 1 + Math.sin(Math.PI * t) * ang * 0.32;
            pts.push([(home[0] * s1 + b[0] * s2) * lift, (home[1] * s1 + b[1] * s2) * lift, (home[2] * s1 + b[2] * s2) * lift]);
        }
        return { pts: pts, end: b, start: n / PLACES.length };
    });

    let W = 0, H = 0, stars = [];
    /* The dots stay where they are when you go from one page to the next */
    function keep(save) {
        try {
            if (trip) return null;                             // this banner has its own dots
            if (save) sessionStorage.setItem('globeDots', JSON.stringify({ w: W, h: H, stars: stars }));
            else return JSON.parse(sessionStorage.getItem('globeDots'));
        } catch (e) { /* storage is off: new dots */ }
        return null;
    }
    window.addEventListener('pagehide', () => keep(true));
    function resize() {
        const d = Math.min(window.devicePixelRatio || 1, 2);
        W = banner ? canvas.clientWidth : window.innerWidth; H = banner ? canvas.clientHeight : window.innerHeight;
        canvas.width = W * d; canvas.height = H * d;
        ctx.setTransform(d, 0, 0, d, 0, 0);
        const n = Math.round(Math.min(46, W * H / 40000));
        const kept = keep();
        stars = kept && kept.w === W && kept.h === H ? kept.stars : Array.from({ length: n }, (_, i) => ({
            x: Math.random() * W, y: Math.random() * H, vx: (Math.random() - 0.5) * 9, vy: (Math.random() - 0.5) * 9,
            r: 1.2 + Math.random() * 2.2, warm: i % 5 === 0
        }));
    }
    const dot = (x, y, r, c) => { ctx.fillStyle = c; ctx.beginPath(); ctx.arc(x, y, r, 0, 7); ctx.fill(); };

    function drawStars(dt) {
        stars.forEach(s => {
            s.x = (s.x + s.vx * dt + W) % W; s.y = (s.y + s.vy * dt + H) % H;
        });
        ctx.lineWidth = 1;
        for (let i = 0; i < stars.length; i++) for (let j = i + 1; j < stars.length; j++) {
            const a = stars[i], b = stars[j], q = Math.hypot(a.x - b.x, a.y - b.y);
            if (q > 145) continue;
            ctx.strokeStyle = 'rgba(190,210,255,' + (0.32 * (1 - q / 145)).toFixed(3) + ')';
            ctx.beginPath(); ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y); ctx.stroke();
        }
        stars.forEach(s => dot(s.x, s.y, s.r, s.warm ? 'rgba(244,220,180,.8)' : 'rgba(205,222,255,.8)'));
    }

    function drawGlobe(time) {
        const R = trip ? (W < 760 ? (goal ? 150 : 120) : (goal ? 212 : 150)) : banner ? Math.min(H * 0.36, W * 0.17, 250) : Math.min(H * 0.25, W * 0.14, 290);
        const phone = trip && W < 760;
        const cx = trip ? (phone ? W - 66 : W - (canvas.parentElement.classList.contains('has-ring') ? 300 : (goal ? 200 : 150))) : banner ? (canvas.dataset.side === 'edge' ? Math.max(W / 2 + 345 + R, Math.min(W - R * 0.78, W / 2 + 640)) : W / 2 + Math.min(W / 2 - 24, 580) - R - 6) : W * 0.84, cy = trip ? H * 0.5 + (phone ? 26 : (goal ? 58 : 48)) : H * (banner ? 0.45 : 0.52);   // banner: lines up with the page's right edge
        const middle = goal ? Math.max(76, Math.min(136, (HOME[0] + goal[0]) / 2)) : 106;   // turn a little to the country
        const lon0 = (middle + Math.sin(time / 9) * (trip ? 6 : 14)) * RAD, tilt = 4 * RAD;   // sways, so the Philippines is always in front
        const cl = Math.cos(lon0), sl = Math.sin(lon0), ct = Math.cos(tilt), st = Math.sin(tilt);
        const view = v => {
            const x = v[0] * cl - v[2] * sl, z = v[0] * sl + v[2] * cl;
            return [cx + x * R, cy - (v[1] * ct - z * st) * R, v[1] * st + z * ct];
        };
        const glow = ctx.createRadialGradient(cx - R * 0.3, cy - R * 0.4, R * 0.1, cx, cy, R * 1.25);
        glow.addColorStop(0, 'rgba(150,180,240,.20)'); glow.addColorStop(0.8, 'rgba(150,180,240,.10)'); glow.addColorStop(1, 'rgba(150,180,240,0)');
        dot(cx, cy, R * 1.25, glow);
        ctx.lineWidth = 1.6; ctx.strokeStyle = 'rgba(190,212,255,.55)';
        ctx.beginPath(); ctx.arc(cx, cy, R, 0, 7); ctx.stroke();
        /* Lines from pole to pole */
        ctx.lineWidth = 1; ctx.strokeStyle = 'rgba(190,212,255,.24)';
        for (let lon = -180; lon < 180; lon += 30) {
            ctx.beginPath(); let on = false;
            for (let lat = -90; lat <= 90; lat += 5) {
                const p = view(vec(lon, lat));
                if (p[2] < 0) { on = false; continue; }
                if (on) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]);
                on = true;
            }
            ctx.stroke();
        }
        const size = Math.max(1.5, R / 105);
        land.forEach(v => { const p = view(v); if (p[2] > 0.04) dot(p[0], p[1], size, 'rgba(200,220,255,' + (0.3 + p[2] * 0.6).toFixed(2) + ')'); });
        /* Flights and the small light that travels on each */
        flights.forEach(f => {
            ctx.lineWidth = goal ? 2.6 : 1.4; ctx.strokeStyle = goal ? '#e9c45c' : 'rgba(244,220,180,.5)';
            ctx.beginPath();
            f.pts.forEach((v, i) => { const p = view(v); if (i) ctx.lineTo(p[0], p[1]); else ctx.moveTo(p[0], p[1]); });
            ctx.stroke();
            const e = view(f.end); if (e[2] > 0) dot(e[0], e[1], size * 1.7, '#f4dcb4');
            const k = ((time / 6 + f.start) % 1) * 40, i = Math.floor(k), a = f.pts[i], b = f.pts[Math.min(40, i + 1)], t = k - i;
            const p = view([a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t, a[2] + (b[2] - a[2]) * t]);
            dot(p[0], p[1], size * 1.7, '#fff3da');
        });
        /* The Philippines: a soft ring and its name */
        const h = view(home), pulse = (time / 2.4) % 1;
        ctx.lineWidth = 1.5; ctx.strokeStyle = 'rgba(255,235,200,' + (0.6 * (1 - pulse)).toFixed(2) + ')';
        ctx.beginPath(); ctx.arc(h[0], h[1], size * (3 + pulse * 11), 0, 7); ctx.stroke();
        dot(h[0], h[1], size * 2.9, '#ffe6bf');
        if (phone) return;                                     // no room for names
        ctx.font = '700 ' + Math.round(Math.max(14, R / 14)) + 'px "PSU Font", "Segoe UI", Arial, sans-serif';
        ctx.textBaseline = 'middle'; ctx.lineWidth = 4; ctx.strokeStyle = 'rgba(47,82,159,.75)'; ctx.fillStyle = '#fff'; ctx.lineJoin = 'round';
        const west = !goal || goal[0] < HOME[0];               // names stand on the outer side of the line
        const write = (text, p, right) => {
            ctx.textAlign = right ? 'left' : 'right';
            const x = p[0] + (right ? 1 : -1) * size * 7;
            ctx.strokeText(text, x, p[1]); ctx.fillText(text, x, p[1]);
        };
        write('Philippines', h, west && h[0] + size * 7 + 96 < W);
        if (goal) { const e = view(flights[0].end); if (e[2] > 0.1) write(canvas.dataset.to, e, !west); }
    }

    let last = 0, timer = 0, seen = true;
    const still = window.matchMedia('(prefers-reduced-motion: reduce)');
    function frame(ms) {
        // One clock for all pages, so the globe goes on turning from the same place
        const time = ((performance.timeOrigin + ms) / 1000) % 100000, dt = Math.max(0, Math.min(0.05, time - last)); last = time;
        ctx.clearRect(0, 0, W, H);
        drawStars(still.matches ? 0 : dt);
        if (W >= GLOBE_MIN_WIDTH) drawGlobe(still.matches ? 2 : time);
        timer = still.matches || document.hidden || !seen ? 0 : requestAnimationFrame(frame);
    }
    const start = () => { if (!timer) timer = requestAnimationFrame(frame); };
    window.addEventListener('resize', () => { resize(); start(); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden) start(); });
    still.addEventListener('change', start);
    if (banner) {
        /* Rests while the banner is scrolled out of view, and follows its height (search results make it taller) */
        if ('IntersectionObserver' in window) new IntersectionObserver(e => { seen = e[e.length - 1].isIntersecting; if (seen) start(); }).observe(canvas);
        if ('ResizeObserver' in window) new ResizeObserver(() => { if (canvas.clientHeight !== H || canvas.clientWidth !== W) { resize(); start(); } }).observe(canvas);
    }
    resize(); start();
})();
