/* 3D virtual showroom: connects the option buttons to the 3D car (model-viewer) and the live price. */
(function () {
    'use strict';

    var cfg = window.SHOWROOM;
    var viewer = document.querySelector('[data-sr-viewer]');
    if (!cfg || !viewer) return;

    var $ = function (sel) { return document.querySelector(sel); };
    var state = { paint: 0, rims: 0, seats: 0, trim: 0 };
    var view = 'exterior';
    var mats = {};          // material name -> model-viewer material
    var ready = false;

    // Exterior camera, and the interior "look inside" camera (roof and glass become see-through)
    var EXTERIOR = { orbit: '35deg 75deg 88%', target: 'auto auto auto', fov: '30deg' };
    var FINISH = { gloss: [0.0, 0.35], metal: [1.0, 0.22], matte: [0.15, 0.8] };   // [metallic, roughness]
    var SEAT_FINISH = { gloss: [0.0, 0.42], metal: [0.0, 0.42], matte: [0.0, 0.88] };

    function money(n) {
        n = Math.round(Number(n) * 100) / 100;
        var whole = n % 1 === 0;
        return '₵' + n.toLocaleString('en-US', { minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: 2 });
    }

    // ---------- Applying choices to the 3D model ----------
    // Materials that make up a part. Built-in models name their materials after the parts;
    // uploaded models use the admin's mapping {material name: part}.
    var map = cfg.materialMap || {};
    var useMap = Object.keys(map).length > 0;
    function partMats(part) {
        if (!useMap) return mats[part] ? [mats[part]] : [];
        return Object.keys(map).filter(function (n) { return map[n] === part && mats[n]; }).map(function (n) { return mats[n]; });
    }

    function setColour(part, hex, finish, seat) {
        partMats(part).forEach(function (m) {
            var pbr = m.pbrMetallicRoughness;
            // Rims, seats and trim: a picked finish replaces the part's own picture (a dark texture
            // can't be tinted lighter). Only parts linked on their own get here; body paint keeps its texture.
            if (part !== 'Paint' && part !== 'Roof' && pbr.baseColorTexture && pbr.baseColorTexture.texture) {
                try { pbr.baseColorTexture.setTexture(null); } catch (e) {}
                try { if (pbr.metallicRoughnessTexture && pbr.metallicRoughnessTexture.texture) pbr.metallicRoughnessTexture.setTexture(null); } catch (e) {}
            }
            pbr.setBaseColorFactor(hex);
            if (finish) {
                var f = (seat ? SEAT_FINISH : FINISH)[finish] || FINISH.metal;
                pbr.setMetallicFactor(f[0]);
                pbr.setRoughnessFactor(f[1]);
            }
        });
    }

    function applyAll() {
        if (!ready) return;
        var p = cfg.paints[state.paint] || cfg.paints[0];
        if (p) {
            setColour('Paint', p.hex);
            setColour('Roof', p.hex2 || p.hex);
        }
        var r = cfg.options.rims[state.rims];  if (r) setColour('Rims', r.hex, r.finish);
        var s = cfg.options.seats[state.seats]; if (s) setColour('Seats', s.hex, s.finish, true);
        var t = cfg.options.trim[state.trim];  if (t) setColour('Trim', t.hex, t.finish);
        applyView(false);
    }

    // Glass keeps its own transparency; remember it so it can be restored
    var glassAlpha = new Map();
    function setSeeThrough(on) {
        var p = cfg.paints[state.paint] || {};
        partMats('Roof').forEach(function (roof) {
            roof.setAlphaMode(on ? 'BLEND' : 'OPAQUE');
            roof.pbrMetallicRoughness.setBaseColorFactor(hexToRgba(p.hex2 || p.hex || '#888888', on ? 0.06 : 1));
        });
        partMats('Glass').forEach(function (g) {
            var c = g.pbrMetallicRoughness.baseColorFactor;
            if (!glassAlpha.has(g)) glassAlpha.set(g, [c[3], g.getAlphaMode()]);
            var orig = glassAlpha.get(g);
            if (on) g.setAlphaMode('BLEND');
            else g.setAlphaMode(orig[1]);
            g.pbrMetallicRoughness.setBaseColorFactor([c[0], c[1], c[2], on ? 0.06 : orig[0]]);
        });
    }
    // With no see-through roof, "Interior" puts the camera inside the cabin instead of above it
    function insideCabin() { return partMats('Roof').length === 0; }

    function hexToRgba(hex, a) {
        var n = parseInt(String(hex).replace('#', ''), 16);
        // model-viewer expects linear colour values in arrays
        var lin = function (v) { v /= 255; return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
        return [lin((n >> 16) & 255), lin((n >> 8) & 255), lin(n & 255), a];
    }

    function applyView(moveCamera) {
        var inside = view === 'interior';
        setSeeThrough(inside);
        if (!moveCamera) return;
        if (inside) {
            var c = viewer.getBoundingBoxCenter ? viewer.getBoundingBoxCenter() : { x: 0, y: 0.8, z: 0 };
            var d = viewer.getDimensions ? viewer.getDimensions() : { x: 4.6, y: 1.5, z: 1.8 };
            var len = Math.max(d.x, d.z);
            if (insideCabin()) {
                // Sit in the cabin and look forward; drag to look around
                viewer.minCameraOrbit = 'auto 10deg 0.05m';
                viewer.cameraTarget = c.x.toFixed(2) + 'm ' + (c.y + d.y * 0.25).toFixed(2) + 'm ' + c.z.toFixed(2) + 'm';
                // Face along the car's length (towards the windscreen on most models)
                viewer.cameraOrbit = (d.x >= d.z ? '-90deg' : '180deg') + ' 80deg ' + (len * 0.06).toFixed(2) + 'm';
                viewer.fieldOfView = '75deg';
            } else {
                // Look down into the cabin from above the driver's shoulder
                viewer.cameraTarget = (c.x - d.x * 0.08).toFixed(2) + 'm ' + (d.y * 0.55).toFixed(2) + 'm 0m';
                viewer.cameraOrbit = '-25deg 32deg ' + (d.x * 0.85).toFixed(2) + 'm';
                viewer.fieldOfView = '38deg';
            }
            viewer.autoRotate = false;
            setSpinButton(false);
        } else {
            viewer.minCameraOrbit = 'auto 10deg auto';
            viewer.cameraTarget = EXTERIOR.target;
            viewer.cameraOrbit = EXTERIOR.orbit;
            viewer.fieldOfView = EXTERIOR.fov;
        }
    }

    // ---------- Price ----------
    function updatePrice() {
        var lines = document.querySelector('[data-sr-lines]');
        lines.querySelectorAll('.sr-line-extra').forEach(function (el) { el.remove(); });
        var extras = 0;
        ['rims', 'seats', 'trim'].forEach(function (g) {
            var o = cfg.options[g][state[g]];
            if (!o || o.price <= 0) return;
            extras += o.price;
            var dt = document.createElement('dt'); dt.className = 'sr-line-extra'; dt.textContent = o.name + (g === 'rims' ? ' rims' : g === 'trim' ? ' trim' : '');
            var dd = document.createElement('dd'); dd.className = 'sr-line-extra'; dd.textContent = '+' + money(o.price);
            lines.appendChild(dt); lines.appendChild(dd);
        });
        var total = (cfg.base || 0) + extras;
        $('[data-sr-total]').textContent = money(cfg.base === null ? extras : total);
        $('[data-sr-total]').classList.remove('sr-bump'); void $('[data-sr-total]').offsetWidth; $('[data-sr-total]').classList.add('sr-bump');
    }

    function updateNames() {
        var p = cfg.paints[state.paint];
        $('[data-sr-name="paint"]').textContent = p ? p.name : '';
        ['rims', 'seats', 'trim'].forEach(function (g) {
            var el = document.querySelector('[data-sr-name="' + g + '"]');
            var o = cfg.options[g][state[g]];
            if (el && o) el.textContent = o.name;
        });
    }

    function summaryText() {
        var p = cfg.paints[state.paint];
        var parts = ['Hello, I\'m interested in the ' + cfg.title + ' with:'];
        if (p) parts.push('- Paint: ' + p.name);
        ['rims', 'seats', 'trim'].forEach(function (g) {
            var o = cfg.options[g][state[g]];
            if (o) parts.push('- ' + ({ rims: 'Rims', seats: 'Upholstery', trim: 'Trim' })[g] + ': ' + o.name);
        });
        parts.push('Estimated total shown: ' + $('[data-sr-total]').textContent);
        return parts.join('\n');
    }

    function refresh() {
        updateNames();
        updatePrice();
        applyAll();
        var ask = $('[data-sr-ask]');
        if (ask) ask.href = cfg.contact + '?about=' + encodeURIComponent(summaryText());
    }

    // ---------- Controls ----------
    function buildPaints() {
        var wrap = $('[data-sr-paints]');
        cfg.paints.forEach(function (c, i) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'swatch' + (i === 0 ? ' is-active' : '');
            b.setAttribute('role', 'radio');
            b.setAttribute('aria-checked', i === 0 ? 'true' : 'false');
            b.setAttribute('aria-label', c.name);
            b.title = c.name;
            var dot = document.createElement('span');
            dot.className = 'swatch-dot';
            dot.style.background = c.hex2 ? 'linear-gradient(180deg,' + c.hex2 + ' 0 50%,' + c.hex + ' 50% 100%)' : c.hex;
            dot.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="m5 12 5 5L20 7"/></svg>';
            b.appendChild(dot);
            b.addEventListener('click', function () { choose(wrap, 'paint', i); });
            wrap.appendChild(b);
        });
    }

    function choose(wrap, key, i) {
        state[key] = i;
        Array.prototype.forEach.call(wrap.children, function (b, k) {
            b.classList.toggle('is-active', k === i);
            b.setAttribute('aria-checked', k === i ? 'true' : 'false');
        });
        refresh();
    }

    function arrowKeys(wrap, key) {
        wrap.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft' && e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
            var n = wrap.children.length, step = (e.key === 'ArrowRight' || e.key === 'ArrowDown') ? 1 : n - 1;
            var next = (state[key] + step) % n;
            choose(wrap, key, next);
            wrap.children[next].focus();
            e.preventDefault();
        });
    }

    buildPaints();
    arrowKeys($('[data-sr-paints]'), 'paint');
    document.querySelectorAll('[data-sr-group]').forEach(function (wrap) {
        var g = wrap.dataset.srGroup;
        Array.prototype.forEach.call(wrap.children, function (b, i) {
            b.addEventListener('click', function () { choose(wrap, g, i); });
        });
        arrowKeys(wrap, g);
    });

    document.querySelectorAll('[data-sr-view]').forEach(function (b) {
        b.addEventListener('click', function () {
            view = b.dataset.srView;
            document.querySelectorAll('[data-sr-view]').forEach(function (x) { x.classList.toggle('is-active', x === b); });
            applyView(true);
        });
    });

    function setSpinButton(on) {
        var b = $('[data-sr-spin]');
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        b.classList.toggle('is-off', !on);
    }
    $('[data-sr-spin]').addEventListener('click', function () {
        viewer.autoRotate = !viewer.autoRotate;
        setSpinButton(viewer.autoRotate);
    });
    $('[data-sr-reset]').addEventListener('click', function () {
        view = 'exterior';
        document.querySelectorAll('[data-sr-view]').forEach(function (x) { x.classList.toggle('is-active', x.dataset.srView === 'exterior'); });
        applyView(true);
        viewer.autoRotate = true;
        setSpinButton(true);
    });

    // ---------- Loading ----------
    var loading = $('[data-sr-loading]'), errorBox = $('[data-sr-error]'), bar = $('[data-sr-progress]');
    viewer.addEventListener('progress', function (e) {
        if (bar) bar.style.width = Math.round((e.detail.totalProgress || 0) * 100) + '%';
    });
    viewer.addEventListener('load', function () {
        mats = {};
        (viewer.model ? viewer.model.materials : []).forEach(function (m) { if (m.name) mats[m.name] = m; });
        ready = true;
        loading.hidden = true;
        refresh();
    });
    viewer.addEventListener('error', function () {
        loading.hidden = true;
        errorBox.hidden = false;
    });
    // If the 3D library itself can't be downloaded (no internet), say so instead of spinning forever
    setTimeout(function () {
        if (!ready && !window.customElements.get('model-viewer')) { loading.hidden = true; errorBox.hidden = false; }
    }, 15000);

    refresh();
})();
