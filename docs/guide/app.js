/* Stride guide — theme, navigation, search, copy buttons and the benchmark chart. */
(() => {
  'use strict';

  const root = document.documentElement;
  const $ = (selector, scope = document) => scope.querySelector(selector);
  const $$ = (selector, scope = document) => Array.from(scope.querySelectorAll(selector));

  /* Theme ----------------------------------------------------------------- */
  const THEME_KEY = 'stride-guide-theme';
  const themeButton = $('#theme-toggle');
  const sun = $('#icon-sun');
  const moon = $('#icon-moon');

  const applyTheme = (theme) => {
    root.dataset.theme = theme;
    if (sun && moon) {
      sun.style.display = theme === 'dark' ? 'none' : 'block';
      moon.style.display = theme === 'dark' ? 'block' : 'none';
    }
    if (themeButton) {
      themeButton.setAttribute('aria-label', theme === 'dark' ? 'Switch to light theme' : 'Switch to dark theme');
      themeButton.setAttribute('title', theme === 'dark' ? 'Light theme' : 'Dark theme');
    }
  };

  let storedTheme = null;
  try { storedTheme = localStorage.getItem(THEME_KEY); } catch (_) { /* private mode */ }
  const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
  applyTheme(storedTheme || (prefersDark ? 'dark' : 'light'));

  themeButton?.addEventListener('click', () => {
    const next = root.dataset.theme === 'dark' ? 'light' : 'dark';
    applyTheme(next);
    try { localStorage.setItem(THEME_KEY, next); } catch (_) { /* ignore */ }
  });

  /* Mobile sidebar -------------------------------------------------------- */
  const sidebar = $('#sidebar');
  const menuButton = $('#menu-toggle');
  const closeSidebar = () => {
    sidebar?.classList.remove('is-open');
    menuButton?.setAttribute('aria-expanded', 'false');
  };
  menuButton?.addEventListener('click', () => {
    const open = !sidebar?.classList.contains('is-open');
    sidebar?.classList.toggle('is-open', open);
    menuButton.setAttribute('aria-expanded', String(open));
  });
  $$('.nav-link').forEach((link) => link.addEventListener('click', closeSidebar));
  document.addEventListener('click', (event) => {
    if (!sidebar?.classList.contains('is-open')) return;
    if (sidebar.contains(event.target) || menuButton?.contains(event.target)) return;
    closeSidebar();
  });

  /* Scroll progress ------------------------------------------------------- */
  const progressBar = $('#progress-bar');
  const updateProgress = () => {
    const height = document.documentElement.scrollHeight - window.innerHeight;
    const value = height > 0 ? (window.scrollY / height) * 100 : 0;
    if (progressBar) progressBar.style.width = `${Math.min(100, Math.max(0, value))}%`;
  };
  window.addEventListener('scroll', updateProgress, { passive: true });
  updateProgress();

  /* Active navigation ----------------------------------------------------- */
  const sections = $$('.section');
  const navLinks = $$('.nav-link');
  const linkFor = new Map(navLinks.map((link) => [link.getAttribute('href')?.slice(1), link]));

  if ('IntersectionObserver' in window) {
    const visible = new Map();
    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        visible.set(entry.target.id, entry.isIntersecting ? entry.intersectionRatio : 0);
      });
      let bestId = null;
      let bestRatio = 0;
      visible.forEach((ratio, id) => {
        if (ratio >= bestRatio) { bestRatio = ratio; bestId = id; }
      });
      if (bestId) {
        navLinks.forEach((link) => link.classList.remove('is-active'));
        linkFor.get(bestId)?.classList.add('is-active');
      }
    }, { rootMargin: '-15% 0px -70% 0px', threshold: [0, 0.1, 0.5, 1] });
    sections.forEach((section) => observer.observe(section));
  }

  /* Copy buttons ---------------------------------------------------------- */
  const copyIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/></svg>';
  const checkIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m5 13 4 4L19 7"/></svg>';

  $$('.code-block').forEach((block) => {
    const bar = $('.code-block__bar', block);
    const code = $('pre code', block);
    if (!bar || !code) return;
    const button = document.createElement('button');
    button.className = 'copy-btn';
    button.type = 'button';
    button.innerHTML = `${copyIcon}<span>Copy</span>`;
    button.setAttribute('aria-label', 'Copy code to clipboard');
    button.addEventListener('click', async () => {
      const text = code.textContent ?? '';
      try {
        await navigator.clipboard.writeText(text);
      } catch (_) {
        const area = document.createElement('textarea');
        area.value = text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        document.execCommand('copy');
        area.remove();
      }
      button.innerHTML = `${checkIcon}<span>Copied</span>`;
      window.setTimeout(() => { button.innerHTML = `${copyIcon}<span>Copy</span>`; }, 1600);
    });
    bar.appendChild(button);
  });

  /* Search ---------------------------------------------------------------- */
  const searchInput = $('#search-input');
  const empty = $('#search-empty');
  const navGroups = $$('.nav-group');

  const sectionText = new Map(sections.map((section) => [section.id, section.textContent.toLowerCase()]));

  const applySearch = (raw) => {
    const query = raw.trim().toLowerCase();
    if (query === '') {
      sections.forEach((section) => { section.hidden = false; });
      navLinks.forEach((link) => { link.hidden = false; });
      navGroups.forEach((group) => { group.hidden = false; });
      empty?.classList.remove('is-visible');
      return;
    }

    let hits = 0;
    sections.forEach((section) => {
      const match = (sectionText.get(section.id) ?? '').includes(query);
      section.hidden = !match;
      if (match) hits++;
    });

    navLinks.forEach((link) => {
      const id = link.getAttribute('href')?.slice(1) ?? '';
      link.hidden = !sections.some((section) => section.id === id && !section.hidden);
    });
    navGroups.forEach((group) => {
      group.hidden = !$$('.nav-link', group).some((link) => !link.hidden);
    });
    empty?.classList.toggle('is-visible', hits === 0);
  };

  let searchTimer = 0;
  searchInput?.addEventListener('input', (event) => {
    window.clearTimeout(searchTimer);
    const value = event.target.value;
    searchTimer = window.setTimeout(() => applySearch(value), 90);
  });
  searchInput?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      searchInput.value = '';
      applySearch('');
      searchInput.blur();
    }
    if (event.key === 'Enter') {
      const first = sections.find((section) => !section.hidden);
      if (first) {
        closeSidebar();
        first.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }
  });

  document.addEventListener('keydown', (event) => {
    const target = event.target;
    const typing = target instanceof HTMLElement
      && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable);
    if (typing) return;
    if (event.key === '/' || ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k')) {
      event.preventDefault();
      searchInput?.focus();
      searchInput?.select();
    }
  });

  /* Benchmark chart ------------------------------------------------------- */
  const chartData = {
    stride:  { S0: 8669, S1: 8487, S2: 8058, S2i: 7863, S3: 8416, S4: 6726, S5: 4955, S6: 179 },
    plain:   { S0: 11157, S1: 11168, S2: 10963, S2i: 10642, S3: 11032, S4: 8641, S5: 7617, S6: 190 },
    slim:    { S0: 5538, S1: 5369, S2: 5222, S2i: 5223, S3: 5322, S4: 4217, S5: 3765, S6: 165 },
    symfony: { S0: 2809, S1: 2666, S2: 2652, S2i: 2644, S3: 2703, S4: 2310, S5: 2205, S6: 164 },
    laravel: { S0: 1672, S1: 1619, S2: 1570, S2i: 1578, S3: 1592, S4: 1454, S5: 1394, S6: 161 },
  };
  const chartLabels = { stride: 'Stride', plain: 'Plain PHP', slim: 'Slim 4', symfony: 'Symfony 8', laravel: 'Laravel 12' };
  const chartButtons = $$('[data-scenario]');
  const chartRows = $('#chart-rows');
  const chartCaption = $('#chart-caption');

  const renderChart = (scenario) => {
    if (!chartRows) return;
    const values = Object.entries(chartData).map(([app, scenarios]) => [app, scenarios[scenario] ?? 0]);
    const max = Math.max(...values.map(([, value]) => value), 1);
    chartRows.innerHTML = values.map(([app, value]) => {
      const width = Math.max(value > 0 ? 1.5 : 0, (value / max) * 100);
      return `<div class="chart__row chart__row--${app}">
        <div class="chart__name">${chartLabels[app] ?? app}</div>
        <div class="chart__track" role="presentation"><div class="chart__bar" style="width:${width.toFixed(2)}%"></div></div>
        <div class="chart__value">${value.toLocaleString('en-US')} req/s</div>
      </div>`;
    }).join('');
    if (chartCaption) {
      chartCaption.textContent = `Best sweep median requests/second of 5 × 2s wrk runs (3 sweeps, rotated app order), one i7-4720HQ machine, nginx + php-fpm (8 workers). Scenario ${scenario}.`;
    }
  };

  chartButtons.forEach((button) => {
    button.addEventListener('click', () => {
      chartButtons.forEach((other) => {
        const active = other === button;
        other.classList.toggle('is-active', active);
        other.setAttribute('aria-pressed', String(active));
      });
      renderChart(button.dataset.scenario);
    });
  });
  if (chartRows) renderChart('S0');

  /* Curated in-page titles for the table of contents ---------------------- */
  const setYear = $('#year');
  if (setYear) setYear.textContent = String(new Date().getFullYear());
})();
