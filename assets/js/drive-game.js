/* Virtual test drive — a small top-down driving game.
   Car handling comes from window.DRIVE_GAME (built from each car's real specs). */
(function () {
    'use strict';

    var cfg = window.DRIVE_GAME;
    var stage = document.querySelector('[data-game]');
    if (!cfg || !stage || !cfg.cars.length) return;

    var canvas = stage.querySelector('canvas');
    var ctx = canvas.getContext('2d');
    var $ = function (sel) { return stage.querySelector(sel); };
    var LAPS = 3;
    var ROAD = 140;                 // road width in world units
    var KMH = 0.36;                 // km/h per world unit/second
    var WORLD = { w: 2700, h: 1900 };

    // ---------- Track: a closed loop smoothed with Catmull-Rom ----------
    var CONTROL = [
        [420, 1000], [380, 620], [560, 330], [930, 240], [1280, 400], [1520, 300], [1920, 260],
        [2230, 470], [2260, 820], [1960, 1010], [1600, 930], [1330, 1090], [1420, 1400],
        [1180, 1620], [760, 1600], [500, 1380]
    ];
    var track = buildTrack(CONTROL, 14);
    var N = track.length;
    var CHECKPOINTS = [Math.floor(N * 0.25), Math.floor(N * 0.5), Math.floor(N * 0.75)];
    var trees = buildTrees(150);

    function buildTrack(pts, steps) {
        var out = [];
        var n = pts.length;
        for (var i = 0; i < n; i++) {
            var p0 = pts[(i - 1 + n) % n], p1 = pts[i], p2 = pts[(i + 1) % n], p3 = pts[(i + 2) % n];
            for (var s = 0; s < steps; s++) {
                var t = s / steps, t2 = t * t, t3 = t2 * t;
                out.push({
                    x: 0.5 * ((2 * p1[0]) + (-p0[0] + p2[0]) * t + (2 * p0[0] - 5 * p1[0] + 4 * p2[0] - p3[0]) * t2 + (-p0[0] + 3 * p1[0] - 3 * p2[0] + p3[0]) * t3),
                    y: 0.5 * ((2 * p1[1]) + (-p0[1] + p2[1]) * t + (2 * p0[1] - 5 * p1[1] + 4 * p2[1] - p3[1]) * t2 + (-p0[1] + 3 * p1[1] - 3 * p2[1] + p3[1]) * t3)
                });
            }
        }
        return out;
    }

    // Deterministic "random" so the scenery is the same every time
    function rng(seed) { return function () { seed = (seed * 16807) % 2147483647; return (seed - 1) / 2147483646; }; }

    function buildTrees(count) {
        var r = rng(42), list = [];
        var tries = 0;
        while (list.length < count && tries < 5000) {
            tries++;
            var x = r() * WORLD.w, y = r() * WORLD.h;
            if (nearest(x, y, -1).d > ROAD * 0.5 + 70) list.push({ x: x, y: y, r: 16 + r() * 18 });
        }
        return list;
    }

    // Nearest point on the track to (x, y). Searches near `hint` when given.
    function nearest(x, y, hint) {
        var best = { d: Infinity, i: 0 };
        var from = 0, to = N;
        if (hint >= 0) { from = hint - 30; to = hint + 30; }
        for (var k = from; k < to; k++) {
            var i = ((k % N) + N) % N, j = (i + 1) % N;
            var ax = track[i].x, ay = track[i].y, bx = track[j].x, by = track[j].y;
            var dx = bx - ax, dy = by - ay, len2 = dx * dx + dy * dy;
            var t = len2 ? Math.max(0, Math.min(1, ((x - ax) * dx + (y - ay) * dy) / len2)) : 0;
            var px = ax + dx * t, py = ay + dy * t;
            var d = Math.hypot(x - px, y - py);
            if (d < best.d) best = { d: d, i: i };
        }
        return best;
    }

    // ---------- State ----------
    var car = null;            // selected car config
    var stats = null;
    var S = {};                // race state
    var keys = { up: false, down: false, left: false, right: false };
    var phase = 'menu';        // menu | countdown | race | paused | finished
    var cam = { x: 0, y: 0, z: 1 };
    var view = { w: 0, h: 0, dpr: 1 };
    var lastHud = 0;

    function selectCar(key) {
        car = cfg.cars.find(function (c) { return c.key === key; }) || cfg.cars[0];
        stats = car.stats;
        document.querySelectorAll('[data-car-key]').forEach(function (b) {
            var on = b.dataset.carKey === car.key;
            b.classList.toggle('is-active', on);
            b.setAttribute('aria-checked', on ? 'true' : 'false');
        });
        $('[data-start-car]').textContent = car.label;
        buildSwatches();
        resetRace();
        showOverlay('start');
        phase = 'menu';
    }

    function resetRace() {
        var a = Math.atan2(track[1].y - track[0].y, track[1].x - track[0].x);
        S = {
            x: track[N - 3].x, y: track[N - 3].y, a: a, vx: 0, vy: 0,
            idx: N - 3, lap: 1, nextCp: 0, lapStart: 0, raceStart: 0, now: 0,
            laps: [], best: null, braking: false, offroad: false, skids: [], countdown: 0, steerVis: 0
        };
        particles.length = 0;
        cam.x = S.x; cam.y = S.y;
        updateHud(true);
    }

    // ---------- Overlays & HUD ----------
    function showOverlay(name) {
        stage.querySelectorAll('[data-overlay]').forEach(function (o) { o.hidden = o.dataset.overlay !== name; });
        $('[data-hud]').hidden = name === 'start';
    }

    function fmt(ms) {
        if (ms == null) return '—';
        var m = Math.floor(ms / 60000), s = Math.floor((ms % 60000) / 1000), cs = Math.floor((ms % 1000) / 10);
        return m + ':' + String(s).padStart(2, '0') + '.' + String(cs).padStart(2, '0');
    }

    function forwardSpeed() { return S.vx * Math.cos(S.a) + S.vy * Math.sin(S.a); }

    function updateHud(force) {
        var t = performance.now();
        if (!force && t - lastHud < 80) return;
        lastHud = t;
        var v = forwardSpeed();
        var kmh = Math.round(Math.abs(v) * KMH);
        var gear = 'N';
        if (v < -5) gear = 'R';
        else if (v > 5) gear = Math.min(stats.gears, 1 + Math.floor((v / stats.top) * stats.gears));
        $('[data-hud-lap]').textContent = Math.min(S.lap, LAPS) + '/' + LAPS;
        $('[data-hud-time]').textContent = fmt(phase === 'race' ? S.now - S.raceStart : (S.laps.length ? S.laps.reduce(function (a, b) { return a + b; }, 0) : 0));
        $('[data-hud-best]').textContent = fmt(S.best);
        $('[data-hud-speed]').textContent = kmh;
        $('[data-hud-gear]').textContent = gear;
    }

    var toastTimer = null;
    function toast(text) {
        var el = $('[data-toast]');
        el.textContent = text;
        el.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { el.hidden = true; }, 1600);
    }

    // ---------- Race flow ----------
    function startCountdown() {
        resetRace();
        showOverlay(null);
        phase = 'countdown';
        S.countdown = 3.2;
        audio.start();
    }

    function finishRace() {
        phase = 'finished';
        audio.idle();
        var total = S.laps.reduce(function (a, b) { return a + b; }, 0);
        $('[data-finish-car]').textContent = car.label + (car.colourName ? ' · ' + car.colourName : '');
        $('[data-res-total]').textContent = fmt(total);
        $('[data-res-best]').textContent = fmt(S.best);
        $('[data-res-laps]').textContent = S.laps.map(fmt).join('  ·  ');
        $('[data-res-book]').href = car.book;
        $('[data-res-link]').href = car.link;
        var note = $('[data-res-note]');

        var isPb = saveLocalBest(car.label, S.best);
        note.textContent = isPb ? 'New personal best with this car!' : '';

        if (cfg.loggedIn) {
            fetch(cfg.saveUrl, {
                method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf || '' }, credentials: 'same-origin',
                body: JSON.stringify({ token: cfg.token, car_label: car.label, car_id: car.car_id, model_id: car.model_id, best_lap_ms: Math.round(S.best), total_ms: Math.round(total) })
            }).then(function (r) { return r.json(); }).then(function (res) {
                if (res.ok) note.textContent = (isPb ? 'New personal best! ' : '') + 'You are #' + res.rank + ' on the leaderboard.';
            }).catch(function () {});
        } else {
            note.innerHTML = (isPb ? 'New personal best! ' : '') + '<a href="login.php">Log in</a> to put your times on the leaderboard.';
        }
        showOverlay('finish');
    }

    function pause() {
        if (phase !== 'race' && phase !== 'countdown') return;
        S.pausedPhase = phase;
        S.pausedAt = performance.now();
        phase = 'paused';
        audio.idle();
        showOverlay('pause');
    }

    function resume() {
        if (phase !== 'paused') return;
        var gap = performance.now() - S.pausedAt;
        S.raceStart += gap; S.lapStart += gap;
        phase = S.pausedPhase;
        showOverlay(null);
        audio.start();
    }

    // ---------- Personal bests (this browser only) ----------
    function loadBests() {
        try { return JSON.parse(localStorage.getItem('driveGameBests') || '{}'); } catch (e) { return {}; }
    }
    function saveLocalBest(label, ms) {
        var bests = loadBests(), pb = false;
        if (!bests[label] || ms < bests[label]) { bests[label] = Math.round(ms); pb = true; }
        try { localStorage.setItem('driveGameBests', JSON.stringify(bests)); } catch (e) {}
        renderBests();
        return pb;
    }
    function renderBests() {
        var bests = loadBests(), list = document.querySelector('[data-my-bests]');
        var entries = Object.keys(bests).map(function (k) { return [k, bests[k]]; }).sort(function (a, b) { return a[1] - b[1]; });
        if (!entries.length) return;
        list.innerHTML = '';
        entries.slice(0, 8).forEach(function (e) {
            var li = document.createElement('li');
            var name = document.createElement('span'); name.textContent = e[0];
            var time = document.createElement('strong'); time.textContent = fmt(e[1]);
            li.appendChild(name); li.appendChild(time);
            list.appendChild(li);
        });
    }

    // ---------- Physics ----------
    function step(dt) {
        if (phase === 'countdown') {
            var before = Math.ceil(S.countdown);
            S.countdown -= dt;
            var cd = $('[data-countdown]');
            if (S.countdown > 0.2) {
                cd.hidden = false;
                cd.textContent = Math.max(1, Math.ceil(S.countdown - 0.2));
                if (Math.ceil(S.countdown) !== before) audio.beep(440);
            } else {
                cd.textContent = 'GO!';
                audio.beep(880);
                phase = 'race';
                S.raceStart = S.lapStart = performance.now();
                setTimeout(function () { cd.hidden = true; }, 600);
            }
            return;
        }
        if (phase !== 'race') return;

        S.now = performance.now();
        var fx = Math.cos(S.a), fy = Math.sin(S.a);       // forward
        var rx = -fy, ry = fx;                            // right
        var vF = S.vx * fx + S.vy * fy;
        var vL = S.vx * rx + S.vy * ry;

        var near = nearest(S.x, S.y, S.idx);
        S.idx = near.i;
        S.offroad = near.d > ROAD / 2;
        var top = S.offroad ? stats.top * 0.42 : stats.top;

        var steer = (keys.right ? 1 : 0) - (keys.left ? 1 : 0);
        S.steerVis += (steer - S.steerVis) * Math.min(1, dt * 10);
        S.braking = keys.down && vF > 10;

        if (keys.up) vF += stats.accel * dt * Math.max(0.15, 1 - vF / top);
        if (keys.down) {
            if (vF > 10) vF -= stats.brake * dt;
            else vF -= stats.accel * 0.45 * dt;           // reverse
        }
        vF = Math.max(-stats.top * 0.25, vF);
        vF -= vF * (S.offroad ? 1.6 : 0.35) * dt;         // rolling resistance
        if (vF > top) vF -= (vF - top) * 3 * dt;          // grass drags you down

        // Steering works better at moderate speed and reverses when going backwards
        var speedFactor = Math.max(-1, Math.min(1, vF / (stats.top * 0.22)));
        var highSpeedDamp = 1 - Math.min(0.45, Math.abs(vF) / stats.top * 0.45);
        S.a += steer * stats.turn * speedFactor * highSpeedDamp * dt;

        // Sideways grip (lower grip → more sliding)
        var grip = S.offroad ? stats.grip * 0.55 : stats.grip;
        vL *= Math.exp(-grip * dt);

        fx = Math.cos(S.a); fy = Math.sin(S.a); rx = -fy; ry = fx;
        S.vx = fx * vF + rx * vL;
        S.vy = fy * vF + ry * vL;
        S.x = Math.max(20, Math.min(WORLD.w - 20, S.x + S.vx * dt));
        S.y = Math.max(20, Math.min(WORLD.h - 20, S.y + S.vy * dt));

        // Skid marks when sliding hard or braking hard
        if (Math.abs(vL) > 90 || (S.braking && vF > stats.top * 0.5)) {
            S.skids.push({ x: S.x - fx * stats.size[0] * 0.4, y: S.y - fy * stats.size[0] * 0.4, a: S.a, w: stats.size[1] * 1.15 });
            if (S.skids.length > 700) S.skids.shift();
            if (Math.random() < 0.6) emit(S.x - fx * stats.size[0] * 0.5, S.y - fy * stats.size[0] * 0.5, 'smoke');
        }
        if (S.offroad && Math.abs(vF) > 80 && Math.random() < 0.7) emit(S.x - fx * stats.size[0] * 0.5, S.y - fy * stats.size[0] * 0.5, 'dust');

        // Checkpoints and laps
        if (S.nextCp < CHECKPOINTS.length && Math.abs(S.idx - CHECKPOINTS[S.nextCp]) < 8 && !S.offroadSkip) S.nextCp++;
        var crossedStart = S.prevIdx !== undefined && S.prevIdx > N - 15 && S.idx < 15;
        if (crossedStart && S.nextCp === CHECKPOINTS.length) {
            var lapMs = S.now - S.lapStart;
            S.laps.push(lapMs);
            if (S.best === null || lapMs < S.best) S.best = lapMs;
            S.lap++;
            S.nextCp = 0;
            S.lapStart = S.now;
            if (S.lap > LAPS) { finishRace(); return; }
            toast((S.lap === LAPS ? 'Final lap! ' : 'Lap ' + (S.lap - 1) + ': ') + fmt(lapMs));
            audio.beep(660);
        } else if (crossedStart && S.laps.length + S.nextCp > 0 && S.nextCp < CHECKPOINTS.length) {
            toast('Missed part of the track — lap not counted');
            S.nextCp = 0;
            S.lapStart = S.now;
        }
        S.prevIdx = S.idx;

        audio.update(Math.abs(vF) / stats.top, keys.up);
    }

    // ---------- Drawing ----------
    // The track and scenery are painted once onto a big off-screen canvas ("world"),
    // then each frame only the visible part is copied. That lets us use detailed textures.
    var world = document.createElement('canvas');
    var WS = 1;                         // world canvas scale (sharper on high-density screens)
    var particles = [];

    function resize() {
        view.dpr = Math.min(window.devicePixelRatio || 1, 2);
        view.w = stage.clientWidth;
        view.h = stage.clientHeight;
        canvas.width = Math.round(view.w * view.dpr);
        canvas.height = Math.round(view.h * view.dpr);
    }

    function noiseCanvas(size, base, dots, light, dark, seed) {
        var c = document.createElement('canvas'), x = c.getContext('2d'), r = rng(seed);
        c.width = c.height = size;
        x.fillStyle = base; x.fillRect(0, 0, size, size);
        for (var i = 0; i < dots; i++) {
            x.fillStyle = r() < 0.5 ? light : dark;
            var s = r() < 0.92 ? 1 + r() * 1.4 : 2 + r() * 3;
            x.fillRect(r() * size, r() * size, s, s);
        }
        return c;
    }

    function tracePathOn(c) {
        c.beginPath();
        c.moveTo(track[0].x, track[0].y);
        for (var i = 1; i < N; i++) c.lineTo(track[i].x, track[i].y);
        c.closePath();
    }

    function renderWorld() {
        WS = Math.min(view.dpr || 1, 1.25);
        world.width = Math.round(WORLD.w * WS);
        world.height = Math.round(WORLD.h * WS);
        var w = world.getContext('2d');
        w.setTransform(WS, 0, 0, WS, 0, 0);
        w.lineJoin = 'round';
        w.lineCap = 'round';

        // Grass: textured base + mowing stripes
        w.fillStyle = w.createPattern(noiseCanvas(220, '#5f8e3d', 2600, 'rgba(255,255,255,0.07)', 'rgba(0,40,0,0.16)', 7), 'repeat');
        w.fillRect(0, 0, WORLD.w, WORLD.h);
        w.save();
        w.rotate(-0.35);
        w.fillStyle = 'rgba(255,255,255,0.05)';
        for (var sx = -1200; sx < WORLD.w + 1200; sx += 180) w.fillRect(sx, -600, 90, WORLD.h + 1600);
        w.restore();

        // Worn grass along the track edge, then kerbs (with a dark lip), white edge line, asphalt
        tracePathOn(w); w.strokeStyle = 'rgba(90,80,45,0.22)'; w.lineWidth = ROAD + 70; w.stroke();
        tracePathOn(w); w.strokeStyle = 'rgba(0,0,0,0.35)'; w.lineWidth = ROAD + 30; w.stroke();
        tracePathOn(w); w.strokeStyle = '#f2f2f0'; w.lineWidth = ROAD + 26; w.stroke();
        w.lineCap = 'butt';
        w.setLineDash([24, 24]); tracePathOn(w); w.strokeStyle = '#cf1b22'; w.lineWidth = ROAD + 26; w.stroke(); w.setLineDash([]);
        w.lineCap = 'round';
        tracePathOn(w); w.strokeStyle = '#ececea'; w.lineWidth = ROAD + 2; w.stroke();
        var asphalt = w.createPattern(noiseCanvas(180, '#3b3f44', 5200, 'rgba(255,255,255,0.075)', 'rgba(0,0,0,0.22)', 11), 'repeat');
        tracePathOn(w); w.strokeStyle = asphalt; w.lineWidth = ROAD - 10; w.stroke();
        // Rubbered-in racing line and slight edge darkening
        tracePathOn(w); w.strokeStyle = 'rgba(0,0,0,0.13)'; w.lineWidth = 46; w.stroke();
        tracePathOn(w); w.strokeStyle = 'rgba(0,0,0,0.07)'; w.lineWidth = 90; w.stroke();
        // Centre line
        w.lineCap = 'butt';
        w.setLineDash([38, 34]); tracePathOn(w); w.strokeStyle = 'rgba(245,245,240,0.8)'; w.lineWidth = 3.5; w.stroke(); w.setLineDash([]);
        w.lineCap = 'round';

        // Start / finish: chequered band + starting grid boxes
        var p0 = track[0], p1 = track[1];
        var ang = Math.atan2(p1.y - p0.y, p1.x - p0.x);
        w.save();
        w.translate(p0.x, p0.y);
        w.rotate(ang);
        var sq = 9, cols = Math.ceil((ROAD - 10) / sq);
        for (var r = 0; r < 3; r++) for (var c = 0; c < cols; c++) {
            w.fillStyle = (r + c) % 2 ? '#141414' : '#f4f4f4';
            w.fillRect(-r * sq - 2, -(ROAD - 10) / 2 + c * sq, sq, Math.min(sq, (ROAD - 10) / 2 - (-(ROAD - 10) / 2 + c * sq) + (ROAD - 10) / 2));
        }
        w.strokeStyle = 'rgba(245,245,240,0.85)';
        w.lineWidth = 3;
        for (var g = 0; g < 4; g++) {
            var gx = -60 - g * 70, gy = g % 2 ? 22 : -22;
            w.beginPath(); w.moveTo(gx + 10, gy - 16); w.lineTo(gx, gy - 16); w.lineTo(gx, gy + 16); w.lineTo(gx + 10, gy + 16); w.stroke();
        }
        w.restore();

        // Grandstand beside the start straight
        var nx = -Math.sin(ang), ny = Math.cos(ang);
        var gsx = p0.x - nx * (ROAD / 2 + 120), gsy = p0.y - ny * (ROAD / 2 + 120);
        w.save();
        w.translate(gsx, gsy); w.rotate(ang);
        w.fillStyle = 'rgba(0,0,0,0.25)'; w.fillRect(-150 + 10, -34 + 12, 300, 68);
        w.fillStyle = '#d9dce0'; w.fillRect(-150, -34, 300, 68);
        for (var row = 0; row < 6; row++) { w.fillStyle = row % 2 ? '#b9bec5' : '#c9cdd3'; w.fillRect(-146, -30 + row * 10.5, 292, 9); }
        w.fillStyle = '#cf1b22'; w.fillRect(-150, -34, 300, 6);
        w.restore();

        // Trees: soft shadow + shaded canopy
        trees.forEach(function (t) {
            var sh = w.createRadialGradient(t.x + 10, t.y + 12, t.r * 0.2, t.x + 10, t.y + 12, t.r * 1.25);
            sh.addColorStop(0, 'rgba(0,0,0,0.32)'); sh.addColorStop(1, 'rgba(0,0,0,0)');
            w.fillStyle = sh; w.beginPath(); w.arc(t.x + 10, t.y + 12, t.r * 1.25, 0, Math.PI * 2); w.fill();
            var cg = w.createRadialGradient(t.x - t.r * 0.35, t.y - t.r * 0.35, t.r * 0.1, t.x, t.y, t.r);
            cg.addColorStop(0, '#5e9a4a'); cg.addColorStop(0.6, '#3a6e32'); cg.addColorStop(1, '#25501f');
            w.fillStyle = cg; w.beginPath(); w.arc(t.x, t.y, t.r, 0, Math.PI * 2); w.fill();
        });

        // Edge of the map
        w.strokeStyle = 'rgba(0,0,0,0.3)'; w.lineWidth = 10; w.strokeRect(0, 0, WORLD.w, WORLD.h);
    }

    function draw() {
        var speed = Math.hypot(S.vx, S.vy);
        var baseZoom = Math.max(0.72, Math.min(1.3, view.w / 880));
        var targetZoom = baseZoom * (1 - Math.min(0.2, speed / stats.top * 0.2));
        cam.z += (targetZoom - cam.z) * 0.05;
        var lookX = S.x + S.vx * 0.35, lookY = S.y + S.vy * 0.35;
        cam.x += (lookX - cam.x) * 0.12;
        cam.y += (lookY - cam.y) * 0.12;

        ctx.setTransform(view.dpr, 0, 0, view.dpr, 0, 0);
        ctx.fillStyle = '#4f7a33';
        ctx.fillRect(0, 0, view.w, view.h);

        ctx.save();
        ctx.translate(view.w / 2, view.h / 2);
        ctx.scale(cam.z, cam.z);
        ctx.translate(-cam.x, -cam.y);

        // Copy only the visible part of the pre-painted world
        var vw = view.w / cam.z, vh = view.h / cam.z;
        var sx = Math.max(0, cam.x - vw / 2 - 4), sy = Math.max(0, cam.y - vh / 2 - 4);
        var ex = Math.min(WORLD.w, cam.x + vw / 2 + 4), ey = Math.min(WORLD.h, cam.y + vh / 2 + 4);
        if (ex > sx && ey > sy) ctx.drawImage(world, sx * WS, sy * WS, (ex - sx) * WS, (ey - sy) * WS, sx, sy, ex - sx, ey - sy);

        // Skid marks
        ctx.fillStyle = 'rgba(15,15,15,0.2)';
        S.skids.forEach(function (k) {
            ctx.save(); ctx.translate(k.x, k.y); ctx.rotate(k.a);
            ctx.fillRect(-3, -k.w / 2, 6, 4.5);
            ctx.fillRect(-3, k.w / 2 - 4.5, 6, 4.5);
            ctx.restore();
        });

        drawParticles(false);
        drawCar();
        drawParticles(true);
        ctx.restore();

        // Soft vignette
        var vg = ctx.createRadialGradient(view.w / 2, view.h / 2, Math.min(view.w, view.h) * 0.35, view.w / 2, view.h / 2, Math.max(view.w, view.h) * 0.75);
        vg.addColorStop(0, 'rgba(0,0,0,0)'); vg.addColorStop(1, 'rgba(0,0,0,0.28)');
        ctx.fillStyle = vg; ctx.fillRect(0, 0, view.w, view.h);

        drawMinimap();
    }

    // ---------- Smoke and dust ----------
    function emit(x, y, kind) {
        if (particles.length > 160) particles.shift();
        var dust = kind === 'dust';
        particles.push({
            x: x + (Math.random() - 0.5) * 6, y: y + (Math.random() - 0.5) * 6,
            vx: (Math.random() - 0.5) * 30, vy: (Math.random() - 0.5) * 30,
            life: 0, max: dust ? 0.7 : 1.1, r: dust ? 6 : 7, grow: dust ? 26 : 34,
            color: dust ? '150,128,86' : '225,225,225', above: !dust
        });
    }
    function updateParticles(dt) {
        for (var i = particles.length - 1; i >= 0; i--) {
            var p = particles[i];
            p.life += dt; p.x += p.vx * dt; p.y += p.vy * dt; p.vx *= 0.96; p.vy *= 0.96;
            if (p.life > p.max) particles.splice(i, 1);
        }
    }
    function drawParticles(above) {
        particles.forEach(function (p) {
            if (p.above !== above) return;
            var t = p.life / p.max;
            ctx.fillStyle = 'rgba(' + p.color + ',' + (0.35 * (1 - t)).toFixed(3) + ')';
            ctx.beginPath(); ctx.arc(p.x, p.y, p.r + p.grow * t, 0, Math.PI * 2); ctx.fill();
        });
    }

    // ---------- The car (seen from above) ----------
    function shade(hex, amt) {
        var n = parseInt((hex || '#888888').slice(1), 16);
        var r = Math.max(0, Math.min(255, (n >> 16) + amt)), g = Math.max(0, Math.min(255, ((n >> 8) & 255) + amt)), b = Math.max(0, Math.min(255, (n & 255) + amt));
        return 'rgb(' + r + ',' + g + ',' + b + ')';
    }
    function lum(hex) { var n = parseInt((hex || '#888888').slice(1), 16); return (0.299 * (n >> 16) + 0.587 * ((n >> 8) & 255) + 0.114 * (n & 255)) / 255; }

    // Glasshouse proportions by body type: [windscreen front, roof front, roof back, rear window back] as fractions of length (front = +0.5)
    var CABIN = {
        sedan: [0.2, 0.06, -0.22, -0.33], wagon: [0.22, 0.09, -0.38, -0.45], hatchback: [0.2, 0.06, -0.3, -0.42],
        suv: [0.25, 0.13, -0.38, -0.46], van: [0.36, 0.24, -0.42, -0.47], coupe: [0.12, -0.01, -0.22, -0.33],
        convertible: [0.12, -0.01, -0.22, -0.33], truck: [0.24, 0.11, -0.08, -0.13]
    };

    function bodyPath(L, W, nose, tail) {
        var x0 = -L / 2, x1 = L / 2, y0 = -W / 2, y1 = W / 2;
        ctx.beginPath();
        ctx.moveTo(x0 + tail, y0);
        ctx.lineTo(x1 - nose, y0 + 1);
        ctx.quadraticCurveTo(x1, y0 + 1, x1, y0 + nose * 0.9);
        ctx.lineTo(x1, y1 - nose * 0.9);
        ctx.quadraticCurveTo(x1, y1 - 1, x1 - nose, y1 - 1);
        ctx.lineTo(x0 + tail, y1);
        ctx.quadraticCurveTo(x0, y1, x0, y1 - tail);
        ctx.lineTo(x0, y0 + tail);
        ctx.quadraticCurveTo(x0, y0, x0 + tail, y0);
        ctx.closePath();
    }

    function drawCar() {
        var spr = sprites[spriteKey()];
        if (spr) { drawSprite(spr); return; }
        var type = CABIN[car.body] ? car.body : 'sedan';
        var cab = CABIN[type];
        var L = stats.size[0] * 1.3, W = stats.size[1] * 1.32;
        var paint = car.paint || car.color, roofPaint = car.roof || paint;
        var light = lum(paint) > 0.6;

        ctx.save();
        ctx.translate(S.x, S.y);
        ctx.rotate(S.a);

        // Tyres (front pair turns with the steering)
        var tl = L * 0.17, tw = W * 0.2;
        [[L * 0.31, 1], [-L * 0.3, 0]].forEach(function (ax) {
            [-1, 1].forEach(function (side) {
                ctx.save();
                ctx.translate(ax[0], side * (W / 2 - tw * 0.32));
                if (ax[1]) ctx.rotate((S.steerVis || 0) * 0.45);
                ctx.fillStyle = '#121212';
                ctx.fillRect(-tl / 2, -tw / 2, tl, tw);
                ctx.fillStyle = '#3a3a3a';
                ctx.fillRect(-tl / 2 + 2, -tw / 2 + 1, tl - 4, 1.5);
                ctx.restore();
            });
        });

        // Body with soft drop shadow
        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,0.5)';
        ctx.shadowBlur = 10 * view.dpr * cam.z;
        ctx.shadowOffsetX = 3 * view.dpr * cam.z;
        ctx.shadowOffsetY = 5 * view.dpr * cam.z;
        var nose = type === 'van' ? W * 0.22 : W * 0.3, tail = type === 'truck' || type === 'van' ? W * 0.12 : W * 0.22;
        bodyPath(L, W, nose, tail);
        var g = ctx.createLinearGradient(0, -W / 2, 0, W / 2);
        g.addColorStop(0, shade(paint, -75)); g.addColorStop(0.16, shade(paint, -12)); g.addColorStop(0.45, shade(paint, light ? 8 : 38));
        g.addColorStop(0.55, shade(paint, light ? 8 : 38)); g.addColorStop(0.84, shade(paint, -12)); g.addColorStop(1, shade(paint, -75));
        ctx.fillStyle = g;
        ctx.fill();
        ctx.restore();
        bodyPath(L, W, nose, tail);
        ctx.strokeStyle = shade(paint, -95); ctx.lineWidth = 0.8; ctx.stroke();

        // Bonnet creases
        ctx.strokeStyle = shade(paint, -30); ctx.lineWidth = 0.7;
        ctx.beginPath(); ctx.moveTo(L * 0.46, -W * 0.18); ctx.quadraticCurveTo(L * 0.34, -W * 0.22, cab[0] * L, -W * 0.26); ctx.stroke();
        ctx.beginPath(); ctx.moveTo(L * 0.46, W * 0.18); ctx.quadraticCurveTo(L * 0.34, W * 0.22, cab[0] * L, W * 0.26); ctx.stroke();

        var gw = W * 0.78;           // glasshouse width
        var gwRoof = W * 0.66;
        // Windscreen
        var ws = ctx.createLinearGradient(cab[0] * L, 0, cab[1] * L, 0);
        ws.addColorStop(0, '#2e3b4b'); ws.addColorStop(1, '#121922');
        ctx.fillStyle = ws;
        ctx.beginPath();
        ctx.moveTo(cab[0] * L, -gw / 2 + 1); ctx.quadraticCurveTo(cab[0] * L + 3, 0, cab[0] * L, gw / 2 - 1);
        ctx.lineTo(cab[1] * L, gwRoof / 2); ctx.lineTo(cab[1] * L, -gwRoof / 2); ctx.closePath(); ctx.fill();
        ctx.strokeStyle = 'rgba(255,255,255,0.35)'; ctx.lineWidth = 1.2;
        ctx.beginPath(); ctx.moveTo(cab[0] * L - 2, -gw * 0.3); ctx.lineTo(cab[1] * L + 2, -gwRoof * 0.05); ctx.stroke();

        // Side windows
        ctx.fillStyle = '#18202a';
        ctx.fillRect(cab[2] * L, -gw / 2, (cab[1] - cab[2]) * L, (gw - gwRoof) / 2 + 0.6);
        ctx.fillRect(cab[2] * L, gwRoof / 2 - 0.6, (cab[1] - cab[2]) * L, (gw - gwRoof) / 2 + 0.6);

        // Roof (second colour for two-tone paint)
        var rg = ctx.createLinearGradient(0, -gwRoof / 2, 0, gwRoof / 2);
        rg.addColorStop(0, shade(roofPaint, -30)); rg.addColorStop(0.5, shade(roofPaint, lum(roofPaint) > 0.6 ? 10 : 30)); rg.addColorStop(1, shade(roofPaint, -30));
        ctx.fillStyle = rg;
        ctx.beginPath();
        ctx.moveTo(cab[1] * L, -gwRoof / 2); ctx.lineTo(cab[2] * L, -gwRoof / 2 + 1);
        ctx.lineTo(cab[2] * L, gwRoof / 2 - 1); ctx.lineTo(cab[1] * L, gwRoof / 2); ctx.closePath(); ctx.fill();
        if (type === 'suv' || type === 'wagon' || type === 'van') {
            ctx.strokeStyle = '#1d1d1d'; ctx.lineWidth = 1.4;
            ctx.beginPath(); ctx.moveTo(cab[1] * L - 2, -gwRoof * 0.42); ctx.lineTo(cab[2] * L + 2, -gwRoof * 0.42); ctx.stroke();
            ctx.beginPath(); ctx.moveTo(cab[1] * L - 2, gwRoof * 0.42); ctx.lineTo(cab[2] * L + 2, gwRoof * 0.42); ctx.stroke();
        }
        if (type === 'convertible') { ctx.fillStyle = '#2a2420'; ctx.fillRect(cab[2] * L, -gwRoof / 2 + 1, (cab[1] - cab[2]) * L, gwRoof - 2); }

        // Rear window
        ctx.fillStyle = '#1a222d';
        ctx.beginPath();
        ctx.moveTo(cab[2] * L, -gwRoof / 2 + 1); ctx.lineTo(cab[3] * L, -gw * 0.42);
        ctx.lineTo(cab[3] * L, gw * 0.42); ctx.lineTo(cab[2] * L, gwRoof / 2 - 1); ctx.closePath(); ctx.fill();

        // Pickup bed
        if (type === 'truck') {
            ctx.fillStyle = '#2b2d30';
            ctx.fillRect(-L * 0.47, -W * 0.4, L * 0.31, W * 0.8);
            ctx.strokeStyle = '#3e4146'; ctx.lineWidth = 1;
            for (var rb = 1; rb < 5; rb++) { ctx.beginPath(); ctx.moveTo(-L * 0.47 + 2, -W * 0.4 + rb * W * 0.16); ctx.lineTo(-L * 0.17, -W * 0.4 + rb * W * 0.16); ctx.stroke(); }
        }

        // Mirrors
        ctx.fillStyle = shade(paint, -40);
        ctx.beginPath(); ctx.ellipse(cab[0] * L - L * 0.04, -W / 2 - 1.5, 3.2, 2, 0, 0, Math.PI * 2); ctx.fill();
        ctx.beginPath(); ctx.ellipse(cab[0] * L - L * 0.04, W / 2 + 1.5, 3.2, 2, 0, 0, Math.PI * 2); ctx.fill();

        // Headlights
        ctx.fillStyle = '#f7f4e3';
        ctx.beginPath(); ctx.ellipse(L / 2 - 3, -W / 2 + W * 0.17, 2.4, W * 0.11, 0, 0, Math.PI * 2); ctx.fill();
        ctx.beginPath(); ctx.ellipse(L / 2 - 3, W / 2 - W * 0.17, 2.4, W * 0.11, 0, 0, Math.PI * 2); ctx.fill();
        // Tail lights (glow when braking)
        ctx.save();
        if (S.braking) { ctx.shadowColor = 'rgba(255,30,30,0.95)'; ctx.shadowBlur = 14 * view.dpr * cam.z; }
        ctx.fillStyle = S.braking ? '#ff2b2b' : '#8e1414';
        ctx.fillRect(-L / 2, -W / 2 + W * 0.08, 2.6, W * 0.2);
        ctx.fillRect(-L / 2, W / 2 - W * 0.28, 2.6, W * 0.2);
        ctx.restore();

        ctx.restore();
    }

    // The real car seen from above (a snapshot of its 3D model), turned with the car.
    function drawSprite(spr) {
        var L = stats.size[0] * 1.45, W = L * spr.height / spr.width;
        ctx.save();
        ctx.translate(S.x, S.y);
        ctx.rotate(S.a);
        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,0.5)';
        ctx.shadowBlur = 10 * view.dpr * cam.z;
        ctx.shadowOffsetX = 3 * view.dpr * cam.z;
        ctx.shadowOffsetY = 5 * view.dpr * cam.z;
        ctx.drawImage(spr, -L / 2, -W / 2, L, W);
        ctx.restore();
        if (S.braking) {   // brake lights glow at the back
            ctx.save();
            ctx.shadowColor = 'rgba(255,30,30,0.95)'; ctx.shadowBlur = 14 * view.dpr * cam.z;
            ctx.fillStyle = '#ff2b2b';
            ctx.fillRect(-L / 2, -W / 2 + W * 0.1, 2.2, W * 0.18);
            ctx.fillRect(-L / 2, W / 2 - W * 0.28, 2.2, W * 0.18);
            ctx.restore();
        }
        ctx.restore();
    }

    // ---------- Top-down snapshots of the 3D models ----------
    var sprites = {}, topViewer = null, topSrc = null, topReady = false, snapTimer = null;
    function spriteKey() { return car.key + '|' + (car.paint || '') + '|' + (car.roof || ''); }

    function makeSprite() {
        if (!allow3d) return;   // phones: only after the player chose to load the 3D model
        if (!car.glb || !window.customElements || sprites[spriteKey()]) return;
        if (!topViewer) {
            topViewer = document.createElement('model-viewer');
            topViewer.setAttribute('aria-hidden', 'true');
            topViewer.setAttribute('camera-orbit', '0deg 0deg 105%');
            topViewer.setAttribute('min-camera-orbit', 'auto 0deg auto');
            topViewer.setAttribute('field-of-view', '12deg');
            topViewer.setAttribute('environment-image', 'neutral');
            topViewer.setAttribute('exposure', '1.1');
            topViewer.setAttribute('interaction-prompt', 'none');
            // Must be on screen for model-viewer to draw it, so it sits invisibly behind the page
            topViewer.style.cssText = 'position:fixed;left:0;top:0;width:360px;height:360px;opacity:0;pointer-events:none;z-index:-1;';
            document.body.appendChild(topViewer);
            topViewer.addEventListener('load', function () { topReady = true; makeSprite(); });
        }
        if (topSrc !== car.glb) { topSrc = car.glb; topReady = false; topViewer.src = car.glb; return; }
        if (!topReady || !topViewer.model) return;
        var key = spriteKey(), forCar = car;
        var map = car.matMap || {}, names = Object.keys(map);
        topViewer.model.materials.forEach(function (m) {
            var part = names.length ? map[m.name] : null;
            if (part === 'Paint') m.pbrMetallicRoughness.setBaseColorFactor(car.paint);
            if (part === 'Roof') m.pbrMetallicRoughness.setBaseColorFactor(car.roof || car.paint);
        });
        clearTimeout(snapTimer);
        snapTimer = setTimeout(function () {
            if (car !== forCar || spriteKey() !== key) return;
            var img = new Image();
            img.onload = function () { var c = cropSprite(img); if (c) sprites[key] = c; };
            img.src = topViewer.toDataURL('image/png');
        }, 350);
    }

    // Trim the empty space and turn the picture so the front of the car points right (the way the car drives).
    function cropSprite(img) {
        var w = img.width, h = img.height, c = document.createElement('canvas');
        c.width = w; c.height = h;
        var x = c.getContext('2d');
        x.drawImage(img, 0, 0);
        var d = x.getImageData(0, 0, w, h).data, x0 = w, y0 = h, x1 = -1, y1 = -1;
        for (var y = 0; y < h; y++) for (var i = 0; i < w; i++) {
            if (d[(y * w + i) * 4 + 3] > 20) { if (i < x0) x0 = i; if (i > x1) x1 = i; if (y < y0) y0 = y; if (y > y1) y1 = y; }
        }
        if (x1 < 0) return null;
        var cw = x1 - x0 + 1, ch = y1 - y0 + 1, out = document.createElement('canvas');
        // Seen from above the front of the car faces the bottom of the picture: turn it a quarter to the left
        out.width = ch; out.height = cw;
        var o = out.getContext('2d');
        o.translate(0, cw);
        o.rotate(-Math.PI / 2);
        o.drawImage(c, x0, y0, cw, ch, 0, 0, cw, ch);
        return out;
    }

    function drawMinimap() {
        var mw = Math.min(170, view.w * 0.28), mh = mw * WORLD.h / WORLD.w, pad = 12;
        var ox = view.w - mw - pad, oy = view.h - mh - pad - (stage.classList.contains('has-touch') ? 96 : 0);
        var s = mw / WORLD.w;
        ctx.setTransform(view.dpr, 0, 0, view.dpr, 0, 0);
        ctx.fillStyle = 'rgba(11,15,25,0.6)';
        ctx.fillRect(ox - 6, oy - 6, mw + 12, mh + 12);
        ctx.beginPath();
        ctx.moveTo(ox + track[0].x * s, oy + track[0].y * s);
        for (var i = 1; i < N; i++) ctx.lineTo(ox + track[i].x * s, oy + track[i].y * s);
        ctx.closePath();
        ctx.strokeStyle = '#d9dde3'; ctx.lineWidth = 3; ctx.stroke();
        ctx.fillStyle = '#E0101E';
        ctx.beginPath(); ctx.arc(ox + S.x * s, oy + S.y * s, 4, 0, Math.PI * 2); ctx.fill();
    }

    // ---------- Colour picker (start screen) ----------
    function carSvg(hex, hex2, tall) {
        var body = /^#[0-9a-f]{6}$/i.test(hex) ? hex : '#cccccc';
        var roof = hex2 && /^#[0-9a-f]{6}$/i.test(hex2) ? hex2 : body;
        var P = tall ? {
            shell: 'M78 236 Q74 200 112 190 L214 176 Q258 120 330 106 L536 100 Q600 100 640 150 L708 166 Q744 176 746 214 L748 250 Q748 266 732 266 L692 266 A64 64 0 0 0 564 266 L266 266 A64 64 0 0 0 138 266 L94 266 Q78 266 78 250 Z',
            roof: 'M300 112 Q318 106 340 105 L536 100 Q584 100 616 124 L606 128 L320 128 Z',
            w1: 'M240 174 Q276 128 336 120 L424 118 L424 174 Z', w2: 'M436 118 L530 116 Q574 118 606 158 L436 174 Z', y: 266
        } : {
            shell: 'M70 240 Q66 212 104 204 L230 190 Q290 140 360 132 L510 130 Q570 132 622 176 L716 190 Q748 196 750 224 L752 252 Q752 268 736 268 L690 268 A62 62 0 0 0 566 268 L262 268 A62 62 0 0 0 138 268 L86 268 Q70 268 70 254 Z',
            roof: 'M330 138 Q346 133 362 132 L510 130 Q548 131 580 150 L572 154 L344 154 Z',
            w1: 'M260 188 Q300 146 360 140 L432 139 L432 188 Z', w2: 'M444 139 L508 138 Q550 140 590 180 L444 188 Z', y: 268
        };
        var wheel = function (cx) { return '<circle cx="' + cx + '" cy="' + P.y + '" r="52" fill="#141414"/><circle cx="' + cx + '" cy="' + P.y + '" r="31" fill="#3a3d42"/><circle cx="' + cx + '" cy="' + P.y + '" r="12" fill="#1c1d20"/>'; };
        return '<svg class="car-svg" viewBox="0 0 820 340" xmlns="http://www.w3.org/2000/svg">'
            + '<defs><linearGradient id="gp" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fff" stop-opacity=".35"/><stop offset=".45" stop-color="#fff" stop-opacity="0"/><stop offset="1" stop-color="#000" stop-opacity=".18"/></linearGradient></defs>'
            + '<ellipse cx="412" cy="' + (P.y + 44) + '" rx="350" ry="16" fill="rgba(0,0,0,0.16)"/>'
            + '<path d="' + P.shell + '" fill="' + body + '" stroke="rgba(0,0,0,0.18)" stroke-width="2"/>'
            + '<path d="' + P.shell + '" fill="url(#gp)"/>'
            + '<path d="' + P.roof + '" fill="' + roof + '"/>'
            + '<path d="' + P.w1 + '" fill="#1b222c"/><path d="' + P.w2 + '" fill="#1b222c"/>'
            + wheel(202) + wheel(628) + '</svg>';
    }

    // Start-panel preview: the real 3D model (repainted in the chosen colour), else the car's photo, else a drawing.
    var viewer = null, viewerSrc = null, viewerReady = false;
    function paintViewer() {
        if (!viewer || !viewerReady || !viewer.model) return;
        var map = car.matMap || {}, names = Object.keys(map);
        viewer.model.materials.forEach(function (m) {
            var part = names.length ? map[m.name] : (m.name === 'Paint' || m.name === 'Roof' ? m.name : null);
            if (part === 'Paint') m.pbrMetallicRoughness.setBaseColorFactor(car.paint);
            if (part === 'Roof') m.pbrMetallicRoughness.setBaseColorFactor(car.roof || car.paint);
        });
    }
    // 3D downloads by itself only on a computer with a normal connection; on phones,
    // slow networks or "data saver" the photo shows with a "View in 3D (size)" button.
    var conn = navigator.connection || {};
    var allow3d = window.matchMedia('(pointer: fine) and (min-width: 900px)').matches && !conn.saveData && !/(^|-)2g|3g/.test(conn.effectiveType || '');
    function showPreview(c) {
        var box = $('[data-preview]'), credit = $('[data-preview-credit]');
        var tall = ['suv', 'truck', 'van', 'wagon'].indexOf(car.body) !== -1;
        credit.hidden = !(car.glb && car.credit);
        credit.innerHTML = car.glb && car.credit ? car.credit : '';
        if (car.glb && !allow3d && car.img) {
            box.classList.remove('is-3d', 'is-loading');
            box.classList.add('has-load-btn');
            box.innerHTML = '';
            var ph = document.createElement('img'); ph.src = car.img; ph.alt = '';
            var btn = document.createElement('button');
            btn.type = 'button'; btn.className = 'btn btn-secondary btn-sm game-load-3d';
            btn.textContent = 'View in 3D' + (car.glbMb ? ' (' + car.glbMb + ' MB)' : '');
            btn.addEventListener('click', function () { allow3d = true; box.classList.remove('has-load-btn'); showPreview(c); makeSprite(); });
            box.appendChild(ph); box.appendChild(btn);
            return;
        }
        box.classList.remove('has-load-btn');
        if (car.glb && window.customElements) {
            if (!viewer) {
                viewer = document.createElement('model-viewer');
                ['camera-controls', 'disable-zoom', 'disable-pan'].forEach(function (a) { viewer.setAttribute(a, ''); });
                viewer.setAttribute('touch-action', 'pan-y');
                viewer.setAttribute('interaction-prompt', 'none');
                viewer.setAttribute('camera-orbit', '142deg 78deg 85%');
                viewer.setAttribute('field-of-view', '26deg');
                viewer.setAttribute('environment-image', 'neutral');
                viewer.setAttribute('shadow-intensity', '1');
                viewer.setAttribute('auto-rotate', '');
                viewer.setAttribute('rotation-per-second', '18deg');
                viewer.addEventListener('load', function () { viewerReady = true; box.classList.remove('is-loading'); paintViewer(); });
            }
            if (viewer.parentNode !== box) { box.innerHTML = ''; box.appendChild(viewer); }
            if (viewerSrc !== car.glb) {
                viewerSrc = car.glb;
                viewerReady = false;
                box.classList.add('is-loading');
                viewer.setAttribute('alt', '3D model of the ' + car.label);
                viewer.src = car.glb;
            }
            box.classList.add('is-3d');
            paintViewer();
            return;
        }
        box.classList.remove('is-3d', 'is-loading');
        if (car.img) {
            box.innerHTML = '';
            var img = document.createElement('img');
            img.src = car.img; img.alt = '';
            box.appendChild(img);
        } else {
            box.innerHTML = carSvg(c.hex, c.hex2, tall);
        }
    }

    var chosenColour = {};
    function buildSwatches() {
        var wrap = $('[data-game-swatches]');
        var list = car.colors && car.colors.length ? car.colors : [{ name: 'Standard', hex: car.color, hex2: null }];
        wrap.innerHTML = '';
        list.forEach(function (c, i) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'swatch';
            b.setAttribute('role', 'radio');
            b.setAttribute('aria-label', c.name);
            b.title = c.name;
            var dot = document.createElement('span');
            dot.className = 'swatch-dot';
            dot.style.background = c.hex2 ? 'linear-gradient(180deg,' + c.hex2 + ' 0 50%,' + c.hex + ' 50% 100%)' : c.hex;
            dot.innerHTML = '<svg class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5L20 7"/></svg>';
            b.appendChild(dot);
            b.addEventListener('click', function () { applyColour(i); });
            wrap.appendChild(b);
        });
        wrap.onkeydown = function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
            var n = list.length, cur = chosenColour[car.key] || 0;
            applyColour((cur + (e.key === 'ArrowRight' ? 1 : n - 1)) % n);
            wrap.children[chosenColour[car.key]].focus();
            e.preventDefault();
        };
        applyColour(chosenColour[car.key] != null ? chosenColour[car.key] : (car.colorIndex || 0));
    }

    function applyColour(i) {
        var list = car.colors && car.colors.length ? car.colors : [{ name: 'Standard', hex: car.color, hex2: null }];
        var c = list[i] || list[0];
        chosenColour[car.key] = list.indexOf(c);
        car.paint = c.hex;
        car.roof = c.hex2 || null;
        car.colourName = c.name;
        showPreview(c);
        makeSprite();
        $('[data-colour-name]').textContent = c.name;
        Array.prototype.forEach.call($('[data-game-swatches]').children, function (b, k) {
            var on = k === chosenColour[car.key];
            b.classList.toggle('is-active', on);
            b.setAttribute('aria-checked', on ? 'true' : 'false');
        });
    }

    // ---------- Engine sound (optional) ----------
    var audio = (function () {
        var ac = null, osc = null, gain = null, filt = null;
        var on = false;
        try { on = localStorage.getItem('driveGameSound') === '1'; } catch (e) {}
        function label() { stage.querySelector('[data-sound-label]').textContent = on ? '🔊' : '🔇'; }
        function ensure() {
            if (ac || !on) return;
            var AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) return;
            ac = new AC();
            osc = ac.createOscillator(); osc.type = 'sawtooth';
            filt = ac.createBiquadFilter(); filt.type = 'lowpass'; filt.frequency.value = 700;
            gain = ac.createGain(); gain.gain.value = 0;
            osc.connect(filt); filt.connect(gain); gain.connect(ac.destination);
            osc.start();
        }
        label();
        return {
            toggle: function () {
                on = !on;
                try { localStorage.setItem('driveGameSound', on ? '1' : '0'); } catch (e) {}
                label();
                if (on) { ensure(); if (phase === 'race') this.start(); } else this.idle();
            },
            start: function () { ensure(); if (ac && ac.state === 'suspended') ac.resume(); },
            idle: function () { if (gain) gain.gain.setTargetAtTime(0, ac.currentTime, 0.05); },
            update: function (frac, throttle) {
                if (!ac || !on) return;
                var g = stats.gears, inGear = (frac * g) % 1;
                var rpm = 0.25 + 0.75 * (frac >= 0.999 ? 1 : inGear);
                osc.frequency.setTargetAtTime(45 + rpm * 140, ac.currentTime, 0.03);
                gain.gain.setTargetAtTime(throttle ? 0.05 : 0.025, ac.currentTime, 0.05);
            },
            beep: function (f) {
                if (!ac || !on) return;
                var o = ac.createOscillator(), g2 = ac.createGain();
                o.frequency.value = f; g2.gain.value = 0.08;
                o.connect(g2); g2.connect(ac.destination);
                o.start(); g2.gain.setTargetAtTime(0, ac.currentTime + 0.12, 0.03); o.stop(ac.currentTime + 0.3);
            }
        };
    })();

    // ---------- Input ----------
    var KEYMAP = { ArrowUp: 'up', KeyW: 'up', ArrowDown: 'down', KeyS: 'down', ArrowLeft: 'left', KeyA: 'left', ArrowRight: 'right', KeyD: 'right', Space: 'down' };
    function gameActive() { return phase === 'race' || phase === 'countdown'; }

    document.addEventListener('keydown', function (e) {
        var k = KEYMAP[e.code];
        if (k && gameActive()) { keys[k] = true; e.preventDefault(); }
        if (e.code === 'KeyP' || e.code === 'Escape') { if (phase === 'paused') resume(); else pause(); }
        if (e.code === 'KeyR' && phase !== 'menu') startCountdown();
        if (e.code === 'Enter' && phase === 'menu' && document.activeElement && document.activeElement.closest && document.activeElement.closest('[data-game]')) startCountdown();
    });
    document.addEventListener('keyup', function (e) { var k = KEYMAP[e.code]; if (k) keys[k] = false; });
    window.addEventListener('blur', function () { keys.up = keys.down = keys.left = keys.right = false; pause(); });
    document.addEventListener('visibilitychange', function () { if (document.hidden) pause(); });

    // Touch buttons
    var coarse = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
    if (coarse) { $('[data-touch]').hidden = false; stage.classList.add('has-touch'); }
    stage.querySelectorAll('[data-touch-key]').forEach(function (btn) {
        var k = btn.dataset.touchKey;
        var down = function (e) { keys[k] = true; btn.classList.add('is-down'); e.preventDefault(); };
        var up = function (e) { keys[k] = false; btn.classList.remove('is-down'); e.preventDefault(); };
        btn.addEventListener('pointerdown', down);
        btn.addEventListener('pointerup', up);
        btn.addEventListener('pointerleave', up);
        btn.addEventListener('pointercancel', up);
        btn.addEventListener('contextmenu', function (e) { e.preventDefault(); });
    });

    $('[data-start]').addEventListener('click', startCountdown);
    $('[data-resume]').addEventListener('click', resume);
    stage.querySelectorAll('[data-restart]').forEach(function (b) { b.addEventListener('click', startCountdown); });
    $('[data-pause]').addEventListener('click', function () { if (phase === 'paused') resume(); else pause(); });
    $('[data-sound]').addEventListener('click', function () { audio.toggle(); });

    document.querySelectorAll('[data-car-key]').forEach(function (b) {
        b.addEventListener('click', function () {
            if (gameActive() && !confirm('Switch car and restart the race?')) return;
            selectCar(b.dataset.carKey);
            stage.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    });

    // ---------- Main loop ----------
    var last = performance.now();
    function frame(t) {
        var dt = Math.min(1 / 30, (t - last) / 1000);
        last = t;
        step(dt);
        updateParticles(dt);
        draw();
        updateHud(false);
        requestAnimationFrame(frame);
    }

    if (window.ResizeObserver) new ResizeObserver(resize).observe(stage);
    window.addEventListener('resize', resize);
    resize();
    renderWorld();
    selectCar(cfg.selected);
    renderBests();
    requestAnimationFrame(frame);

    // Exposed for automated checks only
    window.__driveGame = { pose: function () { return { x: S.x, y: S.y, a: S.a, speed: Math.hypot(S.vx, S.vy) }; }, state: function () { return { phase: phase, lap: S.lap, idx: S.idx, laps: S.laps.slice(), best: S.best, offroad: S.offroad }; }, track: track, keys: keys, start: startCountdown };
})();
