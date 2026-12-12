// "Recently viewed" cars, kept in the visitor's own browser (localStorage) – nothing is sent to the server.
// Car pages call CarJointRecent.save({...}); pages with <section data-recent hidden> show the list.
(function () {
    var KEY = 'carjoint_recent', MAX = 8;

    function load() {
        try { return JSON.parse(localStorage.getItem(KEY)) || []; } catch (e) { return []; }
    }

    function save(item) {
        if (!item || !item.id) return;
        var list = load().filter(function (x) { return x.id !== item.id; });
        list.unshift(item);
        try { localStorage.setItem(KEY, JSON.stringify(list.slice(0, MAX))); } catch (e) {}
    }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text) n.textContent = text;
        return n;
    }

    function render(box) {
        var skip = parseInt(box.dataset.recentSkip || '0', 10);
        var list = load().filter(function (x) { return x.id !== skip; });
        if (!list.length) return;
        var row = box.querySelector('[data-recent-list]');
        list.forEach(function (x) {
            var a = el('a', 'recent-card');
            a.href = x.href;
            var pic = el('span', 'recent-img');
            if (x.img) { var img = el('img'); img.src = x.img; img.alt = ''; img.loading = 'lazy'; pic.appendChild(img); }
            a.appendChild(pic);
            var txt = el('span', 'recent-text');
            txt.appendChild(el('strong', '', x.title));
            txt.appendChild(el('small', '', x.price));
            a.appendChild(txt);
            row.appendChild(a);
        });
        var clear = box.querySelector('[data-recent-clear]');
        if (clear) clear.addEventListener('click', function () {
            try { localStorage.removeItem(KEY); } catch (e) {}
            box.hidden = true;
        });
        box.hidden = false;
    }

    window.CarJointRecent = { save: save };
    document.querySelectorAll('[data-recent]').forEach(render);
})();
