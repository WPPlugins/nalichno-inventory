(function () {
  'use strict';
  var root = document.querySelector('.nalichno-purchases');
  if (!root) return;
  var words = window.nalichnoPurchaseText || {},
    busy = false,
    pending = null,
    candidate = null;
  var feedback = root.querySelector('.nalichno-po-feedback'),
    pendingBox = root.querySelector('.nalichno-po-pending'),
    review = root.querySelector('.nalichno-po-review');
  if (!review) {
    review = document.createElement('section');
    review.className = 'nalichno-po-review';
    review.hidden = true;
    root.append(review);
  }
  var storageKey = 'nalichno-purchase-' + root.dataset.actor;
  function say(text) {
    feedback.textContent = text || '';
  }
  function make(tag, text, cls) {
    var node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (cls) node.className = cls;
    return node;
  }
  function key() {
    return 'nalichno-purchase-' + crypto.randomUUID();
  }
  function integer(value) {
    if (!/^[1-9][0-9]{0,9}$/.test(value) || Number(value) > 1000000000)
      throw new Error(words.invalid);
    return Number(value);
  }
  function freeze() {
    root.querySelectorAll('button,input,select').forEach(function (el) {
      if (el.classList.contains('nalichno-po-retry')) {
        el.disabled = busy;
        return;
      }
      if (!el.dataset.originalDisabled)
        el.dataset.originalDisabled = el.disabled ? 'yes' : 'no';
      el.disabled =
        busy ||
        !!pending ||
        (!!candidate && !review.contains(el)) ||
        el.dataset.originalDisabled === 'yes';
    });
  }
  function retain(value) {
    // Failure to retain an immutable stock request must prevent sending it.
    if (value) sessionStorage.setItem(storageKey, JSON.stringify(value));
    else sessionStorage.removeItem(storageKey);
    pending = value;
  }
  function showPending() {
    pendingBox.replaceChildren();
    pendingBox.hidden = !pending;
    if (pending) {
      pendingBox.append(
        make('p', words.pending),
        make('pre', JSON.stringify(pending.payload, null, 2))
      );
      var retry = make(
        'button',
        words.retry,
        'button button-primary nalichno-po-retry'
      );
      retry.type = 'button';
      retry.addEventListener('click', function () {
        void executePending();
      });
      pendingBox.append(retry);
    }
    freeze();
  }
  async function api(operation, payload) {
    var response = await fetch(root.dataset.endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
      },
      body: new URLSearchParams({
        action: 'nalichno_purchase',
        nonce: root.dataset.nonce,
        operation: operation,
        payload: JSON.stringify(payload)
      })
    });
    var result = await response.json();
    if (!result.success) {
      var error = new Error(
        (result.data && result.data.message) || words.invalid
      );
      error.certain = result.data && result.data.uncertain === false;
      throw error;
    }
    return result.data;
  }
  async function executePending() {
    if (busy || !pending) return;
    busy = true;
    freeze();
    say(words.saving);
    try {
      sessionStorage.setItem(storageKey, JSON.stringify(pending));
      var result = await api(pending.operation, pending.payload);
      retain(null);
      showPending();
      if (result.url) {
        window.location.assign(result.url);
        return;
      }
    } catch (error) {
      if (error.certain) {
        try {
          retain(null);
        } catch (_) {}
        if (review) review.hidden = true;
        candidate = null;
      }
      say(error.message || words.pending);
      showPending();
    } finally {
      busy = false;
      freeze();
    }
  }
  function submit(operation, payload) {
    if (busy || pending) return;
    try {
      payload.key = payload.key || key();
      retain({ operation: operation, payload: payload });
      showPending();
      void executePending();
    } catch (_) {
      say(words.pending);
      pending = pending || { operation: operation, payload: payload };
      showPending();
    }
  }
  function base(section) {
    return {
      id: Number(section.dataset.id || 0),
      version: Number(section.dataset.version || 0)
    };
  }
  function simpleReview(operation, payload, title) {
    if (busy || pending) return;
    candidate = { operation: operation, payload: payload };
    review.replaceChildren(make('h3', words.review), make('p', title));
    var confirm = make('button', words.confirm, 'button button-primary');
    confirm.type = 'button';
    confirm.addEventListener('click', function () {
      var chosen = candidate;
      if (!chosen) return;
      candidate = null;
      submit(
        chosen.operation,
        Object.assign({}, chosen.payload, { confirmed: true })
      );
    });
    var back = make('button', words.back, 'button');
    back.type = 'button';
    back.addEventListener('click', function () {
      candidate = null;
      review.hidden = true;
      freeze();
    });
    review.append(confirm, back);
    review.hidden = false;
    freeze();
    review.scrollIntoView({ block: 'nearest' });
  }
  try {
    pending = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
    if (
      pending &&
      (!pending.payload ||
        typeof pending.operation !== 'string' ||
        typeof pending.payload.key !== 'string')
    )
      throw new Error();
  } catch (_) {
    say(words.pending);
    root.querySelectorAll('button,input,select').forEach(function (el) {
      el.disabled = true;
    });
    return;
  }
  if (pending) showPending();
  var editor = root.querySelector('.nalichno-po-editor');
  if (editor) {
    var search = editor.querySelector('.nalichno-po-product-search'),
      results = editor.querySelector('.nalichno-po-results'),
      tbody = editor.querySelector('.nalichno-po-draft-lines');
    function removeButtons() {
      tbody.querySelectorAll('.nalichno-po-remove').forEach(function (button) {
        button.onclick = function () {
          button.closest('tr').remove();
        };
      });
    }
    function add(item) {
      if (tbody.querySelector('[data-product="' + item.id + '"]')) return;
      if (tbody.children.length >= 100) {
        say(words.invalid);
        return;
      }
      var tr = make('tr');
      tr.dataset.product = item.id;
      tr.append(make('td', item.label));
      var td = make('td'),
        quantity = make('input');
      quantity.type = 'number';
      quantity.min = '1';
      quantity.max = '1000000000';
      quantity.value = '1';
      quantity.className = 'nalichno-po-expected';
      quantity.setAttribute('aria-label', words.expected);
      quantity.disabled = editor.dataset.type === 'direct';
      td.append(quantity);
      tr.append(td);
      var actions = make('td'),
        remove = make('button', words.remove, 'button nalichno-po-remove');
      remove.type = 'button';
      actions.append(remove);
      tr.append(actions);
      tbody.append(tr);
      removeButtons();
      search.value = '';
      results.replaceChildren();
      search.focus();
    }
    async function find(scan) {
      if (busy || pending || !search.value.trim()) return;
      busy = true;
      freeze();
      var query = search.value.trim();
      try {
        var data = await api('search', { query: query });
        results.replaceChildren();
        var exact = data.products.filter(function (p) {
          return p.sku === query || String(p.id) === query;
        });
        if (scan && exact.length === 1) add(exact[0]);
        else if (!data.products.length) results.append(make('p', words.empty));
        else
          data.products.forEach(function (item) {
            var b = make('button', item.label, 'button');
            b.type = 'button';
            b.addEventListener('click', function () {
              add(item);
            });
            results.append(b);
          });
      } catch (error) {
        say(error.message);
      } finally {
        busy = false;
        freeze();
      }
    }
    editor
      .querySelector('.nalichno-po-search')
      .addEventListener('click', function () {
        void find(false);
      });
    search.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
        void find(true);
      }
    });
    removeButtons();
    editor
      .querySelector('.nalichno-po-save')
      .addEventListener('click', function () {
        try {
          var p = base(editor);
          p.type = editor.dataset.type;
          p.meta = {};
          editor.querySelectorAll('[data-meta]').forEach(function (el) {
            p.meta[el.dataset.meta] = el.value;
          });
          p.items = Array.from(tbody.children).map(function (row) {
            return {
              product: Number(row.dataset.product),
              quantity:
                p.type === 'direct'
                  ? 0
                  : integer(row.querySelector('input').value)
            };
          });
          if (!p.items.length) throw new Error(words.invalid);
          submit('draft', p);
        } catch (error) {
          say(error.message);
        }
      });
  }
  var movement = root.querySelector('.nalichno-po-movement');
  if (movement) {
    var bins = JSON.parse(
      movement.querySelector('.nalichno-po-bin-data').textContent
    );
    movement
      .querySelectorAll('.nalichno-po-add-bin')
      .forEach(function (button) {
        button.addEventListener('click', function () {
          var item = button.closest('.nalichno-po-item'),
            split = make('div', undefined, 'nalichno-po-split'),
            label = make('label', words.bin),
            input = make('input'),
            options = make('div', undefined, 'nalichno-po-bin-options');
          input.type = 'search';
          input.className = 'nalichno-po-bin';
          input.autocomplete = 'off';
          input.setAttribute('role', 'combobox');
          input.setAttribute('aria-label', words.bin);
          input.setAttribute('aria-expanded', 'false');
          label.append(input);
          split.append(label);
          options.hidden = true;
          options.setAttribute('role', 'listbox');
          split.append(options);
          var qtyLabel = make('label', words.quantity),
            qty = make('input');
          qty.type = 'number';
          qty.min = '1';
          qty.max = '1000000000';
          qty.className = 'nalichno-po-bin-units';
          qtyLabel.append(qty);
          split.append(qtyLabel);
          var remove = make('button', words.remove, 'button');
          remove.type = 'button';
          remove.addEventListener('click', function () {
            split.remove();
          });
          split.append(remove);
          item.querySelector('.nalichno-po-splits').append(split);
          function choose(bin) {
            input.value = bin.label;
            input.dataset.bin = String(bin.id);
            options.hidden = true;
            input.setAttribute('aria-expanded', 'false');
          }
          function show() {
            delete input.dataset.bin;
            var q = input.value.trim().toLocaleLowerCase();
            options.replaceChildren();
            bins
              .filter(function (bin) {
                return (
                  !q ||
                  (bin.label + ' ' + bin.name).toLocaleLowerCase().includes(q)
                );
              })
              .forEach(function (bin) {
                var choice = make('button', bin.label, 'button');
                choice.type = 'button';
                choice.setAttribute('role', 'option');
                choice.addEventListener('mousedown', function (e) {
                  e.preventDefault();
                });
                choice.addEventListener('click', function () {
                  choose(bin);
                });
                options.append(choice);
              });
            options.hidden = !options.children.length;
            input.setAttribute('aria-expanded', String(!options.hidden));
          }
          input.addEventListener('input', show);
          input.addEventListener('focus', function () {
            if (!input.dataset.bin) show();
          });
          input.addEventListener('blur', function () {
            options.hidden = true;
            input.setAttribute('aria-expanded', 'false');
          });
          input.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
              options.hidden = true;
              return;
            }
            if (event.key !== 'Enter') return;
            event.preventDefault();
            var exact = bins.filter(function (b) {
              return (
                b.code === input.value.trim() || b.label === input.value.trim()
              );
            });
            if (exact.length === 1) choose(exact[0]);
            else say(words.select);
          });
          input.focus();
        });
      });
    movement
      .querySelector('.nalichno-po-preview')
      .addEventListener('click', async function () {
        if (busy || pending) return;
        try {
          var p = base(movement);
          p.movement = movement.dataset.operation;
          p.reference = movement
            .querySelector('.nalichno-po-evidence')
            .value.trim();
          if (!p.reference) throw new Error(words.invalid);
          p.lines = Array.from(movement.querySelectorAll('.nalichno-po-item'))
            .filter(function (item) {
              return item.querySelector('.nalichno-po-actual').value !== '';
            })
            .map(function (item) {
              return {
                product: Number(item.dataset.product),
                quantity: integer(
                  item.querySelector('.nalichno-po-actual').value
                ),
                bins: Array.from(
                  item.querySelectorAll('.nalichno-po-split')
                ).map(function (split) {
                  var id = split.querySelector('.nalichno-po-bin').dataset.bin;
                  if (!id) throw new Error(words.select);
                  return {
                    bin: Number(id),
                    quantity: integer(
                      split.querySelector('.nalichno-po-bin-units').value
                    )
                  };
                })
              };
            });
          if (!p.lines.length) throw new Error(words.invalid);
          busy = true;
          freeze();
          var data = await api('preview', p);
          candidate = { operation: p.movement, payload: p };
          review.innerHTML = data.review;
          review
            .querySelector('.nalichno-po-commit')
            .addEventListener('click', function () {
              if (!candidate) return;
              var chosen = candidate;
              candidate = null;
              submit(
                chosen.operation,
                Object.assign({}, chosen.payload, { confirmed: true })
              );
            });
          review
            .querySelector('.nalichno-po-back')
            .addEventListener('click', function () {
              candidate = null;
              review.hidden = true;
              freeze();
            });
          review.hidden = false;
          review.scrollIntoView({ block: 'nearest' });
        } catch (error) {
          say(error.message);
        } finally {
          busy = false;
          freeze();
        }
      });
  }
  root.querySelectorAll('.nalichno-po-operation').forEach(function (button) {
    button.addEventListener('click', function () {
      var section = button.closest('.nalichno-po-state-actions'),
        p = section ? base(section) : {};
      var reasonInput = section
        ? section.querySelector('.nalichno-po-reason')
        : null;
      p.reason = reasonInput ? reasonInput.value.trim() : '';
      if (['cancel', 'stop'].includes(button.dataset.op) && !p.reason) {
        say(words.invalid);
        return;
      }
      simpleReview(
        button.dataset.op,
        p,
        button.textContent + (p.reason ? ' — ' + p.reason : '')
      );
    });
  });
})();
