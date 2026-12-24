/**
 * OxyFit Manager — static product website behaviour.
 * Pure vanilla JavaScript, no dependencies. Builds DOM with safe DOM APIs
 * (createElement / textContent) — never innerHTML.
 *
 * Modules (each runs only when its mount element exists on the page):
 *   - Mobile navigation toggle
 *   - Footer year
 *   - Pricing cards, notes and terms (data/pricing.json)
 *   - Interactive RBAC feature matrix (data/features.json)
 *   - Gallery lightbox (<dialog>)
 *   - Contact / demo request form (captcha + /api/public/contact)
 */
(function () {
  'use strict';

  /* ------------------------------------------------------------------------
   * Small DOM helpers
   * ---------------------------------------------------------------------- */
  function el(tag, attrs, children) {
    const node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (key) {
        const value = attrs[key];
        if (value === null || value === undefined || value === false) return;
        if (key === 'text') node.textContent = value;
        else if (key === 'className') node.className = value;
        else node.setAttribute(key, value === true ? '' : String(value));
      });
    }
    appendChildren(node, children);
    return node;
  }

  function appendChildren(node, children) {
    if (children === null || children === undefined) return;
    if (!Array.isArray(children)) children = [children];
    children.forEach(function (child) {
      if (child === null || child === undefined || child === '') return;
      node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
    });
  }

  function icon(name) {
    return el('span', { class: 'material-symbols-outlined', 'aria-hidden': 'true' }, name);
  }

  function setText(selector, text) {
    if (!text) return;
    document.querySelectorAll(selector).forEach(function (node) {
      node.textContent = text;
    });
  }

  /* ------------------------------------------------------------------------
   * Mobile navigation
   * ---------------------------------------------------------------------- */
  function initNav() {
    const toggles = document.querySelectorAll('[data-nav-toggle]');
    if (!toggles.length) return;

    toggles.forEach(function (toggle) {
      const targetId = toggle.getAttribute('aria-controls');
      const nav = (targetId && document.getElementById(targetId)) ||
        (toggle.closest('.site-header') && toggle.closest('.site-header').querySelector('.mobile-nav'));
      if (!nav) return;
      const iconEl = toggle.querySelector('[data-nav-icon]');

      function setOpen(open, restoreFocus) {
        nav.classList.toggle('is-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
        if (iconEl) iconEl.textContent = open ? 'close' : 'menu';
        if (!open && restoreFocus) toggle.focus();
      }

      toggle.addEventListener('click', function () {
        setOpen(!nav.classList.contains('is-open'));
      });

      nav.addEventListener('click', function (event) {
        if (event.target.closest('a')) setOpen(false);
      });

      document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && nav.classList.contains('is-open')) setOpen(false, true);
      });

      document.addEventListener('click', function (event) {
        if (!nav.classList.contains('is-open')) return;
        if (nav.contains(event.target) || toggle.contains(event.target)) return;
        setOpen(false);
      });

      if (window.matchMedia) {
        const mq = window.matchMedia('(min-width: 961px)');
        const onChange = function (e) { if (e.matches) setOpen(false); };
        if (mq.addEventListener) mq.addEventListener('change', onChange);
        else if (mq.addListener) mq.addListener(onChange);
      }
    });
  }

  /* ------------------------------------------------------------------------
   * Footer year
   * ---------------------------------------------------------------------- */
  function initYear() {
    const year = String(new Date().getFullYear());
    document.querySelectorAll('[data-year]').forEach(function (node) {
      node.textContent = year;
    });
  }

  /* ------------------------------------------------------------------------
   * Pricing (public/data/pricing.json)
   * ---------------------------------------------------------------------- */
  const TERM_META = [
    { key: 'enquiry', icon: 'campaign', title: 'Enquiry & demo requests' },
    { key: 'renewal', icon: 'autorenew', title: 'Renewal' },
    { key: 'cancellation', icon: 'assignment_return', title: 'Cancellation' },
    { key: 'payment', icon: 'payments', title: 'Payment' },
    {
      key: 'config',
      icon: 'tune',
      title: 'Central pricing',
      // Public-facing wording for terms.config (kept free of internal file/role references).
      text: 'Plan amounts and billing options are maintained centrally, so the pricing shown across the website stays consistent.'
    }
  ];

  function formatCount(n, singular, plural) {
    return String(n) + ' ' + (n === 1 ? singular : plural);
  }

  function buildPlanCard(plan) {
    const card = el('article', { class: 'price-card' + (plan.popular ? ' is-popular' : '') });
    if (plan.popular) card.appendChild(el('span', { class: 'price-flag' }, 'Most popular'));
    card.appendChild(el('h3', { class: 'price-name' }, plan.name || ''));
    card.appendChild(el('p', { class: 'price-duration' }, plan.durationLabel || ''));
    card.appendChild(el('div', { class: 'price-amount' }, [
      el('span', { class: 'amount' }, plan.priceDisplay || ''),
      el('span', { class: 'per' }, '/ ' + (plan.durationLabel || ''))
    ]));
    card.appendChild(el('p', { class: 'price-equiv' }, plan.equivalentMonthlyDisplay || ''));

    const meta = el('ul', { class: 'price-meta' });
    [
      ['Billing frequency', plan.billingFrequency],
      ['Billing period', plan.billingPeriodLabel],
      ['Duration', plan.durationLabel],
      ['Auto-renewal', 'Yes']
    ].forEach(function (row) {
      if (!row[1]) return;
      meta.appendChild(el('li', null, [
        el('span', null, row[0]),
        el('span', null, row[1])
      ]));
    });
    card.appendChild(meta);

    const hasSavings = Number(plan.savings) > 0 && plan.savingsDisplay && plan.savingsDisplay !== '—';
    const savings = el('span', { class: 'price-savings' + (hasSavings ? '' : ' is-none') });
    if (hasSavings) {
      savings.appendChild(icon('savings'));
      savings.appendChild(document.createTextNode(plan.savingsDisplay));
    } else {
      savings.appendChild(document.createTextNode('Standard price'));
    }
    card.appendChild(savings);

    if (plan.summary) card.appendChild(el('p', { class: 'price-summary' }, plan.summary));

    const featureList = el('ul', { class: 'price-list' });
    (Array.isArray(plan.features) ? plan.features : []).forEach(function (feature) {
      featureList.appendChild(el('li', null, [
        icon('check_circle'),
        el('span', null, feature)
      ]));
    });
    card.appendChild(featureList);

    const actions = el('div', { style: 'margin-top:auto;display:grid;gap:8px' });
    const query = 'plan=' + encodeURIComponent(plan.id || '') + '&cycle=' + encodeURIComponent(plan.id || '');
    actions.appendChild(el('a', {
      class: 'btn btn-primary btn-block',
      href: 'support.php?type=subscription&' + query
    }, [icon('mail'), document.createTextNode('Enquire')]));
    actions.appendChild(el('a', {
      class: 'btn btn-secondary btn-block',
      href: 'support.php?type=demo&' + query
    }, [icon('calendar_month'), document.createTextNode('Request a demo')]));
    card.appendChild(actions);

    return card;
  }

  function renderTerms(terms) {
    const mount = document.querySelector('[data-terms-grid]');
    if (!mount || !terms) return;
    const fragment = document.createDocumentFragment();
    let rendered = 0;
    TERM_META.forEach(function (meta) {
      const text = meta.text || terms[meta.key];
      if (!text) return;
      fragment.appendChild(el('article', { class: 'term-card' }, [
        el('h3', null, [icon(meta.icon), document.createTextNode(meta.title)]),
        el('p', null, text)
      ]));
      rendered++;
    });
    mount.replaceChildren(fragment);
    if (!rendered) mount.classList.add('hidden');
  }

  function initPricing() {
    const grid = document.querySelector('[data-pricing-grid]');
    if (!grid) return;
    const fallback = document.querySelector('[data-price-fallback]');
    const notesMount = document.querySelector('[data-pricing-notes]');

    fetch('data/pricing.json', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.json();
      })
      .then(function (data) {
        const plans = Array.isArray(data.plans) ? data.plans : [];
        if (!plans.length) throw new Error('No plans configured');
        const fragment = document.createDocumentFragment();
        plans.forEach(function (plan) { fragment.appendChild(buildPlanCard(plan)); });
        grid.replaceChildren(fragment);

        setText('[data-pricing-tax]', data.taxNote);
        setText('[data-pricing-renewal]', data.renewalNote);
        setText('[data-pricing-billing]', data.billingNote);
        if (data.featureGuards) setText('[data-pricing-guard]', data.featureGuards.allPlans);
        renderTerms(data.terms);
        if (notesMount) notesMount.classList.remove('hidden');
      })
      .catch(function () {
        grid.replaceChildren();
        grid.classList.add('hidden');
        if (notesMount) notesMount.classList.add('hidden');
        if (fallback) {
          fallback.classList.remove('hidden');
          fallback.removeAttribute('hidden');
        }
      });
  }

  /* ------------------------------------------------------------------------
   * Interactive RBAC feature matrix (public/data/features.json)
   * ---------------------------------------------------------------------- */
  const NOTE_META = [
    { key: 'availability', icon: 'info' },
    { key: 'billing', icon: 'workspace_premium' },
    { key: 'accuracy', icon: 'verified' }
  ];

  function renderMatrixNotes(notes) {
    const mount = document.querySelector('[data-matrix-notes]');
    if (!mount || !notes) return;
    const list = el('ul');
    let count = 0;
    NOTE_META.forEach(function (meta) {
      if (!notes[meta.key]) return;
      list.appendChild(el('li', null, [icon(meta.icon), el('span', null, notes[meta.key])]));
      count++;
    });
    if (count) {
      mount.replaceChildren(list);
      mount.classList.remove('hidden');
    }
  }

  function initMatrix() {
    const root = document.querySelector('[data-matrix]');
    if (!root) return;

    const searchInput = document.querySelector('[data-matrix-search]');
    const expandBtn = document.querySelector('[data-matrix-expand]');
    const collapseBtn = document.querySelector('[data-matrix-collapse]');
    const emptyEl = document.querySelector('[data-matrix-empty]');
    const liveEl = document.querySelector('[data-matrix-live]');
    const catState = [];

    function setControlsDisabled(disabled) {
      [searchInput, expandBtn, collapseBtn].forEach(function (control) {
        if (control) control.disabled = disabled;
      });
    }

    function showLoadError() {
      setControlsDisabled(true);
      if (emptyEl) {
        emptyEl.textContent = 'The feature matrix could not be loaded right now. Please refresh the page or contact info@oxyfit.app.';
        emptyEl.classList.remove('hidden');
      }
    }

    function buildHead(roles) {
      const head = el('div', { class: 'matrix-head' });
      head.appendChild(el('span', { class: 'head-feature' }, 'Feature & capability'));
      roles.forEach(function (role) {
        const shortName = role.short || role.name || role.key;
        const cell = el('span', { class: 'head-role', title: role.name || shortName });
        if (role.name && role.name !== shortName) {
          cell.appendChild(el('span', { 'aria-hidden': 'true' }, shortName));
          cell.appendChild(el('span', { class: 'sr-only' }, role.name));
        } else {
          cell.textContent = shortName;
        }
        head.appendChild(cell);
      });
      return head;
    }

    function buildFeatureRow(feature, roles) {
      const row = el('div', { class: 'feature-row' });
      row.appendChild(el('div', { class: 'feature-main' }, [
        el('div', { class: 'feature-name' }, feature.name || ''),
        feature.description ? el('div', { class: 'feature-desc' }, feature.description) : null
      ]));
      roles.forEach(function (role) {
        const on = !!(feature.roles && feature.roles[role.key]);
        const stateText = on ? 'Available' : 'Not available';
        const cell = el('div', { class: 'role-cell' });
        cell.appendChild(el('span', { class: 'role-label-mobile' }, role.short || role.name || role.key));
        cell.appendChild(el('span', {
          class: 'flag ' + (on ? 'flag--on' : 'flag--off'),
          title: (role.name || role.short || role.key) + ': ' + stateText
        }, [
          icon(on ? 'check_circle' : 'remove_circle'),
          document.createTextNode(stateText)
        ]));
        row.appendChild(cell);
      });
      return row;
    }

    function buildCategory(category, features, roles, index) {
      const details = el('details', { class: 'cat' });
      if (index === 0) details.open = true;

      const countEl = el('span', { class: 'cat-count' }, formatCount(features.length, 'feature', 'features'));
      const chevron = icon('expand_more');
      chevron.classList.add('cat-chevron');

      const summary = el('summary', { class: 'cat-summary' }, [
        el('span', { class: 'cat-icon' }, icon(category.icon || 'category')),
        el('span', { class: 'cat-title-wrap' }, [
          el('span', { class: 'cat-title' }, category.title || category.id),
          category.description ? el('span', { class: 'cat-desc' }, category.description) : null
        ]),
        countEl,
        chevron
      ]);

      const body = el('div', { class: 'cat-body' });
      const rows = features.map(function (feature) {
        const row = buildFeatureRow(feature, roles);
        body.appendChild(row);
        const haystack = [
          feature.name || '',
          feature.description || '',
          category.title || '',
          category.description || ''
        ].join(' ').toLowerCase();
        return { el: row, haystack: haystack };
      });

      details.appendChild(summary);
      details.appendChild(body);

      catState.push({
        details: details,
        countEl: countEl,
        rows: rows,
        total: features.length,
        openBeforeSearch: null
      });
      return details;
    }

    function applyFilter(rawQuery) {
      const query = String(rawQuery || '').trim().toLowerCase();
      const searching = query.length > 0;
      let totalMatches = 0;
      let categoriesWithMatches = 0;

      catState.forEach(function (cat) {
        if (!searching) {
          cat.details.classList.remove('hidden');
          cat.rows.forEach(function (row) { row.el.classList.remove('hidden'); });
          cat.countEl.textContent = formatCount(cat.total, 'feature', 'features');
          if (cat.openBeforeSearch !== null) {
            cat.details.open = cat.openBeforeSearch;
            cat.openBeforeSearch = null;
          }
          totalMatches += cat.total;
          categoriesWithMatches++;
          return;
        }
        if (cat.openBeforeSearch === null) cat.openBeforeSearch = cat.details.open;
        let matches = 0;
        cat.rows.forEach(function (row) {
          const hit = row.haystack.indexOf(query) !== -1;
          row.el.classList.toggle('hidden', !hit);
          if (hit) matches++;
        });
        cat.details.classList.toggle('hidden', matches === 0);
        if (matches > 0) {
          cat.details.open = true;
          cat.countEl.textContent = matches + ' of ' + cat.total;
          totalMatches += matches;
          categoriesWithMatches++;
        }
      });

      if (emptyEl) {
        emptyEl.classList.toggle('hidden', totalMatches > 0);
        if (totalMatches === 0) {
          const shown = query.length > 60 ? query.slice(0, 60) + '…' : query;
          emptyEl.textContent = 'No capabilities match “' + shown + '”. Try a different keyword such as “attendance”, “fees” or “ID cards”.';
        }
      }
      if (liveEl) {
        if (searching) {
          liveEl.textContent = totalMatches > 0
            ? formatCount(totalMatches, 'capability matches', 'capabilities match') + ' your search across ' + formatCount(categoriesWithMatches, 'category', 'categories') + '.'
            : 'No capabilities match your search.';
        } else {
          liveEl.textContent = '';
        }
      }
    }

    if (expandBtn) {
      expandBtn.addEventListener('click', function () {
        catState.forEach(function (cat) {
          if (!cat.details.classList.contains('hidden')) cat.details.open = true;
        });
      });
    }
    if (collapseBtn) {
      collapseBtn.addEventListener('click', function () {
        catState.forEach(function (cat) { cat.details.open = false; });
      });
    }
    if (searchInput) {
      searchInput.addEventListener('input', function () { applyFilter(searchInput.value); });
    }

    fetch('data/features.json', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.json();
      })
      .then(function (data) {
        const roles = Array.isArray(data.roles) ? data.roles : [];
        const categories = Array.isArray(data.categories) ? data.categories : [];
        const features = Array.isArray(data.features) ? data.features : [];
        if (!roles.length || !categories.length) throw new Error('Feature data incomplete');

        const byCategory = {};
        categories.forEach(function (cat) { byCategory[cat.id] = []; });
        features.forEach(function (feature) {
          if (byCategory[feature.category]) byCategory[feature.category].push(feature);
        });

        const fragment = document.createDocumentFragment();
        fragment.appendChild(buildHead(roles));
        categories.forEach(function (cat, index) {
          const catFeatures = byCategory[cat.id] || [];
          if (!catFeatures.length) return;
          fragment.appendChild(buildCategory(cat, catFeatures, roles, index));
        });
        root.replaceChildren(fragment);

        setText('[data-matrix-total]', String(features.length));
        setText('[data-matrix-cats]', String(catState.length));
        renderMatrixNotes(data.notes);

        if (searchInput && searchInput.value) applyFilter(searchInput.value);
      })
      .catch(showLoadError);
  }

  /* ------------------------------------------------------------------------
   * Gallery lightbox
   * ---------------------------------------------------------------------- */
  function initGallery() {
    const dialog = document.querySelector('[data-lightbox]');
    const cards = Array.prototype.slice.call(document.querySelectorAll('[data-gallery-item]'));
    if (!dialog || !cards.length) return;

    const imgEl = dialog.querySelector('[data-lightbox-img]');
    const titleEl = dialog.querySelector('[data-lightbox-title]');
    const descEl = dialog.querySelector('[data-lightbox-desc]');
    const countEl = dialog.querySelector('[data-lightbox-count]');
    const prevBtn = dialog.querySelector('[data-lightbox-prev]');
    const nextBtn = dialog.querySelector('[data-lightbox-next]');
    const closeBtn = dialog.querySelector('[data-lightbox-close]');
    let current = 0;
    let lastFocus = null;
    let previousOverflow = '';

    function itemAt(index) {
      const card = cards[index];
      const img = card.querySelector('img');
      return {
        src: card.getAttribute('data-src') || (img ? img.getAttribute('src') : ''),
        title: card.getAttribute('data-title') || '',
        desc: card.getAttribute('data-desc') || '',
        alt: img ? (img.getAttribute('alt') || '') : ''
      };
    }

    function show(index) {
      const total = cards.length;
      current = ((index % total) + total) % total;
      const item = itemAt(current);
      if (imgEl) {
        imgEl.setAttribute('src', item.src);
        imgEl.setAttribute('alt', item.alt);
      }
      if (titleEl) titleEl.textContent = item.title;
      if (descEl) descEl.textContent = item.desc;
      if (countEl) countEl.textContent = (current + 1) + ' / ' + total;
    }

    function open(index, trigger) {
      lastFocus = trigger || document.activeElement;
      show(index);
      previousOverflow = document.documentElement.style.overflow;
      document.documentElement.style.overflow = 'hidden';
      if (typeof dialog.showModal === 'function') {
        if (!dialog.open) dialog.showModal();
      } else {
        dialog.setAttribute('open', '');
      }
      if (closeBtn) closeBtn.focus();
    }

    function close() {
      if (typeof dialog.close === 'function') {
        if (dialog.open) dialog.close();
      } else {
        dialog.removeAttribute('open');
        handleClosed();
      }
    }

    function handleClosed() {
      document.documentElement.style.overflow = previousOverflow;
      if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
      lastFocus = null;
    }

    cards.forEach(function (card, index) {
      card.addEventListener('click', function () { open(index, card); });
    });

    if (prevBtn) prevBtn.addEventListener('click', function () { show(current - 1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { show(current + 1); });
    if (closeBtn) closeBtn.addEventListener('click', close);

    dialog.addEventListener('close', handleClosed);
    dialog.addEventListener('cancel', function () {
      // Native Escape closes the dialog; the close event restores state and focus.
    });

    dialog.addEventListener('click', function (event) {
      if (event.target === dialog) close();
    });

    dialog.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowRight') { event.preventDefault(); show(current + 1); }
      else if (event.key === 'ArrowLeft') { event.preventDefault(); show(current - 1); }
      else if (event.key === 'Home') { event.preventDefault(); show(0); }
      else if (event.key === 'End') { event.preventDefault(); show(cards.length - 1); }
    });

    // Preload the neighbouring screenshots once the gallery is idle for snappier navigation.
    function preload(index) {
      const item = itemAt(index);
      if (!item.src) return;
      const pre = new Image();
      pre.src = item.src;
    }
    cards.forEach(function (_, index) { preload(index); });
  }

  /* ------------------------------------------------------------------------
   * Contact / demo request form
   * ---------------------------------------------------------------------- */
  const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

  function getCookie(name) {
    const parts = (document.cookie || '').split('; ');
    for (let i = 0; i < parts.length; i++) {
      const idx = parts[i].indexOf('=');
      if (idx === -1) continue;
      if (parts[i].slice(0, idx) === name) {
        try { return decodeURIComponent(parts[i].slice(idx + 1)); } catch (e) { return ''; }
      }
    }
    return '';
  }

  function initContactForm() {
    const form = document.querySelector('[data-contact-form]');
    if (!form) return;

    const statusEl = form.querySelector('[data-form-status]');
    const submitBtn = form.querySelector('[data-submit-btn]');
    const submitLabel = submitBtn ? submitBtn.querySelector('[data-submit-label]') : null;
    const captchaQuestionEl = form.querySelector('[data-captcha-question]');
    const captchaRefreshBtn = form.querySelector('[data-captcha-refresh]');
    const planSelect = form.elements['plan'];
    const captchaInput = form.elements['captchaAnswer'];
    const state = { captchaToken: '', sending: false, plans: [] };

    function getField(name) { return form.elements[name]; }

    function setFieldError(input, message) {
      if (!input) return;
      const field = input.closest ? input.closest('.field') : null;
      if (!field) return;
      const errorEl = field.querySelector('.field-error');
      field.classList.toggle('has-error', !!message);
      if (errorEl) errorEl.textContent = message || '';
      if (message) input.setAttribute('aria-invalid', 'true');
      else input.removeAttribute('aria-invalid');
    }

    function clearErrors() {
      ['name', 'email', 'phone', 'message', 'captchaAnswer'].forEach(function (name) {
        setFieldError(getField(name), '');
      });
    }

    function showStatus(kind, nodes) {
      if (!statusEl) return;
      statusEl.hidden = false;
      statusEl.classList.remove('hidden', 'is-success', 'is-error', 'is-info');
      statusEl.classList.add('is-' + kind);
      statusEl.replaceChildren();
      appendChildren(statusEl, nodes);
      if (kind === 'error') statusEl.setAttribute('role', 'alert');
      else statusEl.removeAttribute('role');
    }

    function setSending(sending) {
      state.sending = sending;
      if (submitBtn) {
        submitBtn.disabled = sending;
        submitBtn.setAttribute('aria-busy', sending ? 'true' : 'false');
      }
      if (submitLabel) submitLabel.textContent = sending ? 'Sending…' : 'Send enquiry';
    }

    function setCaptchaQuestion(text) {
      if (captchaQuestionEl) captchaQuestionEl.textContent = text;
    }

    function loadCaptcha() {
      state.captchaToken = '';
      if (captchaInput) captchaInput.value = '';
      setCaptchaQuestion('Loading security question…');
      if (captchaRefreshBtn) captchaRefreshBtn.disabled = true;
      return fetch('/api/public/captcha', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (res) {
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.json();
        })
        .then(function (data) {
          const token = data.captchaToken || data.token || '';
          if (!token) throw new Error('Captcha token missing');
          state.captchaToken = token;
          const question = data.question ||
            (typeof data.num1 !== 'undefined' && typeof data.num2 !== 'undefined'
              ? 'What is ' + data.num1 + ' + ' + data.num2 + '?'
              : 'Security question unavailable');
          setCaptchaQuestion(question);
        })
        .catch(function () {
          setCaptchaQuestion('Security question unavailable');
          if (statusEl) {
            showStatus('info', ['The security question could not be loaded. Please use the New question button or refresh the page before submitting.']);
          }
        })
        .then(function () {
          if (captchaRefreshBtn) captchaRefreshBtn.disabled = false;
        });
    }

    /* Plan options: keep the pricing data central by reading data/pricing.json. */
    function loadPlanOptions() {
      if (!planSelect) return Promise.resolve();
      return fetch('data/pricing.json', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (res) {
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.json();
        })
        .then(function (data) {
          const plans = Array.isArray(data.plans) ? data.plans : [];
          state.plans = plans;
          plans.forEach(function (plan) {
            planSelect.appendChild(el('option', { value: plan.id || '' }, (plan.name || '') + ' — ' + (plan.priceDisplay || '') + ' / ' + (plan.durationLabel || '')));
          });
          const params = new URLSearchParams(window.location.search);
          const planParam = (params.get('plan') || '').trim();
          if (planParam) {
            const exists = plans.some(function (p) { return p.id === planParam; });
            if (exists) planSelect.value = planParam;
          }
          planSelect.disabled = false;
        })
        .catch(function () {
          // Pricing data is optional for the form; general enquiries still work.
          planSelect.disabled = true;
        });
    }

    function applyPrefill() {
      const params = new URLSearchParams(window.location.search);
      const typeParam = (params.get('type') || '').trim().toLowerCase();
      const typeSelect = getField('type');
      if (typeSelect && typeParam) {
        const allowed = ['general', 'subscription', 'sales', 'demo', 'support', 'technical'];
        if (allowed.indexOf(typeParam) !== -1) {
          const optionValue = typeParam === 'sales' ? 'subscription' : (typeParam === 'support' ? 'technical' : typeParam);
          typeSelect.value = optionValue;
        }
      }
      const selectedPlan = (params.get('plan') || '').trim();
      const noticeMount = document.querySelector('[data-plan-notice]');
      if (selectedPlan && noticeMount) {
        // Filled after plan options load.
      }
    }

    function updatePlanNotice() {
      const noticeMount = document.querySelector('[data-plan-notice]');
      if (!noticeMount || !planSelect) return;
      const plan = state.plans.find(function (p) { return p.id === planSelect.value; });
      if (!plan) {
        noticeMount.replaceChildren();
        noticeMount.hidden = true;
        return;
      }
      const summary = (plan.name || '') + ' — ' + (plan.priceDisplay || '') + ' / ' + (plan.durationLabel || '') + ' (' + (plan.billingPeriodLabel || '') + ')';
      noticeMount.replaceChildren(
        icon('info'),
        el('span', null, [
          el('strong', null, 'Selected plan: '),
          document.createTextNode(summary + ' '),
          el('a', { href: 'pricing.php', class: 'card-link', style: 'margin-top:0;display:inline-flex' }, 'Compare plans')
        ])
      );
      noticeMount.hidden = false;
    }

    function validateForm() {
      const errors = [];
      const nameInput = getField('name');
      const emailInput = getField('email');
      const phoneInput = getField('phone');
      const messageInput = getField('message');
      const captchaField = getField('captchaAnswer');

      clearErrors();

      const name = (nameInput.value || '').trim();
      const email = (emailInput.value || '').trim();
      const phoneRaw = (phoneInput.value || '').trim();
      const phoneDigits = phoneRaw.replace(/\D/g, '');
      const message = (messageInput.value || '').trim();
      const captchaAnswer = (captchaField.value || '').trim();

      if (name.length < 2) errors.push([nameInput, 'Please enter your full name.']);
      if (!email) errors.push([emailInput, 'Please enter your email address.']);
      else if (!EMAIL_RE.test(email)) errors.push([emailInput, 'Please enter a valid email address (for example, name@example.com).']);
      if (phoneRaw !== '' && (phoneDigits.length < 10 || phoneDigits.length > 15)) {
        errors.push([phoneInput, 'Please enter a valid phone number (10 to 15 digits) or leave it blank.']);
      }
      if (message.length < 10) errors.push([messageInput, 'Please provide a few more details in your message (at least 10 characters).']);
      else if (message.length > 4000) errors.push([messageInput, 'Please keep your message within 4,000 characters.']);
      if (captchaAnswer === '') errors.push([captchaField, 'Please solve the arithmetic question to continue.']);
      else if (!/^\d+$/.test(captchaAnswer)) errors.push([captchaField, 'Please enter the answer as a number.']);

      errors.forEach(function (pair) { setFieldError(pair[0], pair[1]); });
      if (errors.length) {
        errors[0][0].focus();
        return null;
      }

      const typeSelect = getField('type');
      const subjectInput = getField('subject');
      const typeValue = typeSelect ? typeSelect.value : 'general';
      const plan = state.plans.find(function (p) { return p.id === (planSelect ? planSelect.value : ''); });
      const payload = {
        name: name,
        email: email,
        phone: phoneRaw,
        subject: subjectInput ? (subjectInput.value || '').trim() : '',
        type: typeValue,
        plan: plan ? (plan.name + ' (' + plan.durationLabel + ')') : '',
        billingCycle: plan ? (plan.billingPeriodLabel || '') : '',
        message: message,
        captchaToken: state.captchaToken,
        captchaAnswer: captchaAnswer,
        website: getField('website') ? (getField('website').value || '') : ''
      };
      return payload;
    }

    function handleSuccess(payload, data) {
      showStatus('success', [
        el('strong', null, 'Thank you, ' + payload.name + '. '),
        document.createTextNode('Your enquiry has been received and our team will respond to ' + payload.email + '.'),
        data && data.reference ? document.createTextNode(' Your reference is ') : null,
        data && data.reference ? el('span', { class: 'ref' }, data.reference) : null,
        data && data.reference ? document.createTextNode('.') : null
      ]);
      form.reset();
      clearErrors();
      if (planSelect) planSelect.value = '';
      updatePlanNotice();
      loadCaptcha();
    }

    /* Auto-select the enquiry type when arriving from a pricing card. */
    applyPrefill();

    loadPlanOptions().then(function () {
      const params = new URLSearchParams(window.location.search);
      const planParam = (params.get('plan') || '').trim();
      if (planParam && planSelect && planSelect.value !== planParam) {
        // Plan from the URL was not found in pricing data; ignore silently.
      }
      updatePlanNotice();
    });
    if (planSelect) planSelect.addEventListener('change', function () {
      // Clear the selected plan if the user picks the placeholder again.
      updatePlanNotice();
    });

    loadCaptcha();
    if (captchaRefreshBtn) {
      captchaRefreshBtn.addEventListener('click', function () {
        setFieldError(getField('captchaAnswer'), '');
        loadCaptcha();
      });
    }

    ['name', 'email', 'phone', 'message', 'captchaAnswer'].forEach(function (name) {
      const input = getField(name);
      if (!input) return;
      input.addEventListener('input', function () {
        setFieldError(input, '');
        if (statusEl && statusEl.classList.contains('is-error')) {
          statusEl.classList.add('hidden');
          statusEl.hidden = true;
        }
      });
    });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      if (state.sending) return;
      const payload = validateForm();
      if (!payload) return;
      if (!state.captchaToken) {
        showStatus('error', ['The security check has not loaded yet. Please use the New question button and try again.']);
        return;
      }
      setSending(true);
      const headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
      const csrf = getCookie('oxyfit_csrf');
      if (csrf) headers['X-CSRF-Token'] = csrf;

      fetch('/api/public/contact', {
        method: 'POST',
        credentials: 'same-origin',
        headers: headers,
        body: JSON.stringify(payload)
      })
        .then(function (res) {
          return res.text().then(function (text) {
            let data = null;
            try { data = text ? JSON.parse(text) : null; } catch (e) { data = null; }
            return { ok: res.ok, status: res.status, data: data };
          });
        })
        .then(function (result) {
          if (result.ok && result.data && result.data.success) {
            handleSuccess(payload, result.data);
            return;
          }
          const message = (result.data && (result.data.error || result.data.message)) ||
            (result.status === 429
              ? 'Too many requests. Please wait a few minutes and try again.'
              : 'We could not submit your enquiry right now. Please try again shortly or email info@oxyfit.app.');
          showStatus('error', [message]);
          // The captcha is single-use on the server, so fetch a fresh question after any failed attempt.
          loadCaptcha();
        })
        .catch(function () {
          showStatus('error', ['We could not reach the server. Please check your connection, try again shortly or email info@oxyfit.app.']);
          loadCaptcha();
        })
        .then(function () {
          setSending(false);
        });
    });
  }

  /* ------------------------------------------------------------------------
   * Boot
   * ---------------------------------------------------------------------- */
  function boot() {
    initNav();
    initYear();
    initPricing();
    initMatrix();
    initGallery();
    initContactForm();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot, { once: true });
  } else {
    boot();
  }
})();

