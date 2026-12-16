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
      button.classList.add('is-copied');
      window.setTimeout(() => { button.innerHTML = `${copyIcon}<span>Copy</span>`; button.classList.remove('is-copied'); }, 1600);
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
      updateSearchMeta('', 0);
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
    updateSearchMeta(query, hits);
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

  /* Sidebar overlay ------------------------------------------------------- */
  const overlay = $('#sidebar-overlay');
  const syncOverlay = () => overlay?.classList.toggle('is-open', !!sidebar?.classList.contains('is-open'));
  const _closeSidebar = closeSidebar;
  // Wrap close/open to keep overlay in sync.
  const origMenuClick = menuButton;
  if (overlay) {
    overlay.addEventListener('click', () => { _closeSidebar(); syncOverlay(); });
    // observe sidebar class changes via mutation observer
    if (sidebar && 'MutationObserver' in window) {
      new MutationObserver(syncOverlay).observe(sidebar, { attributes: true, attributeFilter: ['class'] });
    }
  }

  /* Back to top ----------------------------------------------------------- */
  const backTop = $('#back-top');
  const toggleBackTop = () => {
    if (!backTop) return;
    const show = window.scrollY > 500;
    backTop.classList.toggle('is-visible', show);
  };
  window.addEventListener('scroll', toggleBackTop, { passive: true });
  backTop?.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
  toggleBackTop();

  /* Header scrolled state ------------------------------------------------- */
  const header = $('.header');
  const toggleHeader = () => header?.classList.toggle('is-scrolled', window.scrollY > 8);
  window.addEventListener('scroll', toggleHeader, { passive: true });
  toggleHeader();

  /* Search meta ----------------------------------------------------------- */
  const searchMeta = $('#search-meta');
  const updateSearchMeta = (query, hits) => {
    if (!searchMeta) return;
    searchMeta.textContent = query ? `${hits} section${hits === 1 ? '' : 's'}` : '';
  };

  /* Reveal on scroll ------------------------------------------------------ */
  const revealTargets = $$('.section, .card, .chart, .callout, .stat, .step');
  revealTargets.forEach((el) => el.classList.add('reveal'));
  if ('IntersectionObserver' in window) {
    const revealObs = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          entry.target.classList.add('is-visible');
          revealObs.unobserve(entry.target);
        }
      });
    }, { threshold: 0.08, rootMargin: '0px 0px -40px 0px' });
    revealTargets.forEach((el) => revealObs.observe(el));
  } else {
    revealTargets.forEach((el) => el.classList.add('is-visible'));
  }

  /* Syntax highlighting --------------------------------------------------- */
  const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const span = (cls, s) => `<span class="${cls}">${esc(s)}</span>`;

  const phpKeywords = new Set(['abstract','and','array','as','break','case','catch','class','clone','const','continue','declare','default','do','echo','else','elseif','empty','endfor','endforeach','endif','endswitch','endwhile','enum','extends','final','finally','fn','for','foreach','function','global','if','implements','include','include_once','instanceof','insteadof','interface','isset','list','match','namespace','new','or','private','protected','public','readonly','require','require_once','return','static','switch','throw','trait','try','unset','use','while','yield','from','true','false','null','void','never','mixed','self','parent','int','string','bool','float','object','iterable','callable']);

  function highlightPHP(code) {
    let out = '';
    let i = 0;
    while (i < code.length) {
      const rest = code.slice(i);
      // Line comment // or # (but not #[)
      let m = rest.match(/^\/\/[^\n]*/);
      if (m) { out += span('tok-com', m[0]); i += m[0].length; continue; }
      if (rest.startsWith('#') && !rest.startsWith('#[')) {
        m = rest.match(/^#[^\n]*/);
        if (m) { out += span('tok-com', m[0]); i += m[0].length; continue; }
      }
      m = rest.match(/^\/\*[\s\S]*?\*\//);
      if (m) { out += span('tok-com', m[0]); i += m[0].length; continue; }
      // PHP tag
      m = rest.match(/^<\?php/);
      if (m) { out += span('tok-kw', m[0]); i += m[0].length; continue; }
      // Attribute
      if (rest.startsWith('#[')) {
        let depth = 0; let j = 0;
        for (; j < rest.length; j++) {
          if (rest[j] === '[') depth++;
          else if (rest[j] === ']') { depth--; if (depth === 0) { j++; break; } }
        }
        out += span('tok-attr', rest.slice(0, j)); i += j; continue;
      }
      // Strings
      m = rest.match(/^'(?:\\.|[^'\\])*'/s);
      if (m) { out += span('tok-str', m[0]); i += m[0].length; continue; }
      m = rest.match(/^"(?:\\.|[^"\\])*"/s);
      if (m) { out += span('tok-str', m[0]); i += m[0].length; continue; }
      // Variable
      m = rest.match(/^\$[A-Za-z_][A-Za-z0-9_]*/);
      if (m) { out += span('tok-var', m[0]); i += m[0].length; continue; }
      // Number
      m = rest.match(/^\b\d[\d_]*(?:\.\d+)?\b/);
      if (m) { out += span('tok-num', m[0]); i += m[0].length; continue; }
      // Word / identifier
      m = rest.match(/^[A-Za-z_\\][A-Za-z0-9_\\]*/);
      if (m) {
        const word = m[0];
        const lower = word.toLowerCase();
        const next = rest.slice(word.length).match(/^\s*\(/);
        if (lower === 'true' || lower === 'false' || lower === 'null') out += span('tok-bool', word);
        else if (phpKeywords.has(lower) || phpKeywords.has(word)) out += span('tok-kw', word);
        else if (next) out += span('tok-fn', word);
        else if (/^[A-Z]/.test(word) || word.includes('\\')) out += span('tok-type', word);
        else out += esc(word);
        i += word.length; continue;
      }
      // Operators
      m = rest.match(/^(=>|->|::|\?\?|\?->|===|!==|==|!=|<=|>=|\|\||&&)/);
      if (m) { out += span('tok-op', m[0]); i += m[0].length; continue; }
      out += esc(rest[0]); i++;
    }
    return out;
  }

  function highlightBash(code) {
    return code.split('\n').map((line) => {
      if (/^\s*#/.test(line)) return span('tok-com', line);
      let m = line.match(/^(\s*)([a-zA-Z0-9_.\/-]+)(.*)$/);
      if (m) {
        const [, indent, cmd, rest] = m;
        let out = esc(indent);
        const cmds = ['cd','composer','git','php','curl','mkdir','ls','cat','echo','export','sudo','rm','stride'];
        const isCmd = cmds.includes(cmd) || cmd.startsWith('vendor/bin/') || cmd.startsWith('php');
        out += isCmd ? span('tok-fn', cmd) : esc(cmd);
        // Tokenize rest safely (work on raw, escape everything)
        let r = rest;
        let j = 0;
        while (j < r.length) {
          const sub = r.slice(j);
          let mm = sub.match(/^"(?:\\.|[^"\\])*"/);
          if (mm) { out += span('tok-str', mm[0]); j += mm[0].length; continue; }
          mm = sub.match(/^'(?:\\.|[^'\\])*'/);
          if (mm) { out += span('tok-str', mm[0]); j += mm[0].length; continue; }
          mm = sub.match(/^--?[A-Za-z][A-Za-z0-9_=-]*/);
          if (mm) { out += span('tok-kw', mm[0]); j += mm[0].length; continue; }
          mm = sub.match(/^\$[A-Za-z_][A-Za-z0-9_]*/);
          if (mm) { out += span('tok-var', mm[0]); j += mm[0].length; continue; }
          mm = sub.match(/^\b\d+\b/);
          if (mm) { out += span('tok-num', mm[0]); j += mm[0].length; continue; }
          out += esc(sub[0]); j++;
        }
        return out;
      }
      return esc(line);
    }).join('\n');
  }

  function highlightJSON(code) {
    // Tokenize raw JSON safely
    let out = '';
    let i = 0;
    while (i < code.length) {
      const rest = code.slice(i);
      let m = rest.match(/^"(?:\\.|[^"\\])*"/);
      if (m) {
        // key if followed by :
        const after = rest.slice(m[0].length).match(/^\s*:/);
        out += span(after ? 'tok-key' : 'tok-str', m[0]);
        i += m[0].length;
        continue;
      }
      m = rest.match(/^-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/);
      if (m) { out += span('tok-num', m[0]); i += m[0].length; continue; }
      m = rest.match(/^\b(true|false|null)\b/);
      if (m) { out += span('tok-bool', m[0]); i += m[0].length; continue; }
      out += esc(rest[0]); i++;
    }
    return out;
  }

  function highlightSQLish(code) {
    return code.split('\n').map((line) => {
      if (/^\s*--/.test(line)) return span('tok-com', line);
      let out = '';
      let i = 0;
      while (i < line.length) {
        const rest = line.slice(i);
        let m = rest.match(/^'(?:\\.|[^'\\])*'/);
        if (m) { out += span('tok-str', m[0]); i += m[0].length; continue; }
        m = rest.match(/^\b\d+\b/);
        if (m) { out += span('tok-num', m[0]); i += m[0].length; continue; }
        m = rest.match(/^[A-Za-z_][A-Za-z0-9_]*/);
        if (m) {
          const kw = /^(SELECT|FROM|WHERE|INSERT|INTO|VALUES|UPDATE|SET|DELETE|CREATE|TABLE|DROP|ALTER|INDEX|PRIMARY|KEY|NOT|NULL|DEFAULT|REFERENCES|FOREIGN|CONSTRAINT|AND|OR|ORDER|BY|LIMIT|OFFSET|ASC|DESC|IN|IS|JOIN|ON|BEGIN|COMMIT|ROLLBACK|RETURNING|AUTOINCREMENT)$/i;
          out += kw.test(m[0]) ? span('tok-kw', m[0]) : esc(m[0]);
          i += m[0].length; continue;
        }
        out += esc(rest[0]); i++;
      }
      return out;
    }).join('\n');
  }

  function detectLang(code, title) {
    const t = (title || '').toLowerCase();
    if (t.includes('terminal') || t.includes('from the stride')) return 'bash';
    if (t.includes('router errors')) return 'json';
    if (t.includes('migration workflow')) return 'bash';
    if (/^\s*\{/.test(code) && /"\w+"\s*:/.test(code)) return 'json';
    if (/^<\?php/m.test(code) || /#\[/.test(code) || /\$[A-Za-z_]/.test(code)) return 'php';
    if (/\b(function|class|namespace|use|public|private|protected|final|readonly|static fn|new)\b/.test(code) && /[;{}()]/.test(code)) return 'php';
    if (/\breturn\s*\[/.test(code) || /=>/.test(code) && /['"\[]/.test(code)) return 'php';
    if (/^(php|composer|git|curl|cd|mkdir|vendor\/bin\/stride|stride)\b/m.test(code) || /^\s*php bin\/stride/m.test(code)) return 'bash';
    if (/\b(SELECT|INSERT|CREATE TABLE|ALTER TABLE)\b/i.test(code)) return 'sql';
    if (t.includes('json') || t.includes('422 response')) return 'json';
    return 'plain';
  }

  function highlight(code, lang) {
    if (lang === 'php') return highlightPHP(code);
    if (lang === 'bash') return highlightBash(code);
    if (lang === 'json') return highlightJSON(code);
    if (lang === 'sql') return highlightSQLish(code);
    // plain: still highlight some obvious things
    if (/^<\?php/m.test(code) || /\$[A-Za-z_]/.test(code)) return highlightPHP(code);
    if (/^(php|composer|git|cd|vendor\/bin)/m.test(code)) return highlightBash(code);
    return esc(code);
  }

  $$('.code-block pre code').forEach((codeEl) => {
    const raw = codeEl.textContent || '';
    const block = codeEl.closest('.code-block');
    const title = block?.querySelector('.code-block__title')?.textContent || '';
    const lang = detectLang(raw, title);
    codeEl.innerHTML = highlight(raw, lang);
    codeEl.classList.add('hl');
    codeEl.dataset.lang = lang;
  });

  /* Curated in-page titles for the table of contents ---------------------- */
  const setYear = $('#year');
  if (setYear) setYear.textContent = String(new Date().getFullYear());
})();
