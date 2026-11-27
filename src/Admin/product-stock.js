(function ($) {
  'use strict';
  function protect() {
    document
      .querySelectorAll('[data-nalichno-enrolled]')
      .forEach(function (note) {
        var scope =
          note.closest('.woocommerce_variation') ||
          document.getElementById('inventory_product_data');
        if (!scope) return;
        scope
          .querySelectorAll(
            'input[name="_stock"],input[name^="variable_stock["]'
          )
          .forEach(function (field) {
            field.readOnly = true;
            field.setAttribute('aria-readonly', 'true');
            field.title = note.textContent;
          });
      });
  }
  $(protect);
  $(document.body).on(
    'woocommerce_variations_loaded woocommerce_variations_added',
    protect
  );
})(jQuery);