/* ============================================================
 * EXTENSION: Mega menu, branding API, scroll animations,
 * active nav, services loader  — appended below the main IIFE.
 * ============================================================ */
(function () {
  'use strict';

  /* ---- Helpers ---- */
  function el(tag, attrs, children) {
    const node = document.createElement(tag);
    if (attrs) Object.keys(attrs).forEach(function (k) {
      const v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === 'text') node.textContent = v;
      else if (k === 'className') node.className = v;
      else node.setAttribute(k, v === true ? '' : String(v));
    });
    if (children) {
      (Array.isArray(children) ? children : [children]).forEach(function (c) {
        if (c == null || c === '') return;
        node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
      });
    }
    return node;
  }
  function icon(name) {
    return el('span', { 'class': 'material-symbols-outlined', 'aria-hidden': 'true' }, name);
  }

  /* ================================================================
   * MEGA MENU
   * ================================================================ */
  function initMegaMenu() {
    const items = document.querySelectorAll('.nav-item.has-mega');
    if (!items.length) return;

    items.forEach(function (item) {
      const trigger = item.querySelector('.nav-mega-trigger');
      if (!trigger) return;

      function open() {
        // Close all others first.
        document.querySelectorAll('.nav-item.has-mega.is-open').forEach(function (other) {
          if (other !== item) {
            other.classList.remove('is-open');
            const t = other.querySelector('.nav-mega-trigger');
            if (t) t.setAttribute('aria-expanded', 'false');
          }
        });
        item.classList.add('is-open');
        trigger.setAttribute('aria-expanded', 'true');
      }

      function close(restoreFocus) {
        item.classList.remove('is-open');
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus) trigger.focus();
      }

      /* Hover (desktop) */
      item.addEventListener('mouseenter', function () { open(); });
      item.addEventListener('mouseleave', function () { close(false); });

      /* Click / keyboard for toggle */
      trigger.addEventListener('click', function () {
        item.classList.contains('is-open') ? close(false) : open();
      });

      /* Escape key */
      item.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') close(true);
      });
    });

    /* Close on outside click */
    document.addEventListener('click', function (e) {
      document.querySelectorAll('.nav-item.has-mega.is-open').forEach(function (item) {
        if (!item.contains(e.target)) {
          item.classList.remove('is-open');
          const t = item.querySelector('.nav-mega-trigger');
          if (t) t.setAttribute('aria-expanded', 'false');
        }
      });
    });

    /* Close on breakpoint change */
    if (window.matchMedia) {
      const mq = window.matchMedia('(max-width: 960px)');
      function onMq(e) {
        if (e.matches) {
          document.querySelectorAll('.nav-item.has-mega.is-open').forEach(function (i) {
            i.classList.remove('is-open');
            const t = i.querySelector('.nav-mega-trigger');
            if (t) t.setAttribute('aria-expanded', 'false');
          });
        }
      }
      if (mq.addEventListener) mq.addEventListener('change', onMq);
      else if (mq.addListener) mq.addListener(onMq);
    }
  }

  /* ================================================================
   * BRANDING API LOADER  (wraps public-branding.js logic inline
   * for pages that only load site.js, with graceful fallback)
   * ================================================================ */
  function initBranding() {
    function safeUrl(u) {
      u = String(u || '').trim();
      if (!u) return '';
      if (u.indexOf('..') !== -1) return '';
      if (/^https?:\/\//i.test(u)) return u;
      if (u.startsWith('/') && !u.startsWith('//')) return u;
      if (/^(assets|uploads)\/[A-Za-z0-9._~\-/% ]+$/.test(u)) return '../' + u;
      return '';
    }
    fetch('/api/public/branding', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (payload) {
        if (!payload) return;
        const b = payload.branding || payload;
        const title = String(b.appTitle || '').trim();
        if (title) {
          const suffix = String(window.OXYFIT_PAGE_SUFFIX || '').trim();
          document.title = suffix ? title + ' — ' + suffix : title;
        }
        const logo = safeUrl(b.logoUrl || b.appIcon);
        if (logo) document.querySelectorAll('[data-pb-logo]').forEach(function (el) { el.src = logo; });
        document.querySelectorAll('[data-pb-title],[data-pb-name]').forEach(function (el) {
          if (title) el.textContent = title;
        });
        const favicon = safeUrl(b.faviconUrl || b.logoUrl);
        if (favicon) document.querySelectorAll('link[rel="icon"]').forEach(function (el) { el.href = favicon; });
        const theme = document.querySelector('meta[name="theme-color"]');
        if (theme && b.primaryColor) theme.setAttribute('content', String(b.primaryColor));
      })
      .catch(function () { /* Silently fail — static fallback values are shown. */ });
  }

  /* ================================================================
   * SCROLL ANIMATIONS  (IntersectionObserver fade-up)
   * ================================================================ */
  function initScrollAnimations() {
    if (!window.IntersectionObserver) return;
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          io.unobserve(entry.target);
        }
      });
    }, { threshold: 0.12 });
    document.querySelectorAll('.fade-up').forEach(function (el) { io.observe(el); });
  }

  /* ================================================================
   * ACTIVE PAGE NAV LINK
   * ================================================================ */
  function markActivePage() {
    const page = location.pathname.split('/').pop() || 'index.php';
    document.querySelectorAll('.nav-link[href], .mega-item[href]').forEach(function (a) {
      const href = (a.getAttribute('href') || '').split('?')[0].split('#')[0];
      if (href === page || (page === '' && href === 'index.php')) {
        a.setAttribute('aria-current', 'page');
        a.classList.add('is-active');
      }
    });
    /* Mobile nav */
    document.querySelectorAll('.mobile-nav a[href]').forEach(function (a) {
      const href = (a.getAttribute('href') || '').split('?')[0];
      if (href === page || (page === '' && href === 'index.php')) {
        a.setAttribute('aria-current', 'page');
      }
    });
  }

  /* ================================================================
   * SERVICES GRID LOADER  (renders data/services.json)
   * ================================================================ */
  function initServices() {
    var mount = document.getElementById('services-grid');
    if (!mount) return;
    fetch('data/services.json', { credentials: 'same-origin', cache: 'default' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || !Array.isArray(data.services)) return;
        mount.innerHTML = '';
        data.services.forEach(function (s) {
          var card = el('article', { 'class': 'service-card fade-up' });
          var ico = el('div', { 'class': 'service-icon' });
          ico.appendChild(icon(s.icon || 'check_circle'));
          card.appendChild(ico);
          card.appendChild(el('h3', { text: s.title }));
          card.appendChild(el('p', { text: s.description }));
          var ul = el('ul', { 'class': 'service-bullets' });
          (s.bullets || []).forEach(function (b) {
            var li = el('li');
            li.appendChild(icon('check_circle'));
            li.appendChild(el('span', { text: b }));
            ul.appendChild(li);
          });
          card.appendChild(ul);
          mount.appendChild(card);
        });
        // Re-observe newly added fade-up elements.
        if (window.IntersectionObserver) {
          var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
              if (entry.isIntersecting) {
                entry.target.classList.add('is-visible');
                io.unobserve(entry.target);
              }
            });
          }, { threshold: 0.1 });
          mount.querySelectorAll('.fade-up').forEach(function (e) { io.observe(e); });
        }
      })
      .catch(function () {});
  }

  /* ================================================================
   * BOOT
   * ================================================================ */
  function boot() {
    initMegaMenu();
    initBranding();
    initScrollAnimations();
    markActivePage();
    initServices();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot, { once: true });
  } else {
    boot();
  }
})();
