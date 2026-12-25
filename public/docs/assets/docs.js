/* OxyFit Docs — sidebar, mobile drawer and client-side documentation search. */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  function initMenu() {
    var sidebar = $('#docs-sidebar');
    var btn = $('[data-docs-menu]');
    var scrim = $('[data-docs-scrim]');
    if (!sidebar || !btn) return;
    function setOpen(open) {
      sidebar.classList.toggle('is-open', open);
      if (scrim) scrim.classList.toggle('is-visible', open);
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      document.body.classList.toggle('docs-menu-open', open);
    }
    btn.addEventListener('click', function () { setOpen(!sidebar.classList.contains('is-open')); });
    if (scrim) scrim.addEventListener('click', function () { setOpen(false); });
    $$('#docs-sidebar a').forEach(function (a) { a.addEventListener('click', function () { if (window.innerWidth <= 900) setOpen(false); }); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });
    window.addEventListener('resize', function () { if (window.innerWidth > 900) setOpen(false); });
  }

  function initSearch() {
    var indexEl = $('#docs-index');
    var index = [];
    try { index = JSON.parse((indexEl && indexEl.textContent) || '[]') || []; } catch (_) { index = []; }
    var input = $('#docs-search-input');
    var heroInput = $('#docs-hero-search');
    var results = $('#docs-search-results');
    var nav = $('#docs-nav');
    var navItems = $$('[data-nav-item]');
    var groups = $$('[data-nav-group]');

    function filter(q) {
      q = q.trim().toLowerCase();
      // Sidebar filtering
      var visible = 0;
      navItems.forEach(function (li) {
        var hay = ((li.getAttribute('data-title') || '') + ' ' + (li.getAttribute('data-text') || '')).toLowerCase();
        var hit = !q || hay.indexOf(q) !== -1;
        li.hidden = !hit;
        if (hit) visible += 1;
      });
      groups.forEach(function (g) {
        var any = $$('[data-nav-item]', g).some(function (li) { return !li.hidden; });
        g.hidden = !any;
      });
      if (nav) nav.hidden = !!q && visible === 0;
      // Search results panel
      if (!results) return;
      results.replaceChildren();
      if (!q) {
        results.hidden = true;
        return;
      }
      var matches = index.filter(function (item) {
        var hay = ((item.title || '') + ' ' + (item.category || '') + ' ' + (item.summary || '') + ' ' + (item.text || '')).toLowerCase();
        return hay.indexOf(q) !== -1;
      }).slice(0, 8);
      results.hidden = false;
      if (!matches.length) {
        var empty = document.createElement('div');
        empty.className = 'docs-search-empty';
        empty.textContent = 'No guides matched "' + q + '". Try a different keyword.';
        results.appendChild(empty);
        return;
      }
      matches.forEach(function (m) {
        var a = document.createElement('a');
        a.href = m.url;
        var strong = document.createElement('strong');
        strong.textContent = m.title;
        var small = document.createElement('small');
        small.textContent = m.summary || m.category || '';
        a.append(strong, small);
        results.appendChild(a);
      });
    }

    if (input) {
      input.addEventListener('input', function () { filter(input.value); if (heroInput) heroInput.value = input.value; });
    }
    if (heroInput) {
      heroInput.addEventListener('input', function () {
        if (input) input.value = heroInput.value;
        filter(heroInput.value);
        if (window.innerWidth <= 900 && heroInput.value && !$('#docs-sidebar').classList.contains('is-open')) {
          // Keep focus in the hero search; results are only in sidebar on mobile, so show simple navigation on enter.
        }
      });
      heroInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          var q = heroInput.value.trim().toLowerCase();
          var first = index.filter(function (item) {
            return ((item.title || '') + ' ' + (item.summary || '') + ' ' + (item.text || '')).toLowerCase().indexOf(q) !== -1;
          })[0];
          if (q && first) window.location.href = first.url;
        }
      });
    }
    document.addEventListener('keydown', function (e) {
      if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
      var tag = (document.activeElement && document.activeElement.tagName || '').toLowerCase();
      if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
      e.preventDefault();
      if (window.innerWidth <= 900) {
        var sb = $('#docs-sidebar');
        var btn = $('[data-docs-menu]');
        if (sb) sb.classList.add('is-open');
        if (btn) btn.setAttribute('aria-expanded', 'true');
        var scrim = $('[data-docs-scrim]');
        if (scrim) scrim.classList.add('is-visible');
      }
      if (input) { input.focus(); input.select(); }
    });
  }

  function boot() { initMenu(); initSearch(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
  else boot();
})();
