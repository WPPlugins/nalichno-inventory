(function ($) {
    'use strict';
    $(function () {
        var table = document.querySelector('body.post-type-product table.wp-list-table');
        if (!table || !table.querySelector('.column-nalichno_inventory') || table.closest('.nalichno-product-list-scroll')) return;
        var region = document.createElement('div');
        region.className = 'nalichno-product-list-scroll';
        region.setAttribute('role', 'region');
        region.setAttribute('aria-label', nalichnoProductList.label);
        table.parentNode.insertBefore(region, table);
        region.appendChild(table);
        var hint = document.createElement('p');
        hint.className = 'description nalichno-product-list-hint';
        hint.textContent = nalichnoProductList.hint;
        region.parentNode.insertBefore(hint, region);
        var widths = { cb: 2.5, thumb: 4.5, name: 18, featured: 3, nalichno_inventory: 14 };
        function layout() {
            var minimum = 0;
            table.querySelectorAll('thead th,thead td').forEach(function (header) {
                if (getComputedStyle(header).display !== 'none') minimum += widths[header.id] || 8;
            });
            table.style.setProperty('--nalichno-list-min-width', minimum + 'rem');
            var scrolls = window.matchMedia('(min-width:783px)').matches && table.scrollWidth > region.clientWidth + 1;
            hint.hidden = !scrolls;
            region.tabIndex = scrolls ? 0 : -1;
        }
        layout();
        $(window).on('resize.nalichnoProductList', layout);
        $(document).on('change.nalichnoProductList', '.hide-column-tog', function () { requestAnimationFrame(layout); });
    });
})(jQuery);
