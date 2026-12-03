/* =========================================================================
   Sharefs — Celia (questions IA) côté app, sans rien changer dans app.js. À charger AVANT app.js.
   1. Snake d'attente : quand le serveur répond « ai_pending » au choix de l'œuvre
      (POST match/<id>/choose), affiche le Snake et relance le choix toutes les 3 s.
   2. Votes 👍/👎 : après un questionnaire, propose de noter les questions de Celia
      (données d'entraînement du futur modèle). Utilise la session de l'app.
   ========================================================================= */
(() => {
  'use strict';
  if (window.__sharefsAiLoader) return;
  window.__sharefsAiLoader = true;

  const CHOOSE = /\/match\/[^/?#]+\/choose(?:[?#]|$)/;
  const RETRY_MS = 3000;
  const nativeFetch = window.fetch.bind(window);
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

  async function isPending(res) {
    if (!res || res.status !== 409) return false;
    try { const j = await res.clone().json(); return !!j && (j.error === 'ai_pending' || j.code === 'ai_pending'); }
    catch (e) { return false; }
  }

  /* Session de l'app : base de l'API et en-têtes d'authentification, repris de ses propres requêtes */
  const session = { base: '', headers: {} };
  function remember(url, input, init) {
    const m = url.match(/^(.*?\/api)(?=[/?#]|$)/) || url.match(/^(.*?)\/match\//);
    if (!m) return;
    session.base = m[1];
    const add = (k, v) => { if (/token|authorization/i.test(k)) session.headers[k] = v; };
    try {
      const h = (init && init.headers) || (input instanceof Request ? input.headers : null);
      if (!h) return;
      if (h instanceof Headers) h.forEach((v, k) => add(k, v));
      else if (Array.isArray(h)) h.forEach(([k, v]) => add(k, v));
      else Object.keys(h).forEach((k) => add(k, h[k]));
    } catch (e) { /* en-têtes illisibles */ }
  }

  window.fetch = async function (input, init) {
    const url = typeof input === 'string' ? input : (input && input.url) || String(input || '');
    const method = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
    remember(url, input, init);
    if (method !== 'POST' || !CHOOSE.test(url)) {
      const res = await nativeFetch(input, init);
      if (/\/match/.test(url)) Feedback.inspect(res);
      return res;
    }

    const proto = input instanceof Request ? input.clone() : null;   // corps rejouable
    let res = await nativeFetch(input, init);
    if (!(await isPending(res))) return res;

    const retryInit = init ? Object.assign({}, init) : undefined;
    if (retryInit) delete retryInit.signal;                          // pas d'expiration pendant l'attente
    const game = SnakeLoader.open(workColor(init && init.body));
    try {
      for (;;) {
        await sleep(RETRY_MS);
        try { res = await nativeFetch(proto ? proto.clone() : input, retryInit); }
        catch (e) { continue; }                                      // réseau coupé : on réessaie
        if (!(await isPending(res))) break;
      }
    } finally {
      await game.close(res && res.ok);
    }
    return res;
  };

  /* ---------------------------------------------------------------- Votes 👍/👎 */
  const Feedback = {
    asked: new Set(), queue: [], open: false,
    store(k, v) { try { if (v === undefined) return JSON.parse(localStorage.getItem(k) || 'null'); localStorage.setItem(k, JSON.stringify(v)); } catch (e) { return null; } },
    async inspect(res) {
      try {
        if (!res.ok || this.store('sf-celia-fb-off')) return;
        const j = await res.clone().json();
        const m = j && (j.match || (j.id && j.turns ? j : null));
        if (!m || !Array.isArray(m.turns) || !m.id) return;
        if (m.updated && Date.now() - Date.parse(m.updated) > 15 * 60 * 1000) return;   // vieille partie : on ne demande pas
        const done = this.store('sf-celia-fb') || [];
        m.turns.forEach((t, i) => {
          const key = `${m.id}:${i}`;
          if (done.includes(key) || this.asked.has(key) || !t || !t.work || !Array.isArray(t.qs)) return;
          this.asked.add(key);
          this.store('sf-celia-fb', done.concat(key).slice(-300));
          this.check(t);
        });
      } catch (e) { /* réponse non JSON */ }
    },
    async api(action, body) {
      if (!session.base) throw new Error('api');
      const r = await nativeFetch(`${session.base}/ai_feedback.php?action=${action}`, {
        method: 'POST', headers: Object.assign({ 'Content-Type': 'application/json' }, session.headers), body: JSON.stringify(body) });
      if (!r.ok) throw new Error(String(r.status));
      return r.json();
    },
    async check(turn) {
      try {
        const qs = turn.qs.map((q) => String((q && q.q) || ''));
        const r = await this.api('check', { work_id: String(turn.work.id || ''), qs });
        if (!r.ai || !r.ai.length) return;
        this.queue.push({ work: turn.work, items: r.ai.map((a) => ({ q: qs[a.i], vote: a.vote || 0 })) });
        setTimeout(() => this.next(), 2500);                         // laisser voir le récapitulatif d'abord
      } catch (e) { /* hors ligne, pas de session… : on ne gêne pas le joueur */ }
    },
    next() {
      if (this.open || !this.queue.length || document.querySelector('.sf-snake')) return;
      this.open = true;
      this.show(this.queue.shift());
    },
    show({ work, items }) {
      buildCSS();
      const thumb = (r) => `<svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" style="transform:rotate(${r}deg)"><path d="M7 11v9H4v-9h3zm2 9V10.5l4.2-6.3a1.6 1.6 0 0 1 2.9 1.1L15.4 9H20a2 2 0 0 1 2 2.3l-1.2 7A2 2 0 0 1 18.8 20H9z" fill="currentColor"/></svg>`;
      const root = document.createElement('div');
      root.className = 'sf-fb';
      root.setAttribute('role', 'dialog');
      root.setAttribute('aria-modal', 'true');
      root.setAttribute('aria-labelledby', 'sf-fb-t');
      root.innerHTML = `<div class="sf-fb-sheet">
          <h2 class="sf-h" id="sf-fb-t">Aide Celia à progresser</h2>
          <p class="sf-s"></p>
          <ol class="sf-fb-list"></ol>
          <div class="sf-fb-foot"><button type="button" class="sf-fb-off">Ne plus demander</button><button type="button" class="sf-fb-done">Terminé</button></div>
        </div>`;
      root.querySelector('.sf-s').textContent = `Ces questions sur «\u00a0${work.ti || work.title || 'cette œuvre'} »\u00a0étaient-elles bonnes\u00a0?`;
      const list = root.querySelector('.sf-fb-list');
      items.forEach((it) => {
        const li = document.createElement('li');
        const txt = document.createElement('span');
        txt.textContent = it.q;
        const up = document.createElement('button'), down = document.createElement('button');
        up.type = down.type = 'button';
        up.className = 'sf-fb-v sf-fb-up'; down.className = 'sf-fb-v sf-fb-down';
        up.innerHTML = thumb(0); down.innerHTML = thumb(180);
        up.setAttribute('aria-label', 'Bonne question'); down.setAttribute('aria-label', 'Mauvaise question');
        const paint = () => { up.setAttribute('aria-pressed', String(it.vote === 1)); down.setAttribute('aria-pressed', String(it.vote === -1)); };
        const vote = async (v) => {
          const before = it.vote;
          it.vote = it.vote === v ? 0 : v; paint();
          try { await this.api('vote', { work_id: String(work.id), q: it.q, vote: it.vote }); }
          catch (e) { it.vote = before; paint(); }
        };
        up.addEventListener('click', () => vote(1)); down.addEventListener('click', () => vote(-1));
        paint();
        const btns = document.createElement('div'); btns.className = 'sf-fb-btns'; btns.append(up, down);
        li.append(txt, btns); list.appendChild(li);
      });
      const close = () => {
        root.classList.remove('sf-on');
        document.removeEventListener('keydown', onKey, true);
        setTimeout(() => { root.remove(); this.open = false; this.next(); }, 220);
      };
      const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
      root.addEventListener('click', (e) => { if (e.target === root) close(); });
      root.querySelector('.sf-fb-done').addEventListener('click', close);
      root.querySelector('.sf-fb-off').addEventListener('click', () => { this.store('sf-celia-fb-off', true); this.queue = []; close(); });
      document.addEventListener('keydown', onKey, true);
      document.body.appendChild(root);
      requestAnimationFrame(() => root.classList.add('sf-on'));
      root.querySelector('.sf-fb-done').focus({ preventScroll: true });
    },
  };

  /* Couleurs du projet (variables de www/index.html), valeurs de secours si absentes */
  function cssVar(name, fallback) {
    try { return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback; }
    catch (e) { return fallback; }
  }
  /* Couleur du serpent = couleur du type de l'œuvre choisie */
  function workColor(body) {
    let id = '';
    try { id = String(JSON.parse(typeof body === 'string' ? body : '{}').id || ''); } catch (e) { /* corps illisible */ }
    if (/^tmdb-movie/.test(id)) return cssVar('--film', '#F2C230');
    if (/^tmdb-tv/.test(id)) return cssVar('--serie', '#3D8BF2');
    if (/^(gb|ol)-/.test(id)) return cssVar('--livre', '#2FB463');
    if (/^igdb-/.test(id)) return cssVar('--jeu', '#E5484D');
    if (/^bgg-/.test(id)) return cssVar('--soc', '#E5484D');
    if (/^dzt?-/.test(id)) return cssVar('--mus', '#D9A21B');
    return cssVar('--gold-ink', '#D9A21B');
  }

  /* ---------------------------------------------------------------- Snake */
  const SnakeLoader = {
    open(color) {
      const N = 17;                       // cases par côté
      const ui = buildUI();
      const ctx = ui.canvas.getContext('2d');
      const ink = cssVar('--ink', '#F4F1EA');
      let size = 0, cell = 0, dpr = 1;
      let snake, dir, queue, food, score, alive, acc = 0, last = 0, raf = 0, dead = 0, pulse = 0;
      let best = 0;
      try { best = +localStorage.getItem('sharefs-snake-best') || 0; } catch (e) { /* stockage indisponible */ }
      const t0 = Date.now();

      function resize() {
        size = Math.floor(Math.min(window.innerWidth * 0.86, 360, window.innerHeight * 0.48));
        dpr = window.devicePixelRatio || 1;
        cell = size / N;
        ui.canvas.style.width = ui.canvas.style.height = size + 'px';
        ui.canvas.width = ui.canvas.height = Math.round(size * dpr);
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      }
      function reset() {
        const m = Math.floor(N / 2);
        snake = [{ x: m, y: m }, { x: m - 1, y: m }, { x: m - 2, y: m }];
        dir = { x: 1, y: 0 }; queue = []; score = 0; alive = true; dead = 0;
        placeFood(); updateScore();
      }
      function placeFood() {
        do { food = { x: (Math.random() * N) | 0, y: (Math.random() * N) | 0 }; }
        while (snake.some((s) => s.x === food.x && s.y === food.y));
      }
      function updateScore() {
        ui.score.textContent = `${score} pépite${score > 1 ? 's' : ''}`;
        ui.best.textContent = best ? `Record ${best}` : '';
      }
      function turn(x, y) {
        if (!alive) { if (Date.now() - dead > 400) reset(); return; }
        const ref = queue.length ? queue[queue.length - 1] : dir;
        if ((x !== 0 && x === -ref.x) || (y !== 0 && y === -ref.y) || (x === ref.x && y === ref.y)) return;
        if (queue.length < 3) queue.push({ x, y });
      }
      function step() {
        if (queue.length) dir = queue.shift();
        const h = { x: snake[0].x + dir.x, y: snake[0].y + dir.y };
        if (h.x < 0 || h.y < 0 || h.x >= N || h.y >= N || snake.some((s, i) => i < snake.length - 1 && s.x === h.x && s.y === h.y)) {
          alive = false; dead = Date.now();
          if (navigator.vibrate) try { navigator.vibrate(60); } catch (e) { /* non supporté */ }
          return;
        }
        snake.unshift(h);
        if (h.x === food.x && h.y === food.y) {
          score++; pulse = 1;
          if (score > best) { best = score; try { localStorage.setItem('sharefs-snake-best', String(best)); } catch (e) { /* */ } }
          placeFood(); updateScore();
        } else snake.pop();
      }
      function rr(x, y, w, h, r) {
        ctx.beginPath(); ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
      }
      function nugget(cx, cy, r) {           // pépite d'or
        const pts = [[-0.9, -0.2], [-0.45, -0.85], [0.35, -0.8], [0.95, -0.15], [0.7, 0.7], [-0.15, 0.95], [-0.85, 0.55]];
        const g = ctx.createLinearGradient(cx - r, cy - r, cx + r, cy + r);
        g.addColorStop(0, '#FFE08A'); g.addColorStop(0.5, '#D9A21B'); g.addColorStop(1, '#8A5A07');
        ctx.beginPath(); pts.forEach(([a, b], i) => (i ? ctx.lineTo : ctx.moveTo).call(ctx, cx + a * r, cy + b * r)); ctx.closePath();
        ctx.fillStyle = g; ctx.fill();
        ctx.fillStyle = 'rgba(255,255,255,.75)'; ctx.beginPath(); ctx.arc(cx - r * 0.3, cy - r * 0.35, r * 0.18, 0, 7); ctx.fill();
      }
      function draw(now) {
        ctx.clearRect(0, 0, size, size);
        ctx.fillStyle = ink; ctx.globalAlpha = 0.04;
        for (let y = 0; y < N; y++) for (let x = (y & 1); x < N; x += 2) ctx.fillRect(x * cell, y * cell, cell, cell);
        ctx.globalAlpha = 1;
        const bob = 1 + Math.sin(now / 220) * 0.06 + pulse * 0.25;
        nugget((food.x + 0.5) * cell, (food.y + 0.5) * cell, cell * 0.42 * bob);
        snake.forEach((s, i) => {
          const k = 1 - Math.min(i / (snake.length + 6), 0.55);
          ctx.globalAlpha = alive ? k : k * (0.35 + 0.35 * Math.abs(Math.sin(now / 90)));
          ctx.fillStyle = color;
          const p = i ? cell * 0.12 : cell * 0.06;
          rr(s.x * cell + p, s.y * cell + p, cell - 2 * p, cell - 2 * p, cell * 0.3); ctx.fill();
        });
        ctx.globalAlpha = 1;
        const h = snake[0];                                         // yeux
        ctx.fillStyle = '#0B0E1A';
        [[-1, 1], [1, 1]].forEach(([a]) => {
          const ex = (h.x + 0.5) * cell + (dir.y ? a * cell * 0.18 : dir.x * cell * 0.15);
          const ey = (h.y + 0.5) * cell + (dir.x ? a * cell * 0.18 : dir.y * cell * 0.15);
          ctx.beginPath(); ctx.arc(ex, ey, cell * 0.08, 0, 7); ctx.fill();
        });
        if (!alive) {
          ctx.fillStyle = 'rgba(8,10,20,.6)'; ctx.fillRect(0, 0, size, size);
          ctx.fillStyle = '#F4F1EA'; ctx.textAlign = 'center'; ctx.font = `700 ${Math.round(size / 14)}px system-ui, sans-serif`;
          ctx.fillText('Aïe !', size / 2, size / 2 - size / 28);
          ctx.font = `500 ${Math.round(size / 24)}px system-ui, sans-serif`;
          ctx.fillText('Une flèche pour rejouer', size / 2, size / 2 + size / 18);
        }
      }
      function loop(now) {
        raf = requestAnimationFrame(loop);
        if (document.hidden) { last = now; return; }
        const speed = Math.max(70, 150 - score * 5);
        acc += Math.min(now - (last || now), 250); last = now;
        while (alive && acc >= speed) { acc -= speed; step(); }
        if (!alive) acc = 0;
        pulse = Math.max(0, pulse - 0.06);
        const s = Math.floor((Date.now() - t0) / 1000);
        ui.time.textContent = `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
        draw(now);
      }

      // Commandes : flèches, ZQSD/WASD, glisser sur le plateau, boutons
      const KEYS = { ArrowUp: [0, -1], ArrowDown: [0, 1], ArrowLeft: [-1, 0], ArrowRight: [1, 0],
        z: [0, -1], w: [0, -1], s: [0, 1], q: [-1, 0], a: [-1, 0], d: [1, 0] };
      const onKey = (e) => { const k = KEYS[e.key] || KEYS[e.key.toLowerCase()]; if (k) { e.preventDefault(); e.stopPropagation(); turn(...k); } };
      let sx = 0, sy = 0;
      ui.canvas.addEventListener('pointerdown', (e) => { sx = e.clientX; sy = e.clientY; ui.canvas.setPointerCapture(e.pointerId); });
      ui.canvas.addEventListener('pointermove', (e) => {
        if (!ui.canvas.hasPointerCapture(e.pointerId)) return;
        const dx = e.clientX - sx, dy = e.clientY - sy;
        if (Math.max(Math.abs(dx), Math.abs(dy)) < 18) return;
        Math.abs(dx) > Math.abs(dy) ? turn(Math.sign(dx), 0) : turn(0, Math.sign(dy));
        sx = e.clientX; sy = e.clientY;
      });
      ui.canvas.addEventListener('pointerup', (e) => { if (!alive) turn(1, 0); try { ui.canvas.releasePointerCapture(e.pointerId); } catch (x) { /* */ } });
      ui.pad.querySelectorAll('button').forEach((b) => b.addEventListener('pointerdown', (e) => {
        e.preventDefault(); const [x, y] = b.dataset.d.split(',').map(Number); turn(x, y);
      }));
      window.addEventListener('keydown', onKey, true);
      window.addEventListener('resize', resize);

      resize(); reset();
      document.body.appendChild(ui.root);
      requestAnimationFrame(() => ui.root.classList.add('sf-on'));
      raf = requestAnimationFrame(loop);

      return {
        async close(ok) {
          if (ok) {
            ui.title.textContent = 'Questions prêtes !';
            ui.sub.textContent = 'À toi de jouer.';
            ui.root.classList.add('sf-ready');
            await sleep(900);
          }
          ui.root.classList.remove('sf-on');
          await sleep(250);
          cancelAnimationFrame(raf);
          window.removeEventListener('keydown', onKey, true);
          window.removeEventListener('resize', resize);
          ui.root.remove();
        },
      };
    },
  };

  function buildUI() {
    buildCSS();
    return buildSnakeDOM();
  }
  function buildCSS() {
    if (!document.getElementById('sf-snake-css')) {
      const st = document.createElement('style');
      st.id = 'sf-snake-css';
      st.textContent = `
.sf-snake{position:fixed;inset:0;z-index:2147483000;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:14px;
  margin:0;padding:calc(env(safe-area-inset-top,0px) + 16px) 16px calc(env(safe-area-inset-bottom,0px) + 16px);box-sizing:border-box;
  background:rgba(8,10,20,.94);background:color-mix(in srgb,var(--bg,#080A14) 94%,transparent);
  -webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px);color:var(--ink,#F4F1EA);font:inherit;text-align:center;
  opacity:0;transition:opacity .25s;touch-action:none;user-select:none;-webkit-user-select:none}
.sf-snake.sf-on{opacity:1}
.sf-snake .sf-h{margin:0;padding:0;font-size:1.25rem;font-weight:700;line-height:1.3;letter-spacing:normal;text-transform:none;color:inherit;
  display:flex;align-items:center;justify-content:center;gap:10px}
.sf-snake .sf-s{margin:0;padding:0;font-size:.9rem;line-height:1.4;color:var(--muted,#A6A9B8)}
.sf-snake .sf-dots{display:inline-flex;gap:4px}.sf-snake .sf-dots i{width:6px;height:6px;border-radius:50%;background:currentColor;animation:sfb 1s infinite}
.sf-snake .sf-dots i:nth-child(2){animation-delay:.15s}.sf-snake .sf-dots i:nth-child(3){animation-delay:.3s}
@keyframes sfb{0%,100%{opacity:.25;transform:translateY(0)}50%{opacity:1;transform:translateY(-3px)}}
.sf-snake.sf-ready .sf-dots{display:none}
.sf-snake .sf-cv{display:block;margin:0;border-radius:14px;background:var(--surface,#11152A);
  box-shadow:0 0 0 1px var(--line,rgba(255,255,255,.12)),0 12px 40px rgba(0,0,0,.45);touch-action:none}
.sf-snake .sf-bar{display:flex;justify-content:space-between;align-items:baseline;gap:12px;font-variant-numeric:tabular-nums;font-size:.9rem}
.sf-snake .sf-score{color:var(--gold-ink,#E9B730);font-weight:700}.sf-snake .sf-best,.sf-snake .sf-time{color:var(--muted,#A6A9B8)}
.sf-snake .sf-pad{display:grid;grid-template-columns:repeat(3,56px);grid-template-rows:repeat(2,52px);gap:8px}
.sf-snake .sf-pad button{appearance:none;-webkit-appearance:none;margin:0;padding:0;min-width:0;min-height:0;width:auto;height:auto;
  font:inherit;text-transform:none;box-shadow:none;border:1px solid var(--line,rgba(255,255,255,.18));
  background:var(--surface2,rgba(255,255,255,.06));color:inherit;border-radius:12px;
  display:flex;align-items:center;justify-content:center;cursor:pointer;-webkit-tap-highlight-color:transparent}
.sf-snake .sf-pad button:active{filter:brightness(1.3)}
.sf-snake .sf-pad .sf-u{grid-column:2}.sf-snake .sf-pad .sf-l{grid-column:1;grid-row:2}
.sf-snake .sf-pad .sf-d{grid-column:2;grid-row:2}.sf-snake .sf-pad .sf-r{grid-column:3;grid-row:2}
@media (hover:hover) and (pointer:fine){.sf-snake .sf-pad{display:none}}
@media (prefers-reduced-motion:reduce){.sf-snake,.sf-snake .sf-dots i,.sf-fb,.sf-fb-sheet{transition:none;animation:none}}
.sf-fb{position:fixed;inset:0;z-index:2147482999;display:flex;align-items:flex-end;justify-content:center;margin:0;padding:0;
  background:rgba(0,0,0,.45);opacity:0;transition:opacity .2s;font:inherit;color:var(--ink,#F4F1EA)}
.sf-fb.sf-on{opacity:1}
.sf-fb .sf-fb-sheet{box-sizing:border-box;width:100%;max-width:520px;max-height:85vh;overflow:auto;margin:0;
  padding:20px 16px calc(env(safe-area-inset-bottom,0px) + 16px);border-radius:18px 18px 0 0;
  background:var(--surface,#1B1E2D);box-shadow:0 -1px 0 var(--line,rgba(255,255,255,.12));transform:translateY(16px);transition:transform .2s}
.sf-fb.sf-on .sf-fb-sheet{transform:none}
.sf-fb .sf-h{margin:0 0 4px;padding:0;font-size:1.1rem;font-weight:700;line-height:1.3;text-transform:none;letter-spacing:normal;color:inherit;text-align:left}
.sf-fb .sf-s{margin:0 0 12px;padding:0;font-size:.9rem;line-height:1.4;color:var(--muted,#A6A9B8);text-align:left}
.sf-fb .sf-fb-list{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:8px}
.sf-fb .sf-fb-list li{display:flex;align-items:center;gap:10px;margin:0;padding:10px 12px;border-radius:12px;
  background:var(--surface2,rgba(255,255,255,.05));font-size:.92rem;line-height:1.35;text-align:left}
.sf-fb .sf-fb-list li span{flex:1;min-width:0;overflow-wrap:anywhere}
.sf-fb .sf-fb-btns{display:flex;gap:6px;flex:none}
.sf-fb button{appearance:none;-webkit-appearance:none;margin:0;min-width:0;font:inherit;text-transform:none;box-shadow:none;cursor:pointer;
  -webkit-tap-highlight-color:transparent;color:inherit}
.sf-fb .sf-fb-v{width:44px;height:44px;padding:0;border-radius:12px;border:1px solid var(--line,rgba(255,255,255,.18));background:transparent;
  display:flex;align-items:center;justify-content:center;color:var(--muted,#A6A9B8)}
.sf-fb .sf-fb-up[aria-pressed="true"]{color:var(--livre,#2FB463);border-color:currentColor}
.sf-fb .sf-fb-down[aria-pressed="true"]{color:var(--jeu,#E5484D);border-color:currentColor}
.sf-fb .sf-fb-foot{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-top:14px}
.sf-fb .sf-fb-off{padding:10px 4px;min-height:44px;border:0;background:transparent;color:var(--muted,#A6A9B8);font-size:.85rem;text-decoration:underline}
.sf-fb .sf-fb-done{padding:0 22px;min-height:44px;border-radius:12px;border:0;background:var(--gold-ink,#E9B730);color:#1A1406;font-weight:700}`;
      document.head.appendChild(st);
    }
  }
  function buildSnakeDOM() {
    const arrow = (r) => `<svg width="22" height="22" viewBox="0 0 24 24" aria-hidden="true" style="transform:rotate(${r}deg)"><path d="M12 5l-7 8h4.5v6h5v-6H19z" fill="currentColor"/></svg>`;
    const root = document.createElement('div');
    root.className = 'sf-snake';
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');
    root.setAttribute('aria-label', 'Préparation des questions');
    root.innerHTML = `
      <h2 class="sf-h"><span class="sf-t">Celia prépare tes questions</span><span class="sf-dots" aria-hidden="true"><i></i><i></i><i></i></span></h2>
      <p class="sf-s" aria-live="polite">Attrape des pépites en attendant</p>
      <div class="sf-bar" style="width:min(86vw,360px)"><b class="sf-score">0 pépite</b><span class="sf-best"></span><span class="sf-time">0:00</span></div>
      <canvas class="sf-cv" aria-label="Jeu du serpent : utilise les flèches ou glisse le doigt"></canvas>
      <div class="sf-pad">
        <button class="sf-u" data-d="0,-1" aria-label="Haut">${arrow(0)}</button>
        <button class="sf-l" data-d="-1,0" aria-label="Gauche">${arrow(-90)}</button>
        <button class="sf-d" data-d="0,1" aria-label="Bas">${arrow(180)}</button>
        <button class="sf-r" data-d="1,0" aria-label="Droite">${arrow(90)}</button>
      </div>`;
    return { root, canvas: root.querySelector('canvas'), pad: root.querySelector('.sf-pad'), title: root.querySelector('.sf-t'),
      sub: root.querySelector('.sf-s'), score: root.querySelector('.sf-score'), best: root.querySelector('.sf-best'), time: root.querySelector('.sf-time') };
  }
})();
