(function ($) {
  'use strict';
  var words = window.nalichnoAllocationText || {};
  var sequence = 0;
  function mount(root) {
    if (root.dataset.initialized) return;
    root.dataset.initialized = '1';
    var tabs = Array.from(root.querySelectorAll('[data-stock-tab]'));
    var panels = Array.from(root.querySelectorAll('[data-stock-panel]'));
    function activateTab(name, focus) {
      tabs.forEach(function (tab) { var activeTab = tab.dataset.stockTab === name; tab.setAttribute('aria-selected', String(activeTab)); tab.tabIndex = activeTab ? 0 : -1; if (activeTab && focus) tab.focus(); });
      panels.forEach(function (panel) { panel.hidden = panel.dataset.stockPanel !== name; });
    }
    tabs.forEach(function (tab, index) {
      tab.addEventListener('click', function (event) { event.preventDefault(); activateTab(tab.dataset.stockTab); });
      tab.addEventListener('keydown', function (event) {
        var next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : event.key === 'ArrowRight' ? (index + 1) % tabs.length : event.key === 'ArrowLeft' ? (index + tabs.length - 1) % tabs.length : -1;
        if (next < 0) return; event.preventDefault(); event.stopPropagation(); activateTab(tabs[next].dataset.stockTab, true);
      });
    });
    activateTab('quantities');
    var input = root.querySelector('.nalichno-bin-input');
    var quantity = root.querySelector('.nalichno-allocation-quantity');
    var source = root.querySelector('.nalichno-allocation-source');
    var available = root.querySelector('.nalichno-source-available');
    var list = root.querySelector('.nalichno-bin-options');
    var allocate = root.querySelector('.nalichno-quick-allocate');
    var refresh = root.querySelector('.nalichno-allocation-refresh');
    var feedback = root.querySelector('.nalichno-allocation-feedback');
    var config = root.querySelector('.nalichno-allocation-options');
    var bins = config ? JSON.parse(config.textContent) : [];
    var selected = 0, active = -1, visible = [], busy = false, stale = false, pending = null;
    var storageKey = 'nalichno-quick-' + root.dataset.actor + '-' + root.dataset.product;
    var originalLabel = allocate ? allocate.textContent : '';
    // Ignore browser-restored bin choices. Only an immutable pending request may restore a move.
    if (source) source.value = '0';
    // Woo's delegated variation change handler must not dirty the catalogue form.
    ['input', 'change'].forEach(function (name) {
      root.addEventListener(name, function (event) {
        if (event.target.matches('.nalichno-bin-input, .nalichno-allocation-quantity, .nalichno-allocation-source')) event.stopPropagation();
      });
    });
    try { pending = JSON.parse(sessionStorage.getItem(storageKey) || 'null'); } catch (e) { stale = true; }
    function say(text) { feedback.textContent = text || ''; }
    if (stale) say(words.storage);
    function limit() { return source && source.value !== '' ? Number(source.selectedOptions[0].dataset.quantity || 0) : 0; }
    function valid() {
      return source && source.value !== '' && selected > 0 && selected !== Number(source.value) && quantity && /^[1-9][0-9]{0,9}$/.test(quantity.value) && Number(quantity.value) <= limit();
    }
    function controls() {
      var chosen = source && source.value !== '';
      if (source) source.disabled = busy || !!pending || stale || source.options.length < 1;
      if (input) input.disabled = busy || !!pending || stale || !chosen;
      if (quantity) { quantity.disabled = busy || !!pending || stale || !chosen; quantity.max = String(limit()); }
      if (available) available.textContent = chosen ? ((source.value === '0' ? words.availableAllocate : words.available) || words.available || '').replace('%d', String(limit())) : words.chooseSource;
      if (refresh) refresh.disabled = busy || !!pending;
      if (allocate) { allocate.disabled = busy || stale || (!pending && !valid()); allocate.textContent = busy ? words.saving : (pending ? words.retry : (source && Number(source.value) > 0 ? (words.move || originalLabel) : originalLabel)); }
    }
    function close() { if (list) { list.hidden = true; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); } active = -1; }
    function choose(bin) { selected = bin.id; input.value = bin.label; say(''); close(); controls(); }
    function mark() {
      Array.prototype.forEach.call(list.children, function (li, index) { li.firstChild.setAttribute('aria-selected', String(index === active)); });
      if (active >= 0) input.setAttribute('aria-activedescendant', list.children[active].firstChild.id);
    }
    function show() {
      if (!input || input.disabled) return;
      var search = input.value.trim().toLocaleLowerCase();
      visible = bins.filter(function (bin) { return bin.id !== Number(source.value) && (!search || (bin.label + ' ' + bin.name).toLocaleLowerCase().indexOf(search) !== -1); });
      list.replaceChildren(); active = -1;
      visible.forEach(function (bin, index) {
        var li = document.createElement('li'), button = document.createElement('button');
        button.type = 'button'; button.className = 'nalichno-bin-option'; button.setAttribute('role', 'option'); button.setAttribute('aria-selected', 'false');
        button.id = list.id + '-' + index; button.textContent = bin.label + (bin.name ? ' · ' + bin.name : '');
        button.addEventListener('mousedown', function (event) { event.preventDefault(); });
        button.addEventListener('click', function (event) { event.preventDefault(); choose(bin); }); li.append(button); list.append(li);
      });
      list.hidden = visible.length === 0; input.setAttribute('aria-expanded', String(visible.length > 0));
    }
    if (input) {
      list.id = 'nalichno-bins-' + (++sequence); input.setAttribute('aria-controls', list.id);
      input.addEventListener('focus', show);
      input.addEventListener('input', function () { selected = 0; say(''); show(); controls(); });
      input.addEventListener('blur', function () { close(); });
      input.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); return; }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
          event.preventDefault(); event.stopPropagation(); if (list.hidden) show();
          if (visible.length) { active = event.key === 'ArrowDown' ? (active + 1) % visible.length : (active < 0 ? visible.length - 1 : (active + visible.length - 1) % visible.length); mark(); } return;
        }
        if (event.key !== 'Enter') return;
        event.preventDefault(); event.stopPropagation();
        if (input.disabled) return;
        if (active >= 0 && visible[active]) { choose(visible[active]); return; }
        var text = input.value.trim(); var matches = bins.filter(function (bin) { return bin.code === text || bin.label === text; });
        selected = 0;
        if (matches.length === 1 && matches[0].id !== Number(source.value)) choose(matches[0]);
        else { say(matches.length === 1 ? words.sameBin : (matches.length ? words.ambiguous : words.unknown)); close(); controls(); }
      });
      quantity.addEventListener('input', controls);
      quantity.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); event.stopPropagation(); } });
    }
    if (source) {
      source.addEventListener('change', function () {
        selected = 0; if (input) input.value = ''; if (quantity) quantity.value = ''; say(''); close(); controls();
      });
      source.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); event.stopPropagation(); } });
    }
    function remember(value) {
      try { if (value) sessionStorage.setItem(storageKey, JSON.stringify(value)); else sessionStorage.removeItem(storageKey); return true; }
      catch (e) { say(words.storage); stale = true; controls(); return false; }
    }
    async function request(operation) {
      if (busy || (operation === 'refresh' && pending)) return;
      if (operation === 'allocate' && !pending) {
        if (!valid()) return;
        pending = { product:root.dataset.product, version:root.dataset.version, from:source.value, sourceLabel:source.selectedOptions[0].textContent, bin:String(selected), text:input.value, quantity:quantity.value, key:root.dataset.key };
        if (!remember(pending)) { pending = null; return; }
      }
      busy = true; close(); controls();
      var values = Object.assign({ product:root.dataset.product }, operation === 'allocate' ? pending : {});
      var wireOperation = operation === 'allocate' && Number(pending.from || 0) > 0 ? 'reallocate' : operation;
      Object.assign(values, { action:'nalichno_product_allocation', operation:wireOperation, nonce:root.dataset.nonce });
      try {
        var response = await fetch(root.dataset.endpoint, { method:'POST', credentials:'same-origin', body:new URLSearchParams(values), headers:{ 'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8' } });
        var result = await response.json();
        if (!result.success || !result.data || typeof result.data.html !== 'string') {
          if (operation === 'allocate' && result.data && result.data.uncertain === false) {
            if (remember(null)) pending = null;
            stale = true;
          }
          say(result.data && result.data.message ? result.data.message : words.pending); return;
        }
        if (operation === 'allocate' && !remember(null)) return;
        pending = null;
        // A variation can appear in both the product overview and Variations pane.
        document.querySelectorAll('.nalichno-allocation-block').forEach(function (node) {
          if (node.dataset.product !== root.dataset.product) return;
          var template = document.createElement('template'); template.innerHTML = result.data.html.trim();
          var fresh = template.content.firstElementChild; node.replaceWith(fresh); mount(fresh);
        });
        $(document.body).trigger('nalichno_allocation_updated', [root.dataset.product]);
      } catch (error) { say(words.pending); }
      finally { busy = false; controls(); }
    }
    if (allocate) allocate.addEventListener('click', function (event) { event.preventDefault(); event.stopPropagation(); void request('allocate'); });
    if (refresh) refresh.addEventListener('click', function (event) { event.preventDefault(); event.stopPropagation(); void request('refresh'); });
    if (pending) {
      activateTab('allocation');
      // Same actor/product, same immutable request even after a full page reload.
      if (String(pending.product) !== root.dataset.product || typeof pending.key !== 'string') { stale = true; say(words.storage); }
      else {
        say(words.pending);
        if (source) {
          var requestedSource = String(pending.from || '0');
          if (!Array.prototype.some.call(source.options, function (option) { return option.value === requestedSource; })) {
            var pendingOption = document.createElement('option'); pendingOption.value = requestedSource;
            pendingOption.textContent = pending.sourceLabel || (requestedSource === '0' ? words.unallocated : requestedSource);
            pendingOption.dataset.quantity = '0'; source.append(pendingOption);
          }
          source.value = requestedSource;
        }
        if (input) input.value = pending.text || '';
        if (quantity) quantity.value = pending.quantity || '';
      }
      if (!allocate) {
        allocate = document.createElement('button'); allocate.type = 'button'; allocate.className = 'button button-primary'; root.append(allocate);
        allocate.addEventListener('click', function (event) { event.preventDefault(); event.stopPropagation(); void request('allocate'); });
      }
    }
    controls();
  }
  function boot() { document.querySelectorAll('.nalichno-allocation-block').forEach(mount); }
  $(boot); $(document.body).on('woocommerce_variations_loaded woocommerce_variations_added', boot);
})(jQuery);
