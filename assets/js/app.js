(function () {
    var sidebar = document.getElementById('sidebar');
    var toggle = document.getElementById('menuToggle');
    if (!sidebar || !toggle) {
        return;
    }

    function syncLayout() {
        if (window.innerWidth > 960) {
            sidebar.classList.add('open');
        } else {
            sidebar.classList.remove('open');
        }
    }

    toggle.addEventListener('click', function () {
        sidebar.classList.toggle('open');
    });

    syncLayout();
    window.addEventListener('resize', syncLayout);
})();
