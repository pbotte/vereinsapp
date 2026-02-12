(function () {
    function dismissToast(toast) {
        if (!toast || toast.dataset.toastClosed === '1') {
            return;
        }
        toast.dataset.toastClosed = '1';
        toast.classList.add('toast-leave');
        window.setTimeout(function () {
            if (toast.parentNode) {
                toast.parentNode.removeChild(toast);
            }
        }, 220);
    }

    function initToasts() {
        var toasts = document.querySelectorAll('[data-toast]');
        if (!toasts.length) {
            return;
        }

        toasts.forEach(function (toast) {
            var timeout = Number(toast.getAttribute('data-timeout') || '2000');
            if (!Number.isFinite(timeout) || timeout < 0) {
                timeout = 2000;
            }

            window.setTimeout(function () {
                dismissToast(toast);
            }, timeout);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initToasts);
    } else {
        initToasts();
    }
})();

(function () {
    window.appOpenDialog = function (dialogId) {
        var dialog = document.getElementById(dialogId);
        if (!dialog) {
            return;
        }
        if (dialog.open) {
            return;
        }
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
            return;
        }
        dialog.setAttribute('open', 'open');
    };

    window.appCloseDialog = function (dialogId) {
        var dialog = document.getElementById(dialogId);
        if (!dialog) {
            return;
        }
        if (typeof dialog.close === 'function') {
            dialog.close();
            return;
        }
        dialog.removeAttribute('open');
    };
})();

(function () {
    var SIDEBAR_BREAKPOINT = 1200;

    function initSidebarToggle() {
        var sidebar = document.getElementById('sidebar');
        var toggle = document.getElementById('menuToggle');
        if (!sidebar || !toggle) {
            return;
        }

        if (toggle.dataset.sidebarBound === '1') {
            return;
        }
        toggle.dataset.sidebarBound = '1';

        var compactQuery = window.matchMedia('(max-width: ' + SIDEBAR_BREAKPOINT + 'px)');

        function isCompact() {
            return compactQuery.matches;
        }

        var wasCompact = isCompact();

        function syncLayout(forceCloseOnMobile) {
            var nowCompact = isCompact();
            if (!nowCompact) {
                sidebar.classList.remove('closed-desktop');
                sidebar.classList.add('open');
            } else {
                sidebar.classList.remove('closed-desktop');
                if (forceCloseOnMobile || wasCompact !== nowCompact) {
                    sidebar.classList.remove('open');
                }
            }
            wasCompact = nowCompact;
        }

        toggle.addEventListener('click', function () {
            if (!isCompact()) {
                sidebar.classList.toggle('closed-desktop');
                return;
            }
            sidebar.classList.toggle('open');
        });

        syncLayout(true);
        if (typeof compactQuery.addEventListener === 'function') {
            compactQuery.addEventListener('change', function () {
                syncLayout(false);
            });
        } else if (typeof compactQuery.addListener === 'function') {
            compactQuery.addListener(function () {
                syncLayout(false);
            });
        }

        window.addEventListener('resize', function () {
            syncLayout(false);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSidebarToggle);
    } else {
        initSidebarToggle();
    }
})();
