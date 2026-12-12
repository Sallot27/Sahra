/* سهرة: the living stage. One canvas behind everything draws a party sky that never stands still:
   a slowly shifting aurora, soft glowing lights, floating stars, ribbons, balloons and sparkles, and the odd
   shooting star. Games can make it react: SAHRA_ART.burst() for fireworks, .pop() for a little sparkle where
   something happened, .mood(color) to tint the sky with the game's color, .cheer() for a big celebration.
   It stays light: fewer pieces on small screens, at most 1.5× pixel density, 30 fps on phones, paused when
   the tab is hidden, and a still picture for people who prefer reduced motion. */
(() => {
  const cv = document.createElement("canvas");
  cv.id = "artbg"; cv.setAttribute("aria-hidden", "true");
  const fxc = document.createElement("canvas");
  fxc.id = "artfx"; fxc.setAttribute("aria-hidden", "true");
  const mount = () => {
    const bg = document.querySelector(".stagebg");
    if (bg && bg.parentNode) bg.parentNode.insertBefore(cv, bg.nextSibling); else document.body.prepend(cv);
    document.body.appendChild(fxc);
  };
  if (document.body) mount(); else addEventListener("DOMContentLoaded", mount);
  const g = cv.getContext("2d"), f = fxc.getContext("2d");
  const still = matchMedia("(prefers-reduced-motion: reduce)");
  /* 🐢 lite mode: on a slow connection, with data saver on, on a weak phone, or when the page can't keep up
     (frames too slow), the moving sky and the heavy effects switch off so the game itself stays in sync.
     body.lite also turns off the CSS animations and glass blur (sahra-calm.css). */
  const net = navigator.connection || {};
  let lite = !!(net.saveData || /(^|-)2g$|^3g$/.test(net.effectiveType || "") || (navigator.deviceMemory && navigator.deviceMemory <= 2));
  const goLite = why => { if (lite && document.body.classList.contains("lite")) return; lite = true; document.body.classList.add("lite"); running = false; cv.remove(); fxc.remove(); try { console.info("sahra: lite mode (" + why + ")"); } catch (e) {} };
  if (net.addEventListener) net.addEventListener("change", () => { if (net.saveData || /(^|-)2g$|^3g$/.test(net.effectiveType || "")) goLite("network"); });
  const PAL = ["#f5c761", "#f18b71", "#70ddb1", "#74c2ee", "#feb41f"]; // fireworks and sparkles (celebrations)
  // the calm night (Dec 2026 redesign): a quiet sky, a warm glow, slow stars; colour is saved for the game
  const SKY = ["#feb41f", "#6b5cd6", "#f18b71"];
  const rnd = (a, b) => a + Math.random() * (b - a), pick = a => a[Math.floor(Math.random() * a.length)];
  let W = 0, H = 0, dpr = 1, small = false, items = [], orbs = [], stars = [], sparks = [], rockets = [], comet = null;
  let hue = 0, tint = null, tintA = 0, mx = 0, my = 0, pmx = 0, pmy = 0, last = 0, running = false, kick = 0;

  function size() {
    small = Math.min(innerWidth, innerHeight) < 600;
    dpr = Math.min(small ? 1.25 : 1.5, window.devicePixelRatio || 1);
    W = innerWidth; H = innerHeight;
    for (const c of [cv, fxc]) { c.width = Math.round(W * dpr); c.height = Math.round(H * dpr); }
    g.setTransform(dpr, 0, 0, dpr, 0, 0); f.setTransform(dpr, 0, 0, dpr, 0, 0);
    const area = W * H / (small ? 9000 : 16000);
    orbs = Array.from({ length: small ? 2 : 3 }, (_, i) => ({ x: rnd(0, W), y: i ? rnd(H * .4, H) : rnd(0, H * .3), r: rnd(.22, .4) * Math.max(W, H), c: SKY[i % SKY.length], a: rnd(0, 6.28), s: rnd(.0006, .0016) }));
    stars = Array.from({ length: Math.min(90, Math.round(area * .5)) }, () => ({ x: rnd(0, W), y: rnd(0, H), r: rnd(.5, 1.8), t: rnd(0, 6.28), s: rnd(.01, .04) }));
    items = Array.from({ length: Math.min(small ? 8 : 14, Math.round(area * .08) + 4) }, () => piece(true));
  }
  // a floating thing: star, ribbon, balloon, ring, sparkle, dot or a little triangle
  function piece(anywhere) {
    const kind = pick(["star", "spark", "dot", "dot"]);
    const z = rnd(.45, 1.15);
    return { kind, z, x: rnd(0, W), y: anywhere ? rnd(0, H) : H + 60, c: pick(["#f9f5ec", "#f5c761", "#ffdba5"]), c2: "#f5c761", r: rnd(3, 7) * z,
      vy: -rnd(.05, .18) * z, sway: rnd(.3, .9), ph: rnd(0, 6.28), rot: rnd(0, 6.28), vr: rnd(-.006, .006), a: rnd(.18, .45) };
  }

  // the sky is painted small (1/6 size) and stretched: soft, dreamy edges for free, and very cheap to draw
  const sb = document.createElement("canvas"), sg = sb.getContext("2d");
  function sky(t) {
    const w = Math.max(32, Math.round(W / 6)), h = Math.max(32, Math.round(H / 6));
    if (sb.width !== w || sb.height !== h) { sb.width = w; sb.height = h; }
    const k = w / W;
    const top = `hsl(${236 + Math.sin(t * .00005) * 6},42%,${11 + Math.sin(t * .00008) * 1.2}%)`;
    const bot = `hsl(${250 + Math.sin(t * .00004 + 1) * 8},38%,${8 + Math.cos(t * .00007) * 1}%)`;
    const gr = sg.createLinearGradient(0, 0, 0, h); gr.addColorStop(0, top); gr.addColorStop(1, bot);
    sg.globalCompositeOperation = "source-over"; sg.globalAlpha = 1; sg.fillStyle = gr; sg.fillRect(0, 0, w, h);
    sg.globalCompositeOperation = "lighter";
    // aurora: wide soft ribbons of colour that wave slowly
    for (let i = 0; i < 1; i++) {
      const col = "#6b5cd6", y0 = h * .22, amp = h * .06, th = h * .08;
      sg.fillStyle = col + "12";
      for (let x = 0; x <= w; x += 2) {
        const y = y0 + Math.sin(x / k * .004 + t * .00028 * (i + 1) + i) * amp + Math.sin(x / k * .011 - t * .0004) * amp * .35;
        sg.fillRect(x, y - th / 2, 2, th);
      }
    }
    if (tint && tintA > .01) { const rg = sg.createRadialGradient(w / 2, h * .35, 0, w / 2, h * .35, Math.max(w, h) * .7); rg.addColorStop(0, tint + "66"); rg.addColorStop(1, tint + "00"); sg.globalAlpha = tintA; sg.fillStyle = rg; sg.fillRect(0, 0, w, h); sg.globalAlpha = 1; }
    for (const o of orbs) {
      o.a += o.s * 16; const x = (o.x + Math.cos(o.a) * 60 + pmx * 18) * k, y = (o.y + Math.sin(o.a * .8) * 40 + pmy * 18) * k, r = o.r * k;
      const rg = sg.createRadialGradient(x, y, 0, x, y, r); rg.addColorStop(0, o.c + "1c"); rg.addColorStop(1, o.c + "00");
      sg.fillStyle = rg; sg.beginPath(); sg.arc(x, y, r, 0, 6.28); sg.fill();
    }
    g.globalCompositeOperation = "source-over"; g.imageSmoothingEnabled = true; g.imageSmoothingQuality = "high";
    g.drawImage(sb, 0, 0, W, H);
    // twinkles stay sharp, on the full-size canvas
    for (const s of stars) { s.t += s.s; const a = .25 + .75 * Math.max(0, Math.sin(s.t)); g.globalAlpha = a * .6; g.fillStyle = "#f9f5ec"; g.fillRect(s.x + pmx * 6, s.y + pmy * 6, s.r, s.r); }
    g.globalAlpha = 1;
    waves(t);
  }

  // a field of small dots across the lower sky, swelling and fading in slow waves (a halftone sea):
  // movement without colour. Dots are grouped by brightness so the canvas changes paint only 5 times.
  const WB = [[], [], [], [], []];
  function waves(t) {
    const sp = small ? 24 : 20, y0 = H * .42, cols = Math.ceil(W / sp) + 1, rows = Math.ceil((H - y0) / sp) + 1;
    for (const b of WB) b.length = 0;
    const tt = t * .001;
    for (let r = 0; r < rows; r++) {
      const y = y0 + r * sp, fade = Math.min(1, r / 6);
      for (let c = 0; c < cols; c++) {
        const x = c * sp;
        const v = Math.sin(x * .0055 + tt * .45) + Math.sin(y * .012 - tt * .6 + x * .002) + .7 * Math.sin((x - y) * .004 + tt * .3);
        const n = (v + 2.7) / 5.4 * fade; // 0..1
        if (n < .32) continue;
        WB[Math.min(4, Math.floor((n - .32) / .68 * 5))].push(x + pmx * 4, y + pmy * 4, n);
      }
    }
    for (let b = 0; b < 5; b++) {
      const L = WB[b]; if (!L.length) continue;
      g.globalAlpha = .05 + b * .045; g.fillStyle = b > 2 ? "#ffdba5" : "#b7b9e8";
      for (let i = 0; i < L.length; i += 3) { const s = 1 + L[i + 2] * 2.6; g.fillRect(L[i] - s / 2, L[i + 1] - s / 2, s, s); }
    }
    g.globalAlpha = 1;
  }

  function star(c, x, y, r, n = 5, inner = .45) {
    c.beginPath();
    for (let i = 0; i < n * 2; i++) { const rr = i % 2 ? r * inner : r, a = i * Math.PI / n - Math.PI / 2; c.lineTo(x + Math.cos(a) * rr, y + Math.sin(a) * rr); }
    c.closePath();
  }
  function drawPiece(p, t) {
    const x = p.x + Math.sin(t * .001 * p.sway + p.ph) * 14 * p.z + pmx * 30 * p.z, y = p.y + pmy * 30 * p.z;
    g.save(); g.translate(x, y); g.rotate(p.rot); g.globalAlpha = p.a;
    switch (p.kind) {
      case "star": g.fillStyle = p.c; star(g, 0, 0, p.r); g.fill(); break;
      case "spark": { const s = p.r * (.7 + .3 * Math.sin(t * .006 + p.ph)); g.fillStyle = "#fff"; star(g, 0, 0, s, 4, .22); g.fill(); g.fillStyle = p.c; star(g, 0, 0, s * .55, 4, .3); g.fill(); break; }
      case "ribbon": g.strokeStyle = p.c; g.lineWidth = 3.2 * p.z; g.lineCap = "round"; g.beginPath();
        for (let i = 0; i <= 12; i++) { const u = i / 12; g.lineTo((u - .5) * p.r * 4, Math.sin(u * 9 + t * .004 + p.ph) * p.r * .45); } g.stroke(); break;
      case "balloon": g.rotate(-p.rot * .9);
        g.strokeStyle = "rgba(255,255,255,.35)"; g.lineWidth = 1; g.beginPath(); g.moveTo(0, p.r * 1.15); g.quadraticCurveTo(p.r * .4, p.r * 2, 0, p.r * 2.8); g.stroke();
        { const bg2 = g.createRadialGradient(-p.r * .35, -p.r * .4, p.r * .1, 0, 0, p.r * 1.2); bg2.addColorStop(0, "#fff"); bg2.addColorStop(.25, p.c); bg2.addColorStop(1, p.c2); g.fillStyle = bg2; }
        g.beginPath(); g.ellipse(0, 0, p.r * .85, p.r * 1.05, 0, 0, 6.28); g.fill();
        g.fillStyle = p.c2; g.beginPath(); g.moveTo(-3, p.r * 1.02); g.lineTo(3, p.r * 1.02); g.lineTo(0, p.r * 1.2); g.fill(); break;
      case "ring": g.strokeStyle = p.c; g.lineWidth = 3 * p.z; g.beginPath(); g.arc(0, 0, p.r * .8, 0, 6.28); g.stroke(); break;
      case "tri": g.fillStyle = p.c; g.beginPath(); g.moveTo(0, -p.r); g.lineTo(p.r * .9, p.r * .7); g.lineTo(-p.r * .9, p.r * .7); g.closePath(); g.fill(); break;
      default: g.fillStyle = p.c; g.beginPath(); g.arc(0, 0, p.r * .45, 0, 6.28); g.fill();
    }
    g.restore();
  }

  function frame(now) {
    if (!running) return;
    requestAnimationFrame(frame);
    if (small && now - last < 32) return; // ~30 fps on phones
    if (W < 2 || H < 2 || W !== innerWidth || H !== innerHeight) { size(); if (W < 2 || H < 2) return; }
    const gap = now - (last || now), dt = Math.max(0, Math.min(3, gap / 16.7)); last = now;
    // a page that keeps missing frames (over ~4 s, while visible) can't afford the sky
    if (!since) since = now; frames++;
    if (now - since > 4000) { const avg = (now - since) / frames; slowN = avg > (small ? 48 : 40) ? slowN + 1 : 0; frames = 0; since = now; if (slowN >= 2) return goLite("slow frames"); }
    if (!Number.isFinite(pmx) || !Number.isFinite(pmy)) pmx = pmy = mx = my = 0;
    pmx += (mx - pmx) * .04; pmy += (my - pmy) * .04;
    if (tint) tintA += ((tint ? .9 : 0) - tintA) * .02;
    kick *= .94;
    try { draw(now, dt); } catch (e) { if (!api.err) api.err = String(e && e.stack || e) + " W=" + W + " H=" + H + " pmx=" + pmx; }
  }
  function draw(now, dt) {
    sky(now);
    g.globalCompositeOperation = "source-over";
    for (const p of items) {
      p.y += (p.vy - kick * 1.6 * p.z) * dt; p.rot += p.vr * dt;
      if (p.y < -60) Object.assign(p, piece(false));
      drawPiece(p, now);
    }
    if (!comet && Math.random() < .0006 * dt) comet = { x: rnd(W * .2, W), y: rnd(0, H * .35), vx: -rnd(7, 11), vy: rnd(2, 4), life: 70 };
    if (comet) {
      g.globalCompositeOperation = "lighter";
      const cg = g.createLinearGradient(comet.x, comet.y, comet.x - comet.vx * 14, comet.y - comet.vy * 14); cg.addColorStop(0, "rgba(255,255,255,.9)"); cg.addColorStop(1, "rgba(255,255,255,0)");
      g.strokeStyle = cg; g.lineWidth = 2.4; g.beginPath(); g.moveTo(comet.x, comet.y); g.lineTo(comet.x - comet.vx * 14, comet.y - comet.vy * 14); g.stroke();
      comet.x += comet.vx * dt; comet.y += comet.vy * dt; if (--comet.life <= 0) comet = null;
    }
    fx(dt);
  }
  // fireworks and sparkles on the top layer (above the page, never catching clicks)
  function fx(dt) {
    f.clearRect(0, 0, W, H);
    if (!rockets.length && !sparks.length) return;
    f.globalCompositeOperation = "lighter";
    rockets = rockets.filter(r => {
      r.x += r.vx * dt; r.y += r.vy * dt; r.vy += .12 * dt;
      f.fillStyle = r.c; f.beginPath(); f.arc(r.x, r.y, 2.6, 0, 6.28); f.fill();
      for (let i = 0; i < 2; i++) sparks.push({ x: r.x, y: r.y, vx: rnd(-.6, .6), vy: rnd(.3, 1.2), life: rnd(14, 24), max: 24, c: "#ffe7a8", r: 1.6, g: .02 });
      if (r.vy >= -1 || r.y <= r.ty) { explode(r.x, r.y, r.c); return false } return true;
    });
    sparks = sparks.filter(s => {
      s.x += s.vx * dt; s.y += s.vy * dt; s.vx *= .985; s.vy = s.vy * .985 + s.g * dt; s.life -= dt;
      const a = Math.max(0, s.life / s.max); f.globalAlpha = a; f.fillStyle = s.c;
      if (s.star) { star(f, s.x, s.y, s.r * (1 + a), 4, .3); f.fill(); } else { f.beginPath(); f.arc(s.x, s.y, s.r * (.6 + a * .6), 0, 6.28); f.fill(); }
      return s.life > 0;
    });
    f.globalAlpha = 1;
  }
  function explode(x, y, c) {
    const n = small ? 46 : 80, c2 = pick(PAL);
    for (let i = 0; i < n; i++) { const a = i / n * 6.28 + rnd(-.05, .05), sp = rnd(2.2, 5.4); sparks.push({ x, y, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp, life: rnd(40, 70), max: 70, c: i % 3 ? c : c2, r: rnd(1.6, 2.8), g: .05, star: i % 7 === 0 }); }
    if (sparks.length > 1400) sparks.splice(0, sparks.length - 1400);
  }

  const api = {
    // fireworks from the bottom (n rockets)
    burst(n = 3) { if (still.matches) return; for (let i = 0; i < n; i++) setTimeout(() => rockets.push({ x: rnd(W * .15, W * .85), y: H + 10, vx: rnd(-1.2, 1.2), vy: -rnd(9, 12.5) * Math.sqrt(H / 800), ty: rnd(H * .12, H * .42), c: pick(PAL) }), i * 260); },
    // a little sparkle around a point (or an element)
    pop(x, y, n = 18) { if (still.matches) return; if (x && x.getBoundingClientRect) { const r = x.getBoundingClientRect(); x = r.left + r.width / 2; y = r.top + r.height / 2; }
      for (let i = 0; i < n; i++) { const a = rnd(0, 6.28), sp = rnd(1.2, 3.6); sparks.push({ x, y, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp - 1, life: rnd(22, 40), max: 40, c: pick(PAL), r: rnd(2, 3.4), g: .06, star: Math.random() < .4 }); } },
    // everything floats up faster for a moment (a new step, a new player…)
    lift() { kick = 1; },
    // the game can switch lite mode on too (a slow connection)
    lite(why) { goLite(why || "game"); },
    isLite: () => lite,
    // a big celebration: fireworks and a rush of stars
    cheer() { api.burst(small ? 4 : 7); kick = 1.6; },
    // tint the sky with a color (or null for the usual sky)
    mood(c) { if (c && /^#[0-9a-f]{6}$/i.test(c)) { if (c !== tint) { tint = c; tintA = 0; } } else { tint = null; tintA = 0; } },
  };
  window.SAHRA_ART = api;

  let slowN = 0, frames = 0, since = 0;
  function start() { if (lite) { document.body && document.body.classList.add("lite"); return; } if (running || still.matches) return; running = true; last = 0; requestAnimationFrame(frame); }
  function stop() { running = false; }
  function paintStill() { size(); sky(0); for (const p of items) drawPiece(p, 0); }
  addEventListener("resize", () => { size(); if (still.matches) paintStill(); });
  addEventListener("pointermove", e => { if (e.pointerType === "mouse" && W > 1 && H > 1) { mx = (e.clientX / W - .5) * 2; my = (e.clientY / H - .5) * 2; } }, { passive: true });
  document.addEventListener("visibilitychange", () => { if (document.hidden) stop(); else { since = 0; frames = 0; start(); } });
  still.addEventListener && still.addEventListener("change", () => { if (still.matches) { stop(); paintStill(); } else start(); });
  const go = () => { size(); if (still.matches) paintStill(); else start(); };
  if (document.readyState === "loading") addEventListener("DOMContentLoaded", go); else go();
})();
