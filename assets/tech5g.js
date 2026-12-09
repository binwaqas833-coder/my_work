/* ==========================================================================
   TECH5G — JS ya vipengele
   --------------------------------------------------------------------------
   Vanilla, hakuna utegemezi, hakuna build step. Inafanya mambo MANNE
   pekee ambayo CSS haiwezi: drawer ya simu, dropdown, modal, na toast.

   Kila kitu kinatumia data-* attributes, hivyo PHP inaandika HTML tu -
   hakuna JS inayohitaji kuandikwa kwa kila ukurasa.

   KUFIKIKA (a11y) SI YA HIARI HAPA:
     - Modal inafunga kwa Esc, inarudisha focus mahali ilipotoka, na
       inazuia focus kutoka nje (focus trap).
     - Dropdown inafunga kwa Esc na kwa kubofya nje.
     - aria-expanded inabadilishwa kila wakati.
   Mtu anayetumia keyboard ni mtumiaji, siyo kesi ya pekee.
   ========================================================================== */

(function () {
    'use strict';

    /* ── 1. Drawer ya simu ───────────────────────────────────────────── */
    function initNav() {
        var shell = document.querySelector('[data-t5-shell]');
        if (!shell) return;

        function set(open) {
            shell.setAttribute('data-nav', open ? 'open' : 'closed');
            document.querySelectorAll('[data-t5-burger]').forEach(function (b) {
                b.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            // Zuia body isisogee wakati drawer imefunguka
            document.body.style.overflow = open ? 'hidden' : '';
        }

        document.querySelectorAll('[data-t5-burger]').forEach(function (b) {
            b.addEventListener('click', function () {
                set(shell.getAttribute('data-nav') !== 'open');
            });
        });

        var scrim = shell.querySelector('.t5-scrim');
        if (scrim) scrim.addEventListener('click', function () { set(false); });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && shell.getAttribute('data-nav') === 'open') set(false);
        });

        // Dirisha likipanuka, drawer haipaswi kubaki "imefunguka"
        window.addEventListener('resize', function () {
            if (window.innerWidth > 860) set(false);
        });
    }

    /* ── 2. Dropdown ─────────────────────────────────────────────────── */
    function initDropdowns() {
        function closeAll(except) {
            document.querySelectorAll('[data-t5-dd-menu]').forEach(function (m) {
                if (m === except) return;
                m.hidden = true;
                var t = document.querySelector('[data-t5-dd-toggle="' + m.id + '"]');
                if (t) t.setAttribute('aria-expanded', 'false');
            });
        }

        document.querySelectorAll('[data-t5-dd-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                var menu = document.getElementById(btn.getAttribute('data-t5-dd-toggle'));
                if (!menu) return;
                var willOpen = menu.hidden;
                closeAll(menu);
                menu.hidden = !willOpen;
                btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            });
        });

        document.addEventListener('click', function () { closeAll(null); });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeAll(null);
        });
    }

    /* ── 3. Modal ────────────────────────────────────────────────────── */
    var lastFocus = null;

    function openModal(id) {
        var m = document.getElementById(id);
        if (!m) return;
        lastFocus = document.activeElement;
        m.hidden = false;
        document.body.style.overflow = 'hidden';

        // Focus kitu cha kwanza kinachoweza kupata focus
        var f = m.querySelector('[autofocus], input, select, textarea, button');
        if (f) f.focus();
    }

    function closeModal(m) {
        if (!m || m.hidden) return;
        m.hidden = true;
        document.body.style.overflow = '';
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    function initModals() {
        document.querySelectorAll('[data-t5-modal-open]').forEach(function (b) {
            b.addEventListener('click', function () {
                openModal(b.getAttribute('data-t5-modal-open'));
            });
        });

        document.querySelectorAll('[data-t5-modal-close]').forEach(function (b) {
            b.addEventListener('click', function () {
                closeModal(b.closest('.t5-modal'));
            });
        });

        // Kubofya nje ya box inafunga - lakini siyo kubofya NDANI yake
        document.querySelectorAll('.t5-modal').forEach(function (m) {
            m.addEventListener('mousedown', function (e) {
                if (e.target === m) closeModal(m);
            });
        });

        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            var open = document.querySelector('.t5-modal:not([hidden])');
            if (open) closeModal(open);
        });

        // Focus trap: Tab haitoki nje ya modal iliyofunguka
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Tab') return;
            var m = document.querySelector('.t5-modal:not([hidden])');
            if (!m) return;
            var f = m.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), ' +
                'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
            );
            if (!f.length) return;
            var first = f[0], last = f[f.length - 1];
            if (e.shiftKey && document.activeElement === first) { last.focus(); e.preventDefault(); }
            else if (!e.shiftKey && document.activeElement === last) { first.focus(); e.preventDefault(); }
        });
    }

    /* ── 4. Toast ────────────────────────────────────────────────────── */
    var ICONS = {
        good: 'fa-circle-check', warn: 'fa-triangle-exclamation',
        danger: 'fa-circle-exclamation', info: 'fa-circle-info'
    };

    function toast(message, kind, title) {
        kind = kind || 'info';
        var box = document.querySelector('.t5-toasts');
        if (!box) {
            box = document.createElement('div');
            box.className = 't5-toasts';
            document.body.appendChild(box);
        }

        var el = document.createElement('div');
        el.className = 't5-toast t5-toast-' + kind;
        // role=status inatangaza kwa screen reader bila kukatiza
        el.setAttribute('role', kind === 'danger' ? 'alert' : 'status');

        var ic = document.createElement('i');
        ic.className = 'fa-solid ' + (ICONS[kind] || ICONS.info) + ' t5-toast-icon';
        ic.setAttribute('aria-hidden', 'true');

        var body = document.createElement('div');
        if (title) {
            var s = document.createElement('strong');
            s.textContent = title;          // textContent, SIYO innerHTML
            body.appendChild(s);
        }
        body.appendChild(document.createTextNode(message));

        var x = document.createElement('button');
        x.className = 't5-toast-x';
        x.type = 'button';
        x.innerHTML = '&times;';
        x.setAttribute('aria-label', 'Funga');
        x.addEventListener('click', function () { el.remove(); });

        el.appendChild(ic); el.appendChild(body); el.appendChild(x);
        box.appendChild(el);

        // Kosa HALIPOTEI lenyewe: mtu anapaswa kuliona na kulifunga.
        if (kind !== 'danger') {
            setTimeout(function () { el.remove(); }, 5000);
        }
    }

    /* ── 5. Kitufe kinachochakata ────────────────────────────────────── */
    // Fomu inayotumwa: kitufe kinakuwa "inachakata" na haibonyezwi mara
    // mbili. Hii inazuia malipo mawili kwa bonyezo mbili.
    function initSubmitLock() {
        document.querySelectorAll('form[data-t5-lock]').forEach(function (f) {
            f.addEventListener('submit', function () {
                f.querySelectorAll('button[type="submit"], .t5-btn[type="submit"]')
                 .forEach(function (b) { b.setAttribute('data-loading', 'true'); });
            });
        });
    }

    /* ── Anza ────────────────────────────────────────────────────────── */
    function init() {
        initNav(); initDropdowns(); initModals(); initSubmitLock();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else { init(); }

    // API ndogo kwa PHP inayohitaji kuonyesha toast au kufungua modal
    window.T5 = { toast: toast, openModal: openModal, closeModal: closeModal };
})();
