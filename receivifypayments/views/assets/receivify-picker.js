/*
 * Receivify coin picker: the search box.
 * GENERATED copy: the source is scripts/plugin-assets/receivify-picker.js in the
 * Receivify repo (scripts/build-plugin-assets.mjs copies it into every plugin).
 *
 * Markup contract (any element names, these attributes):
 *   [data-receivify-picker]        the picker root (a fieldset)
 *   [data-receivify-coin-search]   the text input
 *   [data-receivify-search]        on each coin card: the words it matches
 *                                  (symbol, name, network, ticker), lowercase
 *   [data-receivify-group]         an optional category wrapper
 *   [data-receivify-empty]         an optional "no match" message
 *
 * Event delegation on the document, so it keeps working when a checkout
 * re-renders the payment box with AJAX. A hidden card keeps its radio, so a
 * coin selected before filtering stays selected. Plain ES5, no dependencies.
 */
(function () {
  function closest(el, attr) {
    while (el && el.nodeType === 1) {
      if (el.hasAttribute(attr)) return el;
      el = el.parentNode;
    }
    return null;
  }

  function filter(input) {
    var root = closest(input, 'data-receivify-picker');
    if (!root) return;
    var words = String(input.value || '').toLowerCase().replace(/^\s+|\s+$/g, '').split(/\s+/);
    var cards = root.querySelectorAll('[data-receivify-search]');
    var shown = 0;
    for (var i = 0; i < cards.length; i++) {
      var hay = cards[i].getAttribute('data-receivify-search') || '';
      var ok = true;
      for (var w = 0; w < words.length; w++) {
        if (words[w] && hay.indexOf(words[w]) === -1) { ok = false; break; }
      }
      cards[i].hidden = !ok;
      if (ok) shown++;
    }
    var groups = root.querySelectorAll('[data-receivify-group]');
    for (var g = 0; g < groups.length; g++) {
      groups[g].hidden = !groups[g].querySelector('[data-receivify-search]:not([hidden])');
    }
    var empty = root.querySelector('[data-receivify-empty]');
    if (empty) empty.hidden = shown !== 0;
  }

  document.addEventListener('input', function (e) {
    if (e.target && e.target.hasAttribute && e.target.hasAttribute('data-receivify-coin-search')) filter(e.target);
  });
  // Enter in the search box must not submit the checkout form.
  document.addEventListener('keydown', function (e) {
    if ((e.key === 'Enter' || e.keyCode === 13) && e.target && e.target.hasAttribute && e.target.hasAttribute('data-receivify-coin-search')) e.preventDefault();
  });
})();
