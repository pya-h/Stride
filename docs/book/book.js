(() => {
  'use strict';

  const root = document.documentElement;
  const chapters = Array.from(document.querySelectorAll('.chapter'));
  const chapterNav = document.querySelector('#chapter-nav');
  const outline = document.querySelector('#chapter-outline');
  const searchInput = document.querySelector('#book-search');
  const searchResults = document.querySelector('#search-results');
  const sidebar = document.querySelector('#book-sidebar');
  const menuToggle = document.querySelector('#menu-toggle');
  const sidebarScrim = document.querySelector('#sidebar-scrim');
  const progressBar = document.querySelector('#progress-bar');
  const partLabel = document.querySelector('#chapter-part');
  const countLabel = document.querySelector('#chapter-count');
  const markRead = document.querySelector('#mark-read');
  const previousLink = document.querySelector('#previous-chapter');
  const nextLink = document.querySelector('#next-chapter');
  const navLinks = new Map();
  const chapterIndex = new Map(chapters.map((chapter, index) => [chapter.id, index]));
  const progressKey = 'stride-book-read-chapters';
  const themeKey = 'stride-book-theme';
  let currentChapter = chapters[0];
  let searchMatches = [];
  let searchResultIndex = 0;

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

  const setTheme = (theme) => {
    root.dataset.theme = theme;
    const dark = theme === 'dark';
    document.querySelector('.sun-icon').style.display = dark ? 'none' : 'block';
    document.querySelector('.moon-icon').style.display = dark ? 'block' : 'none';
    document.querySelector('#theme-toggle').setAttribute(
      'aria-label',
      dark ? 'Switch to light theme' : 'Switch to dark theme',
    );
    try {
      localStorage.setItem(themeKey, theme);
    } catch {
      // Theme remains active for this page even if storage is unavailable.
    }
  };

  let initialTheme;
  try {
    initialTheme = localStorage.getItem(themeKey);
  } catch {
    initialTheme = null;
  }
  setTheme(initialTheme || (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));
  document.querySelector('#theme-toggle').addEventListener('click', () => {
    setTheme(root.dataset.theme === 'dark' ? 'light' : 'dark');
  });

  const markNavRead = () => {
    navLinks.forEach((link, id) => link.classList.toggle('is-read', readSet.has(id)));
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
      link.textContent = heading.textContent.trim();
      if (heading.tagName === 'H3') link.classList.add('outline-sub');
      outline.append(link);
    }
  };

  const updatePagination = (index) => {
    const previous = chapters[index - 1];
    const next = chapters[index + 1];
    if (previous) {
      previousLink.href = `#${previous.id}`;
      previousLink.removeAttribute('aria-disabled');
      previousLink.querySelector('.page-control-label').textContent = 'Previous chapter';
      previousLink.querySelector('.page-control-title').textContent = previous.dataset.title;
    } else {
      previousLink.href = '#';
      previousLink.setAttribute('aria-disabled', 'true');
      previousLink.querySelector('.page-control-label').textContent = 'Start here';
      previousLink.querySelector('.page-control-title').textContent = 'The Stride Book';
    }
    if (next) {
      nextLink.href = `#${next.id}`;
      nextLink.removeAttribute('aria-disabled');
      nextLink.querySelector('.page-control-label').textContent = 'Next chapter';
      nextLink.querySelector('.page-control-title').textContent = next.dataset.title;
    } else {
      nextLink.href = '#chapter-welcome';
      nextLink.setAttribute('aria-disabled', 'true');
      nextLink.querySelector('.page-control-label').textContent = 'You reached the end';
      nextLink.querySelector('.page-control-title').textContent = 'Return to the beginning';
    }
  };

  const updateReadButton = () => {
    const isRead = readSet.has(currentChapter.id);
    markRead.setAttribute('aria-pressed', String(isRead));
    markRead.textContent = isRead ? 'Completed ✓' : 'Mark as read';
  };

  const resolveChapterFromHash = () => {
    const id = decodeURIComponent(window.location.hash.slice(1));
    if (!id) return chapters[0];
    const target = document.getElementById(id);
    return target?.closest('.chapter') || chapters.find((chapter) => chapter.id === id) || chapters[0];
  };

  const showChapter = (chapter, { scroll = false } = {}) => {
    const index = chapterIndex.get(chapter.id);
    if (index === undefined) return;
    currentChapter = chapter;
    for (const item of chapters) item.hidden = item !== chapter;
    navLinks.forEach((link, id) => link.classList.toggle('is-active', id === chapter.id));
    partLabel.textContent = chapter.dataset.part || 'Stride Book';
    countLabel.textContent = `Chapter ${index + 1} of ${chapters.length}`;
    updateReadButton();
    buildOutline(chapter);
    updatePagination(index);
    updateProgress();
    if (scroll) {
      document.querySelector('#book-content').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  };

  const updateProgress = () => {
    if (!progressBar || !currentChapter) return;
    const rect = currentChapter.getBoundingClientRect();
    const total = currentChapter.offsetHeight - window.innerHeight * 0.42;
    const passed = Math.max(0, -rect.top + window.innerHeight * 0.22);
    const percent = total > 0 ? Math.min(100, (passed / total) * 100) : 100;
    progressBar.style.width = `${percent}%`;
  };

  const closeMenu = ({ restoreFocus = false } = {}) => {
    sidebar.classList.remove('is-open');
    sidebarScrim.classList.remove('is-open');
    menuToggle.setAttribute('aria-expanded', 'false');
    menuToggle.setAttribute('aria-label', 'Open chapter navigation');
    if (restoreFocus) menuToggle.focus();
  };

  const openMenu = () => {
    sidebar.classList.add('is-open');
    sidebarScrim.classList.add('is-open');
    menuToggle.setAttribute('aria-expanded', 'true');
    menuToggle.setAttribute('aria-label', 'Close chapter navigation');
    navLinks.get(currentChapter.id)?.focus();
  };

  buildChapterNav();
  showChapter(resolveChapterFromHash());
  window.addEventListener('hashchange', () => showChapter(resolveChapterFromHash()));
  window.addEventListener('scroll', updateProgress, { passive: true });
  window.addEventListener('resize', updateProgress);

  markRead.addEventListener('click', () => {
    if (readSet.has(currentChapter.id)) readSet.delete(currentChapter.id);
    else readSet.add(currentChapter.id);
    saveReadSet();
    updateReadButton();
    markNavRead();
  });

  menuToggle.addEventListener('click', () => {
    if (sidebar.classList.contains('is-open')) closeMenu();
    else openMenu();
  });
  sidebarScrim.addEventListener('click', () => closeMenu({ restoreFocus: true }));
  chapterNav.addEventListener('click', (event) => {
    if (!event.target.closest('a') || !sidebar.classList.contains('is-open')) return;
    closeMenu();
    window.requestAnimationFrame(() => menuToggle.focus());
  });

  const makeSearchResult = (chapter, heading, query) => {
    const link = document.createElement('a');
    link.className = 'search-result';
    link.href = `#${heading?.id || chapter.id}`;
    const title = document.createElement('strong');
    title.textContent = chapter.dataset.title || '';
    const detail = document.createElement('span');
    detail.textContent = heading?.textContent.trim() || chapter.querySelector('p')?.textContent.trim().slice(0, 120) || query;
    link.append(title, detail);
    link.addEventListener('click', () => {
      searchInput.value = '';
      searchResults.hidden = true;
      closeMenu();
    });
    return link;
  };

  const searchBook = (raw) => {
    const query = raw.trim().toLocaleLowerCase();
    searchResults.replaceChildren();
    searchMatches = [];
    searchResultIndex = 0;
    if (!query) {
      searchResults.hidden = true;
      return;
    }

    const title = document.createElement('p');
    title.className = 'search-results-title';
    title.textContent = 'Search results';
    searchResults.append(title);
    for (const chapter of chapters) {
      const headings = Array.from(chapter.querySelectorAll('h1, h2, h3'));
      const matches = headings.filter((heading) => heading.textContent.toLocaleLowerCase().includes(query));
      if (matches.length) {
        for (const heading of matches) {
          searchMatches.push({ chapter, heading });
          searchResults.append(makeSearchResult(chapter, heading, query));
          if (searchMatches.length === 8) break;
        }
      } else if ((chapter.textContent || '').toLocaleLowerCase().includes(query)) {
        searchMatches.push({ chapter, heading: null });
        searchResults.append(makeSearchResult(chapter, null, query));
      }
      if (searchMatches.length >= 8) break;
    }
    if (!searchMatches.length) {
      const empty = document.createElement('p');
      empty.className = 'search-empty';
      empty.textContent = `No chapter matches “${raw.trim()}”. Try a broader term.`;
      searchResults.append(empty);
    }
    searchResults.hidden = false;
  };

  let searchTimer = 0;
  searchInput.addEventListener('input', () => {
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(() => searchBook(searchInput.value), 100);
  });
  searchInput.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      searchInput.value = '';
      searchResults.hidden = true;
      searchInput.blur();
    }
    if (event.key === 'Enter' && searchMatches.length) {
      const result = searchMatches[searchResultIndex];
      window.location.hash = result.heading?.id || result.chapter.id;
      searchResults.hidden = true;
      searchInput.blur();
    }
  });

  document.addEventListener('keydown', (event) => {
    const target = event.target;
    const isTyping = target instanceof HTMLElement
      && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
    if (event.key === 'Escape' && sidebar.classList.contains('is-open')) {
      closeMenu({ restoreFocus: true });
      return;
    }
    if (isTyping || event.altKey || event.ctrlKey || event.metaKey) return;
    if (event.key === '/') {
      event.preventDefault();
      searchInput.focus();
      searchInput.select();
    } else if (event.key === 'ArrowLeft') {
      const previous = chapters[chapterIndex.get(currentChapter.id) - 1];
      if (previous) window.location.hash = previous.id;
    } else if (event.key === 'ArrowRight') {
      const next = chapters[chapterIndex.get(currentChapter.id) + 1];
      if (next) window.location.hash = next.id;
    }
  });

  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver((entries) => {
      for (const entry of entries) {
        if (!entry.isIntersecting) continue;
        outline.querySelectorAll('a').forEach((link) => {
          link.classList.toggle('is-active', link.hash === `#${entry.target.id}`);
        });
      }
    }, { rootMargin: '-18% 0px -72% 0px', threshold: 0 });
    for (const heading of chapters.flatMap((chapter) => Array.from(chapter.querySelectorAll('h2, h3')))) {
      observer.observe(heading);
    }
  }
})();
