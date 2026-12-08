/* ChronosExam live notification watcher.
   Checks get_notifications.php every 12 seconds and shows a small popup when a new
   notification arrives, so the user does not have to refresh the page. */
(function () {
    var lastId = -1;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function container() {
        var c = document.getElementById('chronosNotifyBox');
        if (!c) {
            c = document.createElement('div');
            c.id = 'chronosNotifyBox';
            c.style.cssText = 'position:fixed;right:12px;bottom:12px;z-index:99998;display:flex;flex-direction:column;gap:8px;width:min(92vw,340px);';
            document.body.appendChild(c);
        }
        return c;
    }

    function show(item) {
        var box = document.createElement('div');
        box.className = 'chronos-toast';
        box.innerHTML = '<div style="font-weight:700;margin-bottom:4px;">&#128276; ' + esc(item.title) + '</div>' +
            '<div style="margin-bottom:8px;word-break:break-word;">' + esc(item.message) + '</div>' +
            '<button type="button" data-act="view" class="ct-view">View</button>' +
            '<button type="button" data-act="close" class="ct-close">Dismiss</button>';
        box.querySelector('[data-act="view"]').addEventListener('click', function () {
            if (item.link) { window.location.href = item.link; } else { window.location.reload(); }
        });
        box.querySelector('[data-act="close"]').addEventListener('click', function () {
            if (box.parentNode) { box.parentNode.removeChild(box); }
        });
        container().appendChild(box);
    }

    function poll() {
        fetch('get_notifications.php?since=' + lastId + '&_t=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || d.error) { return; }
                if (lastId >= 0 && d.items) {
                    d.items.forEach(show);
                }
                if (typeof d.max_id === 'number' && d.max_id > lastId) { lastId = d.max_id; }
                if (lastId < 0) { lastId = 0; }
            })
            .catch(function () {});
    }

    setTimeout(poll, 1500);
    setInterval(poll, 12000);
})();
