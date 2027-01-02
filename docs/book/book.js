(() => {
  'use strict';

  const root = document.documentElement;
  const chapters = Array.from(document.querySelectorAll('.chapter'));
  const chapterNav = document.querySelector('#chapter-nav');
  const outline = document.querySelector('#chapter-outline');
  const searchInput = document.querySelector('#book-search');
  const searchResults = document.querySelector('#search-results');
  const searchResultsTitle = document.querySelector('#search-results-title');
  const searchResultsList = document.querySelector('#search-results-list');
  const searchEmpty = document.querySelector('#search-empty');
  const searchStatus = document.querySelector('#search-status');
  const sidebar = document.querySelector('#book-sidebar');
  const menuToggle = document.querySelector('#menu-toggle');
  const sidebarScrim = document.querySelector('#sidebar-scrim');
  const progressBar = document.querySelector('#progress-bar');
  const partLabel = document.querySelector('#chapter-part');
  const countLabel = document.querySelector('#chapter-count');
  const markRead = document.querySelector('#mark-read');
  const previousLink = document.querySelector('#previous-chapter');
  const nextLink = document.querySelector('#next-chapter');
  const themeToggle = document.querySelector('#theme-toggle');
  const themeColorMeta = document.querySelector('meta[name="theme-color"]');
  const themeKey = 'stride-book-theme';
  const progressKey = 'stride-book-read-chapters';
  const mobileQuery = window.matchMedia('(max-width: 830px)');
  const reducedMotionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
  const darkSchemeQuery = window.matchMedia('(prefers-color-scheme: dark)');
  const navLinks = new Map();
  const chapterIndex = new Map(chapters.map((chapter, index) => [chapter.id, index]));
  const highlightedCode = new WeakSet();
  const copyTimers = new WeakMap();
  let currentChapter = null;
  let searchMatches = [];
  let searchResultIndex = 0;
  let searchTimer = 0;
  let scrollFrame = 0;
  let menuOpen = false;

  const prefersReducedMotion = () => reducedMotionQuery.matches;
  const scrollBehavior = (fallback = 'smooth') => (prefersReducedMotion() ? 'auto' : fallback);

  const readSet = (() => {
    try {
      const value = JSON.parse(localStorage.getItem(progressKey) || '[]');
      return new Set(Array.isArray(value) ? value.filter((id) => chapterIndex.has(id)) : []);
    } catch {
      return new Set();
    }
  })();

  const saveReadSet = () => {
    try {
      localStorage.setItem(progressKey, JSON.stringify(Array.from(readSet)));
    } catch {
      // Reading continues normally when storage is unavailable.
    }
  };

  const storedTheme = () => {
    try {
      const value = localStorage.getItem(themeKey);
      return value === 'dark' || value === 'light' ? value : null;
    } catch {
      return null;
    }
  };

  const setTheme = (theme, { persist = true } = {}) => {
    const resolved = theme === 'dark' ? 'dark' : 'light';
    const dark = resolved === 'dark';
    root.dataset.theme = resolved;
    if (themeColorMeta) themeColorMeta.content = dark ? '#0d111a' : '#f6f7fb';
    const sun = themeToggle?.querySelector('.sun-icon');
    const moon = themeToggle?.querySelector('.moon-icon');
    if (sun) {
      sun.toggleAttribute('hidden', dark);
      sun.style.display = dark ? 'none' : 'block';
    }
    if (moon) {
      moon.toggleAttribute('hidden', !dark);
      moon.style.display = dark ? 'block' : 'none';
    }
    if (themeToggle) {
      const label = dark ? 'Switch to light theme' : 'Switch to dark theme';
      themeToggle.setAttribute('aria-label', label);
      themeToggle.setAttribute('title', label);
    }
    if (persist) {
      try {
        localStorage.setItem(themeKey, resolved);
      } catch {
        // Theme remains active for this page even if storage is unavailable.
      }
    }
  };

  const initialTheme = storedTheme()
    || (root.dataset.theme === 'dark' || root.dataset.theme === 'light'
      ? root.dataset.theme
      : (darkSchemeQuery.matches ? 'dark' : 'light'));
  setTheme(initialTheme, { persist: false });
  themeToggle?.addEventListener('click', () => {
    setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark');
  });
  const onSystemSchemeChange = (event) => {
    if (!storedTheme()) setTheme(event.matches ? 'dark' : 'light', { persist: false });
  };
  if (typeof darkSchemeQuery.addEventListener === 'function') {
    darkSchemeQuery.addEventListener('change', onSystemSchemeChange);
  } else if (typeof darkSchemeQuery.addListener === 'function') {
    darkSchemeQuery.addListener(onSystemSchemeChange);
  }

  // ---------------------------------------------------------------------------
  // Syntax highlighting and code block chrome
  // ---------------------------------------------------------------------------

  const escapeHtml = (value) => value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');

  const span = (className, value) => `<span class="${className}">${escapeHtml(value)}</span>`;

  const PHP_KEYWORDS = new Set([
    'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone',
    'const', 'continue', 'declare', 'default', 'do', 'echo', 'else', 'elseif', 'empty',
    'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'extends',
    'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements',
    'include', 'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list', 'match',
    'namespace', 'new', 'or', 'print', 'private', 'protected', 'public', 'readonly', 'require',
    'require_once', 'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var',
    'while', 'xor', 'yield', 'true', 'false', 'null', 'int', 'float', 'string', 'bool', 'void',
    'mixed', 'iterable', 'object', 'self', 'parent', 'never', 'from',
  ]);

  const PHP_TOKEN = /<\?php|<\?=|\?>|\/\/[^\n]*|\/\*[\s\S]*?\*\/|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|#\[[^\]\n]*\]|\$[A-Za-z_]\w*|\b(?:abstract|and|array|as|break|callable|case|catch|class|clone|const|continue|declare|default|do|echo|else|elseif|empty|enddeclare|endfor|endforeach|endif|endswitch|endwhile|enum|extends|final|finally|fn|for|foreach|function|global|goto|if|implements|include|include_once|instanceof|insteadof|interface|isset|list|match|namespace|new|or|print|private|protected|public|readonly|require|require_once|return|static|switch|throw|trait|try|unset|use|var|while|xor|yield|true|false|null|int|float|string|bool|void|mixed|iterable|object|self|parent|never|from)\b|\b\d[\d_]*(?:\.\d+)?\b|\\?[A-Za-z_]\w*(?:\\[A-Za-z_]\w*)+|[A-Z][A-Za-z0-9_]*|[A-Za-z_]\w*(?=\s*\()|===|!==|<=>|==|!=|<=|>=|&&|\|\||->|=>|::|\+\+|--|\?\?|[{}()\[\];,.:?=+\-*\/%<>!&|~@\\.]/g;

  const highlightPhp = (source) => {
    let out = '';
    let last = 0;
    let match;
    PHP_TOKEN.lastIndex = 0;
    while ((match = PHP_TOKEN.exec(source)) !== null) {
      if (match.index > last) out += escapeHtml(source.slice(last, match.index));
      const token = match[0];
      if (token.startsWith('<?') || token === '?>') out += span('tok-meta', token);
      else if (token.startsWith('//') || token.startsWith('/*')) out += span('tok-comment', token);
      else if (token.startsWith("'") || token.startsWith('"')) out += span('tok-string', token);
      else if (token.startsWith('#[')) out += span('tok-attribute', token);
      else if (token.startsWith('$')) out += span('tok-variable', token);
      else if (/^\d/.test(token)) out += span('tok-number', token);
      else if (PHP_KEYWORDS.has(token)) out += span('tok-keyword', token);
      else if (/^[A-Za-z_]\w*$/.test(token)) {
        out += /[A-Z]/.test(token.slice(0, 1)) || token.includes('\\')
          ? span('tok-type', token)
          : span('tok-function', token);
      } else if (token.includes('\\')) out += span('tok-type', token);
      else if (/^[\[\]{}();,.:?@]$/.test(token)) out += span('tok-punct', token);
      else out += span('tok-operator', token);
      last = match.index + token.length;
    }
    out += escapeHtml(source.slice(last));
    return out;
  };

  const BASH_TOKEN = /#[^\n]*|'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|\$\{[^}\n]+\}|\$[A-Za-z_]\w*|\b(?:if|then|elif|else|fi|for|in|do|done|case|esac|while|until|function|select|return|local|export|readonly|declare|set|unset|shift|exit|cd|echo|printf|test|true|false)\b|\b\d+\b|--[A-Za-z0-9-]+|\|\||&&|[|&;()<>]/g;
  const BASH_KEYWORDS = new Set([
    'if', 'then', 'elif', 'else', 'fi', 'for', 'in', 'do', 'done', 'case', 'esac', 'while',
    'until', 'function', 'select', 'return', 'local', 'export', 'readonly', 'declare', 'set',
    'unset', 'shift', 'exit', 'cd', 'echo', 'printf', 'test', 'true', 'false',
  ]);

  const highlightBash = (source) => {
    let out = '';
    let last = 0;
    let match;
    BASH_TOKEN.lastIndex = 0;
    while ((match = BASH_TOKEN.exec(source)) !== null) {
      if (match.index > last) out += escapeHtml(source.slice(last, match.index));
      const token = match[0];
      if (token.startsWith('#')) out += span('tok-comment', token);
      else if (token.startsWith("'") || token.startsWith('"')) out += span('tok-string', token);
      else if (token.startsWith('$')) out += span('tok-variable', token);
      else if (/^\d+$/.test(token)) out += span('tok-number', token);
      else if (BASH_KEYWORDS.has(token)) out += span('tok-keyword', token);
      else if (token.startsWith('--')) out += span('tok-attribute', token);
      else out += span('tok-operator', token);
      last = match.index + token.length;
    }
    out += escapeHtml(source.slice(last));
    return out;
  };

  const JSON_TOKEN = /"(?:\\.|[^"\\])*"(?=\s*:)|"(?:\\.|[^"\\])*"|-?\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b|\b(?:true|false|null)\b|[{}[\],:]/g;
  const highlightJson = (source) => {
    let out = '';
    let last = 0;
    let match;
    JSON_TOKEN.lastIndex = 0;
    while ((match = JSON_TOKEN.exec(source)) !== null) {
      if (match.index > last) out += escapeHtml(source.slice(last, match.index));
      const token = match[0];
      const after = source.slice(match.index + token.length);
      if (token.startsWith('"') && /^\s*:/.test(after)) out += span('tok-property', token);
      else if (token.startsWith('"')) out += span('tok-string', token);
      else if (/^-?\d/.test(token)) out += span('tok-number', token);
      else if (/^(true|false|null)$/.test(token)) out += span('tok-keyword', token);
      else out += span('tok-punct', token);
      last = match.index + token.length;
    }
    out += escapeHtml(source.slice(last));
    return out;
  };

  const SQL_KEYWORDS = /\b(?:select|from|where|insert|into|values|update|set|delete|create|table|alter|drop|join|left|right|inner|outer|on|and|or|not|null|is|in|as|order|by|group|having|limit|offset|primary|key|foreign|references|unique|default|constraint|index|begin|commit|rollback|transaction|distinct|count|sum|avg|min|max|case|when|then|else|end)\b/gi;
  const SQL_TOKEN = /--[^\n]*|\/\*[\s\S]*?\*\/|'(?:''|[^'])*'|\b\d+(?:\.\d+)?\b|\b(?:select|from|where|insert|into|values|update|set|delete|create|table|alter|drop|join|left|right|inner|outer|on|and|or|not|null|is|in|as|order|by|group|having|limit|offset|primary|key|foreign|references|unique|default|constraint|index|begin|commit|rollback|transaction|distinct|count|sum|avg|min|max|case|when|then|else|end)\b|[(),.;*+=<>!-]/gi;
  const highlightSql = (source) => {
    let out = '';
    let last = 0;
    let match;
    SQL_TOKEN.lastIndex = 0;
    while ((match = SQL_TOKEN.exec(source)) !== null) {
      if (match.index > last) out += escapeHtml(source.slice(last, match.index));
      const token = match[0];
      if (token.startsWith('--') || token.startsWith('/*')) out += span('tok-comment', token);
      else if (token.startsWith("'")) out += span('tok-string', token);
      else if (/^\d/.test(token)) out += span('tok-number', token);
      else if (SQL_KEYWORDS.test(token)) {
        SQL_KEYWORDS.lastIndex = 0;
        out += span('tok-keyword', token);
      } else if (/^[(),.;]$/.test(token)) out += span('tok-punct', token);
      else out += span('tok-operator', token);
      last = match.index + token.length;
    }
    out += escapeHtml(source.slice(last));
    return out;
  };

  const highlightTree = (source) => source.split('\n').map((line) => {
    if (!line.trim()) return '';
    const trimmed = line.trim();
    if (trimmed.endsWith('/')) {
      const indent = line.slice(0, line.length - trimmed.length);
      return `${escapeHtml(indent)}<span class="tok-type">${escapeHtml(trimmed)}</span>`;
    }
    return escapeHtml(line);
  }).join('\n');

  const highlightCode = (source, language) => {
    switch (language) {
      case 'php': return highlightPhp(source);
      case 'bash':
      case 'sh':
      case 'shell': return highlightBash(source);
      case 'json': return highlightJson(source);
      case 'sql': return highlightSql(source);
      case 'tree': return highlightTree(source);
      default: return escapeHtml(source);
    }
  };

  const copyToClipboard = async (text) => {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      try {
        await navigator.clipboard.writeText(text);
        return true;
      } catch {
        // Fall through to the selection-based fallback.
      }
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.top = '-1000px';
    textarea.style.opacity = '0';
    document.body.append(textarea);
    textarea.select();
    let copied = false;
    try {
      copied = typeof document.execCommand === 'function' && document.execCommand('copy');
    } catch {
      copied = false;
    }
    textarea.remove();
    return copied;
  };

  const enhanceCodeBlock = (pre) => {
    const code = pre.querySelector('code');
    if (!code) return;
    const source = code.textContent;
    const language = (pre.dataset.language || 'text').toLowerCase();
    const label = pre.dataset.label || 'Snippet';
    if (!highlightedCode.has(code)) {
      code.innerHTML = highlightCode(source, language);
      highlightedCode.add(code);
    }
    pre.setAttribute('tabindex', '0');
    pre.setAttribute('role', 'region');
    pre.setAttribute('aria-label', `${label} code snippet`);
    if (pre.parentElement?.classList.contains('code-block')) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'code-block';
    const bar = document.createElement('div');
    bar.className = 'code-block__bar';

    const labelEl = document.createElement('span');
    labelEl.className = 'code-block__label';
    labelEl.textContent = label;

    const meta = document.createElement('span');
    meta.className = 'code-block__meta';
    const langEl = document.createElement('span');
    langEl.className = 'code-block__lang';
    langEl.textContent = language;
    const copyButton = document.createElement('button');
    copyButton.type = 'button';
    copyButton.className = 'code-block__copy';
    copyButton.textContent = 'Copy';
    copyButton.setAttribute('aria-label', `Copy ${label}`);
    const copyStatus = document.createElement('span');
    copyStatus.className = 'sr-only';
    copyStatus.setAttribute('role', 'status');
    copyStatus.setAttribute('aria-live', 'polite');

    meta.append(langEl, copyButton);
    bar.append(labelEl, meta);
    pre.parentNode.insertBefore(wrapper, pre);
    wrapper.append(bar, pre, copyStatus);

    copyButton.addEventListener('click', async () => {
      const copied = await copyToClipboard(source);
      copyButton.textContent = copied ? 'Copied' : 'Copy failed';
      copyButton.classList.toggle('is-copied', copied);
      copyStatus.textContent = copied ? 'Code copied to clipboard.' : 'Could not copy code.';
      const previousTimer = copyTimers.get(copyButton);
      if (previousTimer) window.clearTimeout(previousTimer);
      copyTimers.set(copyButton, window.setTimeout(() => {
        copyButton.textContent = 'Copy';
        copyButton.classList.remove('is-copied');
        copyStatus.textContent = '';
      }, 2000));
    });
  };

  document.querySelectorAll('pre.code, pre[data-language]').forEach(enhanceCodeBlock);

  // ---------------------------------------------------------------------------
  // Heading links
  // ---------------------------------------------------------------------------

  const headingText = (heading) => {
    const clone = heading.cloneNode(true);
    clone.querySelectorAll('.heading-anchor').forEach((anchor) => anchor.remove());
    return clone.textContent.replace(/\s+/g, ' ').trim();
  };

  const goToHash = (id) => {
    const targetHash = `#${id}`;
    if (window.location.hash === targetHash) {
      navigateFromHash();
      return;
    }
    window.location.hash = targetHash;
  };

  chapters.forEach((chapter) => {
    chapter.querySelectorAll('h2[id], h3[id]').forEach((heading) => {
      if (heading.querySelector('.heading-anchor')) return;
      const anchor = document.createElement('a');
      anchor.className = 'heading-anchor';
      anchor.href = `#${heading.id}`;
      anchor.textContent = '#';
      anchor.setAttribute('aria-label', `Link to section: ${headingText(heading)}`);
      anchor.addEventListener('click', (event) => {
        event.preventDefault();
        goToHash(heading.id);
      });
      heading.append(anchor);
    });
  });

  // ---------------------------------------------------------------------------
  // Navigation, theme-aware shell, progress and outline
  // ---------------------------------------------------------------------------

  const markNavRead = () => {
    navLinks.forEach((link, id) => {
      link.classList.toggle('is-read', readSet.has(id));
      link.dataset.read = readSet.has(id) ? 'true' : 'false';
    });
  };

  const buildChapterNav = () => {
    if (!chapterNav) return;
    chapterNav.replaceChildren();
    let lastPart = '';
    for (const chapter of chapters) {
      const part = chapter.dataset.part || 'Chapters';
      if (part !== lastPart) {
        const heading = document.createElement('div');
        heading.className = 'nav-part';
        heading.textContent = part;
        chapterNav.append(heading);
        lastPart = part;
      }
      const link = document.createElement('a');
      link.className = 'chapter-link';
      link.href = `#${chapter.id}`;
      link.dataset.chapterId = chapter.id;
      link.textContent = chapter.dataset.title || chapter.querySelector('h1')?.textContent || chapter.id;
      navLinks.set(chapter.id, link);
      chapterNav.append(link);
    }
    markNavRead();
  };

  const buildOutline = (chapter) => {
    if (!outline) return;
    outline.replaceChildren();
    const headings = Array.from(chapter.querySelectorAll('h2, h3')).filter((heading) => heading.id);
    for (const heading of headings) {
      const link = document.createElement('a');
      link.href = `#${heading.id}`;
      link.textContent = headingText(heading);
      if (heading.tagName === 'H3') link.classList.add('outline-sub');
      outline.append(link);
    }
  };

  const updateActiveHeading = () => {
    if (!outline || !currentChapter) return;
    const links = Array.from(outline.querySelectorAll('a'));
    if (!links.length) return;
    const topbarHeight = document.querySelector('.topbar')?.getBoundingClientRect().height || 0;
    const threshold = topbarHeight + 90;
    const headings = Array.from(currentChapter.querySelectorAll('h2[id], h3[id]'));
    let activeId = headings[0]?.id || null;
    for (const heading of headings) {
      if (heading.getBoundingClientRect().top <= threshold) activeId = heading.id;
      else break;
    }
    let activeLink = null;
    for (const link of links) {
      const isActive = activeId !== null && link.hash === `#${activeId}`;
      link.classList.toggle('is-active', isActive);
      if (isActive) {
        link.setAttribute('aria-current', 'location');
        activeLink = link;
      } else {
        link.removeAttribute('aria-current');
      }
    }
    if (activeLink && typeof activeLink.scrollIntoView === 'function') {
      const outlineRect = outline.getBoundingClientRect();
      const linkRect = activeLink.getBoundingClientRect();
      if (linkRect.top < outlineRect.top || linkRect.bottom > outlineRect.bottom) {
        activeLink.scrollIntoView({ block: 'nearest' });
      }
    }
  };

  const updateProgress = () => {
    if (!progressBar || !currentChapter) return;
    const rect = currentChapter.getBoundingClientRect();
    const total = currentChapter.offsetHeight - window.innerHeight * 0.42;
    const passed = Math.max(0, -rect.top + window.innerHeight * 0.22);
    const percent = total > 0 ? Math.min(100, Math.max(0, (passed / total) * 100)) : 100;
    progressBar.style.width = `${percent}%`;
  };

  const updateOnScroll = () => {
    if (scrollFrame) return;
    scrollFrame = window.requestAnimationFrame(() => {
      scrollFrame = 0;
      updateProgress();
      updateActiveHeading();
    });
  };

  const updatePagination = (index) => {
    if (!previousLink || !nextLink) return;
    const previous = chapters[index - 1];
    const next = chapters[index + 1];
    if (previous) {
      previousLink.href = `#${previous.id}`;
      previousLink.removeAttribute('aria-disabled');
      previousLink.removeAttribute('tabindex');
      previousLink.querySelector('.page-control-label').textContent = 'Previous chapter';
      previousLink.querySelector('.page-control-title').textContent = previous.dataset.title;
    } else {
      previousLink.href = '#chapter-welcome';
      previousLink.setAttribute('aria-disabled', 'true');
      previousLink.setAttribute('tabindex', '-1');
      previousLink.querySelector('.page-control-label').textContent = 'Start here';
      previousLink.querySelector('.page-control-title').textContent = 'The Stride Book';
    }
    if (next) {
      nextLink.href = `#${next.id}`;
      nextLink.removeAttribute('aria-disabled');
      nextLink.removeAttribute('tabindex');
      nextLink.querySelector('.page-control-label').textContent = 'Next chapter';
      nextLink.querySelector('.page-control-title').textContent = next.dataset.title;
    } else {
      nextLink.href = '#chapter-welcome';
      nextLink.setAttribute('aria-disabled', 'true');
      nextLink.setAttribute('tabindex', '-1');
      nextLink.querySelector('.page-control-label').textContent = 'You reached the end';
      nextLink.querySelector('.page-control-title').textContent = 'Return to the beginning';
    }
  };

  const updateReadButton = () => {
    if (!markRead || !currentChapter) return;
    const isRead = readSet.has(currentChapter.id);
    markRead.setAttribute('aria-pressed', String(isRead));
    markRead.textContent = isRead ? 'Completed ✓' : 'Mark as read';
  };

  const resolveTarget = () => {
    let id = '';
    try {
      id = decodeURIComponent(window.location.hash.slice(1));
    } catch {
      id = window.location.hash.slice(1);
    }
    const fallbackChapter = chapters.find((chapter) => chapter.id === id) || chapters[0];
    if (!id) return { chapter: fallbackChapter, heading: null };
    const target = document.getElementById(id);
    if (!target) return { chapter: fallbackChapter, heading: null };
    const chapter = target.closest('.chapter') || fallbackChapter;
    const heading = target !== chapter && target.closest('.chapter') ? target : null;
    return { chapter, heading };
  };

  const showChapter = (chapter) => {
    const index = chapterIndex.get(chapter.id);
    if (index === undefined) return;
    currentChapter = chapter;
    for (const item of chapters) item.hidden = item !== chapter;
    navLinks.forEach((link, id) => {
      const active = id === chapter.id;
      link.classList.toggle('is-active', active);
      if (active) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    });
    if (partLabel) partLabel.textContent = chapter.dataset.part || 'Stride Book';
    if (countLabel) countLabel.textContent = `Chapter ${index + 1} of ${chapters.length}`;
    const title = chapter.dataset.title || chapter.querySelector('h1')?.textContent || chapter.id;
    document.title = `${title} — The Stride Book`;
    updateReadButton();
    buildOutline(chapter);
    updatePagination(index);
    updateProgress();
    updateActiveHeading();
  };

  const scrollToHeading = (heading, behavior) => {
    heading.scrollIntoView({ behavior, block: 'start' });
    updateActiveHeading();
    updateProgress();
  };

  const navigateFromHash = ({ initial = false } = {}) => {
    const { chapter, heading } = resolveTarget();
    const chapterChanged = currentChapter?.id !== chapter.id;
    showChapter(chapter);
    window.requestAnimationFrame(() => {
      window.requestAnimationFrame(() => {
        if (heading) {
          scrollToHeading(
            heading,
            initial || chapterChanged ? 'auto' : scrollBehavior('smooth'),
          );
        } else {
          window.scrollTo({ top: 0, behavior: 'auto' });
        }
        updateProgress();
        updateActiveHeading();
      });
    });
  };

  // ---------------------------------------------------------------------------
  // Mobile sidebar with focus containment
  // ---------------------------------------------------------------------------

  const sidebarFocusable = () => Array.from(
    sidebar?.querySelectorAll('a[href], button:not([disabled]), input, [tabindex]:not([tabindex="-1"])') || [],
  ).filter((element) => !element.hidden && element.getClientRects().length > 0);

  const applySidebarState = () => {
    if (!sidebar) return;
    if (mobileQuery.matches && !menuOpen) {
      sidebar.setAttribute('inert', '');
      sidebar.setAttribute('aria-hidden', 'true');
    } else {
      sidebar.removeAttribute('inert');
      sidebar.removeAttribute('aria-hidden');
    }
  };

  const closeMenu = ({ restoreFocus = false } = {}) => {
    if (!sidebar || !menuToggle || !sidebarScrim) return;
    menuOpen = false;
    sidebar.classList.remove('is-open');
    sidebarScrim.classList.remove('is-open');
    menuToggle.setAttribute('aria-expanded', 'false');
    menuToggle.setAttribute('aria-label', 'Open chapter navigation');
    sidebarScrim.tabIndex = -1;
    document.body.classList.remove('menu-open');
    applySidebarState();
    if (restoreFocus) menuToggle.focus();
  };

  const openMenu = () => {
    if (!sidebar || !menuToggle || !sidebarScrim) return;
    if (!mobileQuery.matches) return;
    menuOpen = true;
    sidebar.classList.add('is-open');
    sidebarScrim.classList.add('is-open');
    menuToggle.setAttribute('aria-expanded', 'true');
    menuToggle.setAttribute('aria-label', 'Close chapter navigation');
    sidebarScrim.tabIndex = 0;
    document.body.classList.add('menu-open');
    applySidebarState();
    navLinks.get(currentChapter?.id)?.focus();
  };

  const onMobileChange = () => {
    if (!mobileQuery.matches) {
      menuOpen = false;
      sidebar?.classList.remove('is-open');
      sidebarScrim?.classList.remove('is-open');
      menuToggle?.setAttribute('aria-expanded', 'false');
      document.body.classList.remove('menu-open');
    }
    applySidebarState();
  };
  if (typeof mobileQuery.addEventListener === 'function') {
    mobileQuery.addEventListener('change', onMobileChange);
  } else if (typeof mobileQuery.addListener === 'function') {
    mobileQuery.addListener(onMobileChange);
  }

  menuToggle?.addEventListener('click', () => {
    if (menuOpen) closeMenu();
    else openMenu();
  });
  sidebarScrim?.addEventListener('click', () => closeMenu({ restoreFocus: true }));
  chapterNav?.addEventListener('click', (event) => {
    if (!event.target.closest('a') || !menuOpen) return;
    closeMenu();
    window.requestAnimationFrame(() => menuToggle?.focus());
  });

  // ---------------------------------------------------------------------------
  // Search
  // ---------------------------------------------------------------------------

  const hideSearch = () => {
    if (!searchResults || !searchInput) return;
    searchResults.hidden = true;
    searchInput.setAttribute('aria-expanded', 'false');
    searchInput.removeAttribute('aria-activedescendant');
  };

  const setActiveSearchResult = (index) => {
    if (!searchMatches.length || !searchResultsList || !searchInput) return;
    searchResultIndex = (index + searchMatches.length) % searchMatches.length;
    const links = Array.from(searchResultsList.querySelectorAll('.search-result'));
    links.forEach((link, i) => {
      const active = i === searchResultIndex;
      link.classList.toggle('is-active', active);
      link.setAttribute('aria-selected', String(active));
    });
    const activeLink = links[searchResultIndex];
    if (activeLink) {
      searchInput.setAttribute('aria-activedescendant', activeLink.id);
      activeLink.scrollIntoView({ block: 'nearest' });
    }
  };

  const appendHighlightedText = (element, text, query) => {
    const lower = text.toLocaleLowerCase();
    const needle = query.toLocaleLowerCase();
    const index = needle ? lower.indexOf(needle) : -1;
    if (index < 0) {
      element.textContent = text;
      return;
    }
    element.append(document.createTextNode(text.slice(0, index)));
    const mark = document.createElement('mark');
    mark.textContent = text.slice(index, index + needle.length);
    element.append(mark, document.createTextNode(text.slice(index + needle.length)));
  };

  const blockText = (element) => (element?.textContent || '').replace(/\s+/g, ' ').trim();

  const snippetForChapter = (chapter, query) => {
    const blocks = chapter.querySelectorAll('p, li');
    for (const block of blocks) {
      if (block.closest('.code-block__bar, .heading-anchor')) continue;
      const text = blockText(block);
      const index = text.toLocaleLowerCase().indexOf(query);
      if (index < 0) continue;
      const start = Math.max(0, index - 44);
      const end = Math.min(text.length, index + query.length + 78);
      return `${start > 0 ? '…' : ''}${text.slice(start, end)}${end < text.length ? '…' : ''}`;
    }
    return '';
  };

  const makeSearchResult = (chapter, heading, query, index) => {
    const link = document.createElement('a');
    link.className = 'search-result';
    link.id = `search-result-${index}`;
    link.href = `#${heading?.id || chapter.id}`;
    link.setAttribute('role', 'option');
    link.setAttribute('aria-selected', 'false');
    link.tabIndex = -1;
    const title = document.createElement('strong');
    title.textContent = chapter.dataset.title || chapter.querySelector('h1')?.textContent || chapter.id;
    const detail = document.createElement('span');
    const detailText = heading
      ? `Section · ${headingText(heading)}`
      : snippetForChapter(chapter, query) || chapter.querySelector('p')?.textContent.trim().slice(0, 120) || query;
    appendHighlightedText(detail, detailText, query);
    link.append(title, detail);
    link.addEventListener('click', (event) => {
      event.preventDefault();
      hideSearch();
      if (menuOpen) closeMenu();
      searchInput.blur();
      goToHash(heading?.id || chapter.id);
    });
    return link;
  };

  const searchBook = (raw) => {
    const query = raw.trim().toLocaleLowerCase();
    if (!searchResults || !searchResultsList || !searchInput) return;
    searchMatches = [];
    searchResultIndex = 0;
    searchResultsList.replaceChildren();
    if (searchEmpty) {
      searchEmpty.hidden = true;
      searchEmpty.textContent = '';
    }
    if (!query) {
      hideSearch();
      if (searchStatus) searchStatus.textContent = '';
      return;
    }

    for (const chapter of chapters) {
      const headings = Array.from(chapter.querySelectorAll('h1, h2, h3'));
      const headingMatches = headings.filter((heading) => headingText(heading).toLocaleLowerCase().includes(query));
      if (headingMatches.length) {
        for (const heading of headingMatches) {
          if (searchMatches.length >= 10) break;
          searchMatches.push({ chapter, heading });
        }
      } else {
        const clone = chapter.cloneNode(true);
        clone.querySelectorAll('.heading-anchor, .code-block__bar, .exercise-icon').forEach((node) => node.remove());
        if ((clone.textContent || '').toLocaleLowerCase().includes(query)) {
          searchMatches.push({ chapter, heading: null });
        }
      }
      if (searchMatches.length >= 10) break;
    }

    if (!searchMatches.length) {
      if (searchEmpty) {
        searchEmpty.hidden = false;
        searchEmpty.textContent = `No chapter matches “${raw.trim()}”. Try a broader term.`;
      }
      if (searchResultsTitle) searchResultsTitle.textContent = 'Search results';
      searchResults.hidden = false;
      searchInput.setAttribute('aria-expanded', 'true');
      searchInput.removeAttribute('aria-activedescendant');
      if (searchStatus) searchStatus.textContent = `No results for ${raw.trim()}.`;
      return;
    }

    searchMatches.forEach((match, index) => {
      const result = makeSearchResult(match.chapter, match.heading, query, index);
      searchResultsList.append(result);
    });
    if (searchResultsTitle) searchResultsTitle.textContent = `Search results · ${searchMatches.length}`;
    searchResults.hidden = false;
    searchInput.setAttribute('aria-expanded', 'true');
    setActiveSearchResult(0);
    if (searchStatus) {
      searchStatus.textContent = `${searchMatches.length} result${searchMatches.length === 1 ? '' : 's'} for ${raw.trim()}. Use the up and down arrow keys to navigate.`;
    }
  };

  const openActiveSearchResult = () => {
    if (!searchMatches.length) return;
    const result = searchMatches[searchResultIndex];
    hideSearch();
    if (menuOpen) closeMenu();
    searchInput.blur();
    goToHash(result.heading?.id || result.chapter.id);
  };

  searchInput?.addEventListener('input', () => {
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(() => searchBook(searchInput.value), 100);
  });
  searchInput?.addEventListener('focus', () => {
    if (searchInput.value.trim() && searchResults?.hidden) searchBook(searchInput.value);
  });
  searchInput?.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown') {
      if (!searchMatches.length || searchResults?.hidden) return;
      event.preventDefault();
      setActiveSearchResult(searchResultIndex + 1);
    } else if (event.key === 'ArrowUp') {
      if (!searchMatches.length || searchResults?.hidden) return;
      event.preventDefault();
      setActiveSearchResult(searchResultIndex - 1);
    } else if (event.key === 'Enter') {
      if (searchMatches.length && !searchResults?.hidden) {
        event.preventDefault();
        openActiveSearchResult();
      }
    } else if (event.key === 'Escape') {
      if (searchResults && !searchResults.hidden) {
        event.preventDefault();
        hideSearch();
      }
      searchInput.blur();
    }
  });

  document.addEventListener('pointerdown', (event) => {
    const target = event.target;
    if (!(target instanceof Element)) return;
    if (target.closest('#search-results') || target.closest('.search-box')) return;
    if (searchResults && !searchResults.hidden) hideSearch();
  });

  // ---------------------------------------------------------------------------
  // Global keyboard navigation
  // ---------------------------------------------------------------------------

  markRead?.addEventListener('click', () => {
    if (!currentChapter) return;
    if (readSet.has(currentChapter.id)) readSet.delete(currentChapter.id);
    else readSet.add(currentChapter.id);
    saveReadSet();
    updateReadButton();
    markNavRead();
  });

  document.addEventListener('keydown', (event) => {
    const target = event.target;
    const element = target instanceof Element ? target : null;
    const isTyping = element !== null
      && (element.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName));

    if (event.key === 'Escape' && menuOpen) {
      event.preventDefault();
      closeMenu({ restoreFocus: true });
      return;
    }
    if (event.key === 'Tab' && menuOpen) {
      const focusable = sidebarFocusable();
      if (!focusable.length) return;
      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      } else if (!sidebar.contains(document.activeElement)) {
        event.preventDefault();
        first.focus();
      }
      return;
    }
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    if (isTyping) return;
    if (event.key === '/') {
      event.preventDefault();
      searchInput?.focus();
      searchInput?.select();
      return;
    }
    const isInteractive = element?.closest('a, button, input, textarea, select, summary, [contenteditable]');
    if (isInteractive) return;
    if (event.key === 'ArrowLeft' && currentChapter) {
      const previous = chapters[chapterIndex.get(currentChapter.id) - 1];
      if (previous) goToHash(previous.id);
    } else if (event.key === 'ArrowRight' && currentChapter) {
      const next = chapters[chapterIndex.get(currentChapter.id) + 1];
      if (next) goToHash(next.id);
    }
  });

  // ---------------------------------------------------------------------------
  // Initialization
  // ---------------------------------------------------------------------------

  buildChapterNav();
  applySidebarState();
  navigateFromHash({ initial: true });
  window.addEventListener('hashchange', () => navigateFromHash());
  window.addEventListener('scroll', updateOnScroll, { passive: true });
  window.addEventListener('resize', () => {
    updateProgress();
    updateActiveHeading();
  });
  updateOnScroll();
})();
