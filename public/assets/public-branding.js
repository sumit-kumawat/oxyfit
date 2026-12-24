/**
 * OxyFit — public-page branding bootstrap.
 * Fetches /api/public/branding and applies it using safe DOM APIs only
 * (textContent / href / src / style) — never innerHTML.
 *
 * Hooks (all optional; elements keep their own ids):
 *   [data-pb-logo]      img  -> logoUrl (falls back to appIcon)
 *   [data-pb-title]     text -> appTitle
 *   [data-pb-footer-text]  text -> footerText
 *   [data-pb-footer-link]   a  -> footerLink (element removed when empty)
 *   [data-pb="support|privacy|terms"] a -> supportUrl / privacyUrl / termsUrl (hidden when empty)
 *   [data-pb-legal-copy]   text -> legalContent (hidden when empty)
 *   link[rel="icon"]      -> faviconUrl (falls back to logoUrl)
 *   meta[name="theme-color"] -> primaryColor
 *
 * Set window.OXYFIT_PAGE_SUFFIX before including this script to control the
 * document.title suffix (e.g. "Admissions"). Default: none (title only).
 */
(function () {
  'use strict';

  function safeAbsUrl(u) {
    u = String(u || '').trim();
    if (!u) return '';
    // Only allow http(s), root-relative (/...), or app-relative (assets/..., uploads/...) URLs;
    // block javascript:/data: schemes and path traversal.
    if (u.indexOf('..') !== -1) return '';
    if (/^https?:\/\//i.test(u)) return u;
    if (u.startsWith('/') && !u.startsWith('//')) return u;
    // App-relative assets live one level above /public.
    if (/^(assets|uploads)\/[A-Za-z0-9._~\-/% ]+$/.test(u)) return '../' + u;
    return '';
  }

  async function applyBranding() {
    let b = {};
    try {
      const res = await fetch('/api/public/branding', { credentials: 'same-origin', cache: 'no-store' });
      if (!res.ok) return;
      const payload = (await res.json()) || {};
      b = payload.branding || payload;
    } catch (e) {
      return; // Branding is progressive enhancement; the page still works offline.
    }

    const title = String(b.appTitle || '').trim();
    const suffix = String(window.OXYFIT_PAGE_SUFFIX || '').trim();
    if (title) document.title = suffix ? title + ' — ' + suffix : title;

    const logo = safeAbsUrl(b.logoUrl || b.appIcon);
    document.querySelectorAll('[data-pb-logo]').forEach((el) => {
      if (logo) el.src = logo;
    });

    document.querySelectorAll('[data-pb-title]').forEach((el) => {
      el.textContent = title || el.textContent || 'OxyFit';
    });

    // Generic [data-pb-name] slots (sentences/labels that embed the brand name)
    document.querySelectorAll('[data-pb-name]').forEach((el) => {
      if (title) el.textContent = title;
    });

    // Sample ID prefixes (e.g. OxyFitSTD202601) follow the configured application name.
    const idPrefix = (title || 'OxyFit').replace(/[^A-Za-z0-9]/g, '').toUpperCase() || 'OXYFIT';
    document.querySelectorAll('[data-pb-id-sample]').forEach((el) => {
      const suffix = String(el.getAttribute('data-pb-id-sample') || '');
      if (suffix) el.textContent = idPrefix + suffix;
    });
    document.querySelectorAll('[data-pb-id-placeholder]').forEach((el) => {
      const suffix = String(el.getAttribute('data-pb-id-placeholder') || '');
      if (suffix) el.setAttribute('placeholder', 'e.g. ' + idPrefix + suffix);
    });

    document.querySelectorAll('[data-pb-footer-text]').forEach((el) => {
      el.textContent = String(b.footerText || '').trim() || el.textContent;
    });

    const footerLink = document.querySelector('[data-pb-footer-link]');
    if (footerLink) {
      const fl = safeAbsUrl(b.footerLink);
      if (fl) footerLink.href = fl;
      else footerLink.remove();
    }

    document.querySelectorAll('[data-pb-legal-copy]').forEach((el) => {
      const text = String(b.legalContent || '').trim();
      el.textContent = text;
      el.classList.toggle('hidden', text === '');
    });

    const linkMap = { support: b.supportUrl, privacy: b.privacyUrl, terms: b.termsUrl };
    document.querySelectorAll('[data-pb]').forEach((el) => {
      const url = safeAbsUrl(linkMap[el.getAttribute('data-pb')] || '');
      if (url) {
        el.href = url;
        el.classList.remove('hidden');
      } else {
        el.classList.add('hidden');
      }
    });

    const favicon = safeAbsUrl(b.faviconUrl || b.logoUrl);
    document.querySelectorAll('link[rel="icon"]').forEach((el) => {
      if (favicon) el.href = favicon;
    });

    const theme = document.querySelector('meta[name="theme-color"]');
    if (theme && b.primaryColor) theme.setAttribute('content', String(b.primaryColor));
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', applyBranding, { once: true });
  } else {
    applyBranding();
  }
})();
