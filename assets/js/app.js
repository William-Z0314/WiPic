/* ==========================================================================
   WiPic (Wi-Pic 图床) Shared Frontend Runtime
   Theme toggle, Toast, Clipboard, Lightbox, Modals, Dropdowns, Mobile Nav
   ========================================================================== */
(function (window, document) {
    'use strict';

    var THEME_KEY = 'wipic-theme';
    var LEGACY_THEME_KEY = 'theme';

    function getTheme() {
        var attr = document.documentElement.getAttribute('data-theme');
        if (attr === 'dark' || attr === 'light') return attr;
        try {
            var saved = localStorage.getItem(THEME_KEY) || localStorage.getItem(LEGACY_THEME_KEY);
            if (saved === 'dark' || saved === 'light') return saved;
        } catch (e) {}
        return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }

    function setTheme(theme) {
        var t = theme === 'dark' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', t);
        if (document.body) {
            document.body.setAttribute('data-theme', t);
        }
        try {
            localStorage.setItem(THEME_KEY, t);
            localStorage.setItem(LEGACY_THEME_KEY, t);
        } catch (e) {}
        document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
            btn.setAttribute('aria-label', t === 'dark' ? '切换浅色模式' : '切换深色模式');
            btn.setAttribute('title', t === 'dark' ? '切换浅色模式' : '切换深色模式');
        });
    }

    function toggleTheme() {
        setTheme(getTheme() === 'dark' ? 'light' : 'dark');
    }

    function getToastContainer() {
        var el = document.getElementById('wipicToastContainer');
        if (!el) {
            el = document.createElement('div');
            el.id = 'wipicToastContainer';
            el.className = 'toast-container';
            el.setAttribute('aria-live', 'polite');
            document.body.appendChild(el);
        }
        return el;
    }

    function showToast(message, type) {
        var container = getToastContainer();
        var toast = document.createElement('div');
        toast.className = 'toast toast-' + (type || 'info');
        toast.textContent = String(message || '');
        container.appendChild(toast);

        requestAnimationFrame(function () {
            toast.classList.add('show');
        });

        setTimeout(function () {
            toast.classList.remove('show');
            setTimeout(function () {
                if (toast.parentNode) toast.parentNode.removeChild(toast);
            }, 220);
        }, 2600);
    }

    function fallbackCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '-9999px';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        var ok = false;
        try {
            ok = document.execCommand('copy');
        } catch (e) {
            ok = false;
        }
        document.body.removeChild(ta);
        return ok;
    }

    function copyText(text, btn) {
        var val = String(text || '');
        var onSuccess = function () {
            if (btn) {
                var orig = btn.getAttribute('data-orig-label') || btn.textContent;
                btn.setAttribute('data-orig-label', orig);
                btn.textContent = '已复制';
                btn.classList.add('is-copied');
                setTimeout(function () {
                    btn.textContent = orig;
                    btn.classList.remove('is-copied');
                }, 1600);
            }
            showToast('已复制到剪贴板', 'success');
        };
        var onFail = function () {
            showToast('复制失败，请手动复制', 'error');
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(val).then(onSuccess).catch(function () {
                if (fallbackCopy(val)) onSuccess(); else onFail();
            });
        } else {
            if (fallbackCopy(val)) onSuccess(); else onFail();
        }
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    function formatBytes(bytes) {
        var n = Number(bytes) || 0;
        if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
        if (n >= 1048576) return (n / 1048576).toFixed(2) + ' MB';
        if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
        return n + ' B';
    }

    function formatSpeed(bps) {
        var n = Number(bps) || 0;
        if (n >= 1048576) return (n / 1048576).toFixed(2) + ' MB/s';
        if (n >= 1024) return (n / 1024).toFixed(1) + ' KB/s';
        return Math.round(n) + ' B/s';
    }

    function formatLinks(url, name) {
        var safeName = String(name || 'image').replace(/[\[\]\(\)"<>]/g, '');
        return {
            direct: url,
            markdown: '![' + safeName + '](' + url + ')',
            html: '<img src="' + url + '" alt="' + safeName + '">',
            bbcode: '[img]' + url + '[/img]'
        };
    }

    function csrfToken() {
        if (window.__CSRF_TOKEN__) return window.__CSRF_TOKEN__;
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    /* Lightbox */
    var lightboxState = { url: '', title: '' };

    function ensureLightbox() {
        var el = document.getElementById('wipicLightbox');
        if (el) return el;
        el = document.createElement('div');
        el.id = 'wipicLightbox';
        el.className = 'lightbox-backdrop';
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-modal', 'true');
        el.innerHTML =
            '<div class="lightbox-bar">' +
                '<div class="lightbox-title" id="wipicLightboxTitle"></div>' +
                '<div class="lightbox-actions">' +
                    '<button type="button" class="lightbox-btn" id="wipicLightboxCopy">复制链接</button>' +
                    '<a class="lightbox-btn" id="wipicLightboxDownload" download>下载</a>' +
                    '<a class="lightbox-btn" id="wipicLightboxOpen" target="_blank" rel="noopener">新窗口</a>' +
                    '<button type="button" class="lightbox-btn" id="wipicLightboxClose" aria-label="关闭">关闭</button>' +
                '</div>' +
            '</div>' +
            '<div class="lightbox-stage" id="wipicLightboxStage"></div>' +
            '<div class="lightbox-footer" id="wipicLightboxFooter"></div>';
        document.body.appendChild(el);

        el.querySelector('#wipicLightboxClose').addEventListener('click', closeLightbox);
        el.querySelector('#wipicLightboxCopy').addEventListener('click', function () {
            if (lightboxState.url) copyText(lightboxState.url);
        });
        el.querySelector('#wipicLightboxStage').addEventListener('click', function (e) {
            if (e.target === this) closeLightbox();
        });
        return el;
    }

    function openLightbox(opts) {
        var o = opts || {};
        var el = ensureLightbox();
        var stage = el.querySelector('#wipicLightboxStage');
        var title = el.querySelector('#wipicLightboxTitle');
        var footer = el.querySelector('#wipicLightboxFooter');
        var dl = el.querySelector('#wipicLightboxDownload');
        var openLink = el.querySelector('#wipicLightboxOpen');

        lightboxState.url = o.url || '';
        lightboxState.title = o.title || '';

        title.textContent = o.title || '预览';
        dl.href = o.downloadUrl || o.url || '#';
        openLink.href = o.url || '#';

        stage.innerHTML = '';
        if (o.type === 'video') {
            var v = document.createElement('video');
            v.src = o.url;
            v.controls = true;
            v.autoplay = true;
            stage.appendChild(v);
        } else {
            var img = document.createElement('img');
            img.src = o.url;
            img.alt = o.title || '';
            stage.appendChild(img);
        }

        footer.innerHTML = '';
        var metaItems = Array.isArray(o.meta) ? o.meta.filter(Boolean) : [];
        if (metaItems.length > 0) {
            footer.style.display = 'flex';
            metaItems.forEach(function (text) {
                var sp = document.createElement('span');
                sp.textContent = text;
                footer.appendChild(sp);
            });
        } else {
            footer.style.display = 'none';
        }

        el.classList.add('open');
        document.body.style.overflow = 'hidden';
    }

    function closeLightbox() {
        var el = document.getElementById('wipicLightbox');
        if (!el) return;
        el.classList.remove('open');
        var stage = el.querySelector('#wipicLightboxStage');
        if (stage) stage.innerHTML = '';
        document.body.style.overflow = '';
    }

    /* Modals */
    function openModal(id) {
        var el = typeof id === 'string' ? document.getElementById(id) : id;
        if (!el) return;
        el.classList.add('open');
    }

    function closeModal(id) {
        var el = typeof id === 'string' ? document.getElementById(id) : id;
        if (!el) return;
        el.classList.remove('open');
        el.classList.remove('show');
    }

    /* Init interactive bindings */
    function initBindings() {
        setTheme(getTheme());

        document.addEventListener('click', function (e) {
            var themeBtn = e.target.closest('[data-theme-toggle]');
            if (themeBtn) {
                e.preventDefault();
                toggleTheme();
                return;
            }

            var mobileBtn = e.target.closest('[data-mobile-menu-toggle]');
            if (mobileBtn) {
                e.preventDefault();
                var drawer = document.getElementById('wipicMobileDrawer');
                if (drawer) drawer.classList.toggle('open');
                return;
            }

            var drawerBackdrop = e.target;
            if (drawerBackdrop && drawerBackdrop.id === 'wipicMobileDrawer') {
                drawerBackdrop.classList.remove('open');
                return;
            }

            var ddToggle = e.target.closest('[data-dropdown-toggle]');
            if (ddToggle) {
                e.preventDefault();
                var dd = ddToggle.closest('.dropdown');
                var wasOpen = dd && dd.classList.contains('open');
                document.querySelectorAll('.dropdown.open').forEach(function (d) { d.classList.remove('open'); });
                if (dd && !wasOpen) dd.classList.add('open');
                return;
            }

            if (!e.target.closest('.dropdown')) {
                document.querySelectorAll('.dropdown.open').forEach(function (d) { d.classList.remove('open'); });
            }

            var copyBtn = e.target.closest('[data-copy]');
            if (copyBtn) {
                e.preventDefault();
                copyText(copyBtn.getAttribute('data-copy'), copyBtn);
                return;
            }

            var closeBtn = e.target.closest('[data-modal-close]');
            if (closeBtn) {
                e.preventDefault();
                var backdrop = closeBtn.closest('.modal-backdrop');
                if (backdrop) closeModal(backdrop);
                return;
            }

            if (e.target.classList && e.target.classList.contains('modal-backdrop')) {
                closeModal(e.target);
            }
        });

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeLightbox();
                document.querySelectorAll('.modal-backdrop.open, .modal-backdrop.show').forEach(closeModal);
                document.querySelectorAll('.dropdown.open').forEach(function (d) { d.classList.remove('open'); });
                var drawer = document.getElementById('wipicMobileDrawer');
                if (drawer) drawer.classList.remove('open');
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initBindings);
    } else {
        initBindings();
    }

    window.WiPic = {
        getTheme: getTheme,
        setTheme: setTheme,
        toggleTheme: toggleTheme,
        toast: showToast,
        copy: copyText,
        escapeHtml: escapeHtml,
        formatBytes: formatBytes,
        formatSpeed: formatSpeed,
        formatLinks: formatLinks,
        csrfToken: csrfToken,
        lightbox: { open: openLightbox, close: closeLightbox },
        modal: { open: openModal, close: closeModal }
    };

    window.toggleTheme = toggleTheme;
    window.showToast = showToast;
    window.copyText = copyText;
})(window, document);
