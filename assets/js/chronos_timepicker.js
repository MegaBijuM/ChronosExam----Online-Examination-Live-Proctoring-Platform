/**
 * ChronosExam AM/PM Time Picker
 * Enhances every <input type="time" data-ampm> (or name="scheduled_time") into
 * [Hour] : [Minute] [AM|PM] selects. The original input stays in the form (hidden)
 * and always holds a 24h "HH:MM" value, so PHP handlers need no change.
 */
(function () {
    'use strict';

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    function build(input) {
        if (input.dataset.ctpReady) return;
        input.dataset.ctpReady = '1';

        var wrap = document.createElement('div');
        wrap.className = 'chronos-timepicker';

        var hh = document.createElement('select');
        var mm = document.createElement('select');
        var ap = document.createElement('select');
        hh.className = 'form-select ctp-hour';
        mm.className = 'form-select ctp-min';
        ap.className = 'form-select ctp-ampm';
        hh.setAttribute('aria-label', 'Hour');
        mm.setAttribute('aria-label', 'Minute');
        ap.setAttribute('aria-label', 'AM or PM');

        var blankH = new Option('--', ''); hh.add(blankH);
        for (var h = 1; h <= 12; h++) hh.add(new Option(pad(h), String(h)));
        var blankM = new Option('--', ''); mm.add(blankM);
        for (var m = 0; m < 60; m++) mm.add(new Option(pad(m), pad(m)));
        ap.add(new Option('AM', 'AM'));
        ap.add(new Option('PM', 'PM'));

        var sep = document.createElement('span');
        sep.className = 'ctp-sep';
        sep.textContent = ':';

        wrap.appendChild(hh); wrap.appendChild(sep); wrap.appendChild(mm); wrap.appendChild(ap);
        input.insertAdjacentElement('afterend', wrap);

        // keep the real field in the form, but out of sight
        input.type = 'hidden';
        var wasRequired = input.required;
        input.required = false;   // hidden inputs cannot be validated by the browser
        if (wasRequired) { hh.required = true; mm.required = true; }

        function fromValue() {
            var v = (input.value || '').trim();
            var match = /^(\d{1,2}):(\d{2})/.exec(v);
            if (!match) { hh.value = ''; mm.value = ''; ap.value = 'AM'; return; }
            var H = parseInt(match[1], 10);
            ap.value = H >= 12 ? 'PM' : 'AM';
            var h12 = H % 12; if (h12 === 0) h12 = 12;
            hh.value = String(h12);
            mm.value = match[2];
        }

        function toValue() {
            if (hh.value === '' && mm.value === '') { input.value = ''; return; }
            var H = parseInt(hh.value || '12', 10) % 12;
            if (ap.value === 'PM') H += 12;
            input.value = pad(H) + ':' + (mm.value || '00');
            if (hh.value === '') hh.value = '12';
            if (mm.value === '') mm.value = '00';
        }

        [hh, mm, ap].forEach(function (el) {
            el.addEventListener('change', function () {
                toValue();
                input.dispatchEvent(new Event('change', { bubbles: true }));
            });
        });

        // keep in sync if other scripts change the value, and mirror disabled state
        input.addEventListener('chronos:sync', fromValue);
        hh.disabled = mm.disabled = ap.disabled = input.disabled;

        fromValue();
    }

    function init() {
        document.querySelectorAll('input[type="time"][data-ampm], input[type="time"][name="scheduled_time"]')
            .forEach(build);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();