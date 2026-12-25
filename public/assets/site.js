/* OxyFit product website — navigation, pricing switcher, feature explorer and contact form. */
(function () {
  'use strict';

  var apiMeta = document.querySelector('meta[name="oxy-api"]');
  var API = (apiMeta && apiMeta.content) || '../api';
  var contactEmailMeta = document.querySelector('meta[name="oxy-contact-email"]');
  var CONTACT_EMAIL = (contactEmailMeta && contactEmailMeta.content) || 'oxyfit@conzex.com';
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var fineHover = window.matchMedia('(hover: hover) and (pointer: fine)');

  function money(n) {
    return '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN');
  }

  /* ---------- Header + mega menu ---------- */
  function initHeader() {
    var header = $('[data-header]');
    if (!header) return;
    var onScroll = function () { header.classList.toggle('is-scrolled', window.scrollY > 8); };
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });

    var items = $$('[data-mega]', header);
    var scrim = $('[data-mega-scrim]');
    var openTimer = null;
    var closeTimer = null;

    function setOpen(item, open) {
      item.classList.toggle('is-open', open);
      var btn = $('.nav-trigger', item);
      if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function closeAll(except) {
      items.forEach(function (it) { if (it !== except) setOpen(it, false); });
      if (scrim) scrim.classList.toggle('is-visible', !!except);
    }
    function open(item) {
      closeAll(item);
      setOpen(item, true);
    }

    items.forEach(function (item) {
      var btn = $('.nav-trigger', item);
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        clearTimeout(openTimer);
        if (item.classList.contains('is-open')) closeAll(null); else open(item);
      });
      item.addEventListener('mouseenter', function () {
        if (!fineHover.matches) return;
        clearTimeout(closeTimer);
        clearTimeout(openTimer);
        openTimer = setTimeout(function () { open(item); }, 90);
      });
      item.addEventListener('mouseleave', function () {
        if (!fineHover.matches) return;
        clearTimeout(openTimer);
        closeTimer = setTimeout(function () { if (item.classList.contains('is-open')) closeAll(null); }, 220);
      });
      item.addEventListener('focusout', function (e) {
        if (item.contains(e.relatedTarget)) return;
        setTimeout(function () {
          if (item.contains(document.activeElement)) return;
          setOpen(item, false);
          if (scrim && !items.some(function (i) { return i.classList.contains('is-open'); })) scrim.classList.remove('is-visible');
        }, 0);
      });
      item.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { closeAll(null); btn.focus(); }
        if (e.key === 'ArrowDown' && document.activeElement === btn) {
          e.preventDefault();
          open(item);
          var first = $('.mega a', item);
          if (first) first.focus();
        }
      });
    });
    document.addEventListener('click', function (e) {
      if (!e.target.closest('[data-mega]')) closeAll(null);
    });
    if (scrim) scrim.addEventListener('click', function () { closeAll(null); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(null); });
    $$('.mega a', header).forEach(function (a) { a.addEventListener('click', function () { closeAll(null); }); });

    var toggle = $('[data-nav-toggle]');
    var mobile = $('#mobile-nav');
    if (toggle && mobile) {
      var setMobile = function (show) {
        mobile.toggleAttribute('hidden', !show);
        toggle.setAttribute('aria-expanded', show ? 'true' : 'false');
        toggle.setAttribute('aria-label', show ? 'Close menu' : 'Open menu');
        $('.material-symbols-outlined', toggle).textContent = show ? 'close' : 'menu';
        document.body.style.overflow = show ? 'hidden' : '';
      };
      toggle.addEventListener('click', function () { setMobile(mobile.hasAttribute('hidden')); });
      $$('a', mobile).forEach(function (a) { a.addEventListener('click', function () { setMobile(false); }); });
      window.addEventListener('resize', function () { if (window.innerWidth > 1080 && !mobile.hasAttribute('hidden')) setMobile(false); });
    }
  }

  /* ---------- Reveal + rotator ---------- */
  function initReveal() {
    var els = $$('.reveal');
    if (!('IntersectionObserver' in window)) { els.forEach(function (el) { el.classList.add('is-in'); }); return; }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) { if (en.isIntersecting) { en.target.classList.add('is-in'); io.unobserve(en.target); } });
    }, { rootMargin: '0px 0px -8% 0px' });
    els.forEach(function (el) { io.observe(el); });
  }

  function initRotator() {
    var el = $('[data-rotator]');
    if (!el) return;
    var words;
    try { words = JSON.parse(el.getAttribute('data-rotator') || '[]'); } catch (_) { words = []; }
    if (words.length < 2 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var i = 0;
    setInterval(function () {
      i = (i + 1) % words.length;
      var span = document.createElement('span');
      span.className = 'rotator-word';
      span.textContent = words[i];
      el.replaceChildren(span);
    }, 2600);
  }

  /* ---------- Pricing switcher ---------- */
  function initPricing() {
    var root = $('[data-pricing]');
    if (!root) return;
    var data;
    try { data = JSON.parse(($('#pricing-data') || {}).textContent || '{}'); } catch (_) { data = {}; }
    var plans = data.plans || [];
    if (!plans.length) return;
    var base = Number(data.baseMonthly) || 0;
    var buttons = $$('[data-cycle]', root);
    var params = new URLSearchParams(location.search);

    function render(id, push) {
      var p = plans.filter(function (x) { return x.id === id; })[0] || plans[0];
      var months = Math.max(1, Number(p.months) || 1);
      var perMonth = Number(p.price) / months;
      var saving = Math.max(0, base * months - Number(p.price));
      buttons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-cycle') === p.id ? 'true' : 'false'); });
      var set = function (sel, text) { var n = $(sel, root); if (n) n.textContent = text; };
      set('[data-plan-name]', p.name + ' plan');
      set('[data-plan-price]', money(p.price));
      set('[data-plan-period]', months === 1 ? '/ month' : '/ ' + months + ' months');
      set('[data-plan-summary]', p.summary || '');
      var meta = $('[data-plan-meta]', root);
      if (meta) {
        meta.replaceChildren(months === 1 ? 'Billed monthly. ' : 'Works out to ' + money(perMonth) + ' / month. ');
        if (saving > 0) {
          var s = document.createElement('span');
          s.className = 'save';
          s.textContent = 'You save ' + money(saving) + '.';
          meta.append(s);
        }
      }
      var badge = $('[data-plan-badge]', root);
      if (badge) { badge.textContent = p.badge || ''; badge.hidden = !p.badge; }
      var cta = $('[data-plan-cta]', root);
      if (cta) cta.href = 'demo?plan=' + encodeURIComponent(p.id);
      $$('[data-plan-row]').forEach(function (r) { r.classList.toggle('is-current', r.getAttribute('data-plan-row') === p.id); });
      if (push && history.replaceState) {
        var u = new URL(location.href);
        u.searchParams.set('cycle', p.id);
        history.replaceState(null, '', u);
      }
    }
    buttons.forEach(function (b) { b.addEventListener('click', function () { render(b.getAttribute('data-cycle'), true); }); });
    $$('[data-plan-row]').forEach(function (r) {
      var choose = function () { render(r.getAttribute('data-plan-row'), true); root.scrollIntoView({ behavior: 'smooth', block: 'start' }); };
      r.addEventListener('click', choose);
      r.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); choose(); }
      });
    });
    var start = params.get('cycle');
    var popular = plans.filter(function (x) { return x.popular; })[0];
    render(start && plans.some(function (x) { return x.id === start; }) ? start : (popular ? popular.id : plans[0].id), false);
  }

  /* ---------- Feature explorer (accordion + search) ---------- */
  function initFeatureExplorer() {
    var root = $('[data-feature-explorer]');
    if (!root) return;
    var groups = $$('details.acc', root);
    var search = $('[data-feature-search]', root);
    var toggleAll = $('[data-toggle-all]', root);
    var empty = $('[data-feature-empty]', root);

    function openFromHash() {
      var id = decodeURIComponent(location.hash.replace('#', ''));
      var target = id ? document.getElementById(id) : null;
      if (target && target.matches('details.acc')) {
        target.open = true;
        setTimeout(function () { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 40);
      }
    }
    openFromHash();
    window.addEventListener('hashchange', openFromHash);

    function syncToggleLabel() {
      if (!toggleAll) return;
      var visible = groups.filter(function (g) { return !g.hidden; });
      toggleAll.textContent = visible.length && visible.every(function (g) { return g.open; }) ? 'Collapse all' : 'Expand all';
    }
    groups.forEach(function (g) { g.addEventListener('toggle', syncToggleLabel); });
    if (toggleAll) {
      toggleAll.addEventListener('click', function () {
        var visible = groups.filter(function (g) { return !g.hidden; });
        var allOpen = visible.every(function (g) { return g.open; });
        visible.forEach(function (g) { g.open = !allOpen; });
        syncToggleLabel();
      });
    }

    function highlight(node, q) {
      var text = node.getAttribute('data-raw');
      if (text === null) { text = node.textContent; node.setAttribute('data-raw', text); }
      if (!q) { node.textContent = text; return; }
      node.replaceChildren();
      var lower = text.toLowerCase();
      var i = 0;
      var at;
      while ((at = lower.indexOf(q, i)) !== -1) {
        node.append(text.slice(i, at));
        var m = document.createElement('mark');
        m.textContent = text.slice(at, at + q.length);
        node.append(m);
        i = at + q.length;
      }
      node.append(text.slice(i));
    }

    if (search) {
      search.addEventListener('input', function () {
        var q = search.value.trim().toLowerCase();
        var shown = 0;
        groups.forEach(function (g) {
          var groupHit = q !== '' && ($('.acc-title', g).textContent || '').toLowerCase().indexOf(q) !== -1;
          var anyItem = false;
          $$('.acc-item', g).forEach(function (it) {
            var hit = !q || groupHit || it.textContent.toLowerCase().indexOf(q) !== -1;
            it.hidden = !hit;
            if (hit) anyItem = true;
            $$('[data-hl]', it).forEach(function (n) { highlight(n, q); });
          });
          g.hidden = !anyItem;
          if (q && anyItem) g.open = true;
          if (anyItem) shown += 1;
        });
        if (empty) empty.hidden = shown !== 0;
        syncToggleLabel();
      });
    }
    syncToggleLabel();
  }

  /* ---------- Contact / demo form ---------- */
  function initContactForm() {
    var form = $('[data-contact-form]');
    if (!form) return;
    var status = $('[data-form-status]', form);
    var qEl = $('[data-captcha-question]', form);
    var refresh = $('[data-captcha-refresh]', form);
    var submit = $('[data-submit]', form);
    var state = { token: '', sending: false };
    var params = new URLSearchParams(location.search);

    function preselect(name, value) {
      var sel = form.elements[name];
      if (sel && value && Array.prototype.some.call(sel.options, function (o) { return o.value === value; })) sel.value = value;
    }
    preselect('type', params.get('type'));
    preselect('plan', params.get('plan'));
    var btype = form.elements.businessType;
    if (btype && params.get('business')) {
      Array.prototype.forEach.call(btype.options, function (o) { if (o.getAttribute('data-id') === params.get('business')) btype.value = o.value; });
    }

    function fieldOf(name) { return form.elements[name]; }
    function setError(name, msg) {
      var el = fieldOf(name);
      if (!el) return;
      var wrap = el.closest('.field');
      var err = wrap ? $('.field-error', wrap) : null;
      if (wrap) wrap.classList.toggle('has-error', !!msg);
      if (err) err.textContent = msg || '';
      el.setAttribute('aria-invalid', msg ? 'true' : 'false');
    }
    function showStatus(kind, msg) {
      if (!status) return;
      status.className = 'form-status ' + (kind === 'ok' ? 'ok' : 'err');
      var ic = document.createElement('span');
      ic.className = 'material-symbols-outlined';
      ic.textContent = kind === 'ok' ? 'check_circle' : 'error';
      var tx = document.createElement('span');
      tx.textContent = msg;
      status.replaceChildren(ic, tx);
      status.hidden = false;
      status.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    function setQuestion(text) {
      if (!qEl) return;
      var ic = document.createElement('span');
      ic.className = 'material-symbols-outlined';
      ic.textContent = 'shield';
      qEl.replaceChildren(ic, text);
    }

    function loadCaptcha() {
      state.token = '';
      setQuestion('Loading…');
      if (fieldOf('captchaAnswer')) fieldOf('captchaAnswer').value = '';
      if (refresh) refresh.disabled = true;
      return fetch(API + '/public/captcha', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('HTTP ' + r.status)); })
        .then(function (d) {
          state.token = d.captchaToken || d.token || '';
          if (!state.token) throw new Error('no token');
          var q = d.question || ('What is ' + d.num1 + ' + ' + d.num2 + '?');
          setQuestion(q.replace(/^What is\s*/i, '').replace(/\?$/, '') + ' = ?');
        })
        .catch(function () {
          setQuestion('Unavailable');
          setError('captchaAnswer', 'The security check could not load. Select "New check" to try again.');
        })
        .finally(function () { if (refresh) refresh.disabled = false; });
    }

    function value(n) { return ((fieldOf(n) || {}).value || '').trim(); }
    function validate() {
      var ok = true;
      ['name', 'email', 'phone', 'message', 'captchaAnswer'].forEach(function (n) { setError(n, ''); });
      if (value('name').length < 2) { setError('name', 'Please enter your full name.'); ok = false; }
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(value('email'))) { setError('email', 'Please enter a valid email address.'); ok = false; }
      var digits = value('phone').replace(/\D/g, '');
      if (value('phone') && (digits.length < 10 || digits.length > 15)) { setError('phone', 'Enter 10 to 15 digits, or leave it blank.'); ok = false; }
      if (value('message').length < 10) { setError('message', 'Please add a few more details (at least 10 characters).'); ok = false; }
      if (!/^\d+$/.test(value('captchaAnswer'))) { setError('captchaAnswer', 'Please answer the security check with a number.'); ok = false; }
      return ok;
    }

    if (refresh) refresh.addEventListener('click', function () { setError('captchaAnswer', ''); loadCaptcha(); });
    ['name', 'email', 'phone', 'message', 'captchaAnswer'].forEach(function (n) {
      var el = fieldOf(n);
      if (el) el.addEventListener('input', function () { setError(n, ''); });
    });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (state.sending) return;
      if (status) status.hidden = true;
      if (!validate()) {
        var bad = $('.has-error .input, .has-error .textarea', form);
        if (bad) bad.focus();
        return;
      }
      if (!state.token) { loadCaptcha(); setError('captchaAnswer', 'Please answer the new security check.'); return; }
      var business = value('business');
      var payload = {
        type: value('type') || 'general',
        name: value('name'),
        email: value('email'),
        phone: value('phone'),
        subject: value('subject') || (business ? 'Enquiry from ' + business : ''),
        plan: value('plan'),
        message: [business ? 'Business: ' + business : '', value('businessType') ? 'Business type: ' + value('businessType') : '', value('message')].filter(Boolean).join('\n'),
        website: value('website'),
        captchaToken: state.token,
        captchaAnswer: value('captchaAnswer')
      };
      state.sending = true;
      var label = submit ? submit.textContent : '';
      if (submit) { submit.disabled = true; submit.textContent = 'Sending…'; }
      fetch(API + '/public/contact', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload)
      })
        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (res) {
          if (res.ok && res.d.success) {
            form.reset();
            showStatus('ok', res.d.message || 'Thank you. We will be in touch shortly.');
          } else {
            var msg = res.d.error || 'We could not send your message. Please try again.';
            if (/security|captcha|verification/i.test(msg)) setError('captchaAnswer', 'That answer was not right. Please try the new check.');
            else showStatus('err', msg);
          }
          loadCaptcha();
        })
        .catch(function () {
          showStatus('err', 'Network error. Please check your connection, or email ' + CONTACT_EMAIL + '.');
          loadCaptcha();
        })
        .finally(function () {
          state.sending = false;
          if (submit) { submit.disabled = false; submit.textContent = label; }
        });
    });

    loadCaptcha();
  }

  function boot() {
    initHeader();
    initReveal();
    initRotator();
    initPricing();
    initFeatureExplorer();
    initContactForm();
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, { once: true });
  else boot();
})();
