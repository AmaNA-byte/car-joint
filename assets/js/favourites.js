// Saved cars ("favourites").
//  - Logged in: saved to the account (favourites.php), so they show on any device.
//  - Guest: saved in this browser (localStorage). They move to the account at the next login.
// Buttons: <button data-fav="CAR_ID">. Counters: [data-fav-count]. Links to the list: [data-fav-link].
(function () {
    var cfg = window.CJ_FAV || { loggedIn: false, ids: [], url: 'favourites.php' };
    var KEY = 'carjoint_favs', MAX = 50;
    var ids = [];

    function readLocal() {
        try { var v = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(v) ? v.map(Number).filter(Boolean) : []; }
        catch (e) { return []; }
    }
    function writeLocal(list) { try { localStorage.setItem(KEY, JSON.stringify(list.slice(0, MAX))); } catch (e) {} }

    function csrf() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.content : ''; }
    function send(action, list) {
        return fetch(cfg.url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
            body: JSON.stringify({ action: action, ids: list })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (d && d.ok && Array.isArray(d.ids)) { ids = d.ids; render(); }
            return d;
        });
    }

    function listUrl() {
        return cfg.loggedIn || !ids.length ? cfg.url : cfg.url + '?ids=' + ids.join(',');
    }

    function render() {
        document.querySelectorAll('[data-fav]').forEach(function (b) {
            var on = ids.indexOf(parseInt(b.dataset.fav, 10)) !== -1;
            b.classList.toggle('is-saved', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.setAttribute('aria-label', on ? 'Remove from saved cars' : 'Save this car');
            b.title = on ? 'Saved – click to remove' : 'Save this car';
            var label = b.querySelector('[data-fav-label]');
            if (label) label.textContent = on ? 'Saved' : 'Save';
        });
        document.querySelectorAll('[data-fav-count]').forEach(function (c) {
            c.textContent = ids.length;
            c.hidden = ids.length === 0;
        });
        document.querySelectorAll('[data-fav-link], a[href$="favourites.php"]').forEach(function (a) { a.href = listUrl(); });
    }

    // Small message at the bottom of the screen
    var toastEl, toastTimer;
    function toast(html) {
        if (!toastEl) {
            toastEl = document.createElement('div');
            toastEl.className = 'fav-toast';
            toastEl.setAttribute('role', 'status');
            document.body.appendChild(toastEl);
        }
        toastEl.innerHTML = html;
        toastEl.classList.add('is-on');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.classList.remove('is-on'); }, 3800);
    }

    function toggle(id, btn) {
        var on = ids.indexOf(id) === -1;
        if (on && ids.length >= MAX) { toast('You can save up to ' + MAX + ' cars. Remove one first.'); return; }
        ids = on ? [id].concat(ids) : ids.filter(function (x) { return x !== id; });
        render();
        if (btn) { btn.classList.remove('pop'); void btn.offsetWidth; if (on) btn.classList.add('pop'); }

        if (cfg.loggedIn) {
            send(on ? 'add' : 'remove', [id]).catch(function () { toast('Could not save right now. Please try again.'); });
        } else {
            writeLocal(ids);
        }
        if (on) {
            var extra = cfg.loggedIn ? '' : ' <small>Saved in this browser · <a href="' + cfg.login + '">Log in</a> to keep them everywhere.</small>';
            toast('♥ Saved. <a href="' + listUrl() + '">See saved cars</a>' + extra);
        } else {
            toast('Removed from saved cars.');
            // On the saved cars page, take the card away
            if (btn && document.querySelector('[data-fav-page]')) {
                var card = btn.closest('.product');
                if (card) { card.classList.add('fav-leaving'); setTimeout(function () { card.remove(); }, 250); }
            }
        }
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fav]');
        if (!b) return;
        e.preventDefault();
        toggle(parseInt(b.dataset.fav, 10), b);
    });

    // Start
    if (cfg.loggedIn) {
        ids = (cfg.ids || []).map(Number);
        var local = readLocal();
        if (local.length) {   // cars saved before logging in: move them to the account
            send('merge', local).then(function (d) { if (d && d.ok) writeLocal([]); }).catch(function () {});
        }
    } else {
        ids = readLocal();
        // Guest opened the saved cars page without the list in the link: reload with it
        var page = document.querySelector('[data-fav-page]');
        if (page && page.dataset.guest === '1' && page.dataset.hasIds === '0' && ids.length) {
            location.replace(listUrl());
            return;
        }
    }
    render();
    window.addEventListener('storage', function (e) { if (e.key === KEY && !cfg.loggedIn) { ids = readLocal(); render(); } });
})();
