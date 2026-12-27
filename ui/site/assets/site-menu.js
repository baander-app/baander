(() => {
  // The listeners sit on the document, so they work from the first paint, before the body has parsed.
  const panels = 'details[data-site-menu]';
  const openPanels = () => document.querySelectorAll(`${panels}[open]`);

  // What opening a panel sets up once: the note at its lower edge while its end is out of view, and a
  // wheel or a finger over it that never moves the page. A panel that scrolls keeps both to itself by
  // its overscroll behavior; browsers disagree about one that has nothing to scroll.
  const prepared = new WeakSet();
  const prepare = (body) => {
    if (prepared.has(body)) return;
    prepared.add(body);
    new IntersectionObserver((entries) => {
      body.toggleAttribute('data-more', !entries.at(-1).isIntersecting);
    }, { root: body }).observe(body.querySelector('[data-menu-end]'));
    const hold = (event) => {
      if (event.cancelable && !event.ctrlKey && !(event.touches?.length > 1) && body.scrollHeight <= body.clientHeight) event.preventDefault();
    };
    body.addEventListener('wheel', hold, { passive: false });
    body.addEventListener('touchmove', hold, { passive: false });
  };

  // A disclosure's toggle event does not bubble, so it is heard while it travels down to the panel.
  document.addEventListener('toggle', (event) => {
    if (!(event.target instanceof HTMLDetailsElement) || !event.target.matches(panels) || !event.target.open) return;
    const body = event.target.querySelector('.menu-panel-body');
    prepare(body);
    // A panel too long for the window scrolls until the entry for the page stands clear of the note.
    const entry = (body.querySelector('[aria-current="page"]') ?? body.querySelector('[aria-current]'))?.closest('.menu-entry');
    if (entry) body.scrollTop += Math.max(0, entry.getBoundingClientRect().bottom - body.getBoundingClientRect().bottom + 72);
  }, true);

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      for (const panel of openPanels()) {
        panel.open = false;
        panel.querySelector(':scope > summary').focus({ preventScroll: true });
      }
      return;
    }
    if (!['ArrowDown', 'ArrowUp'].includes(event.key) || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
    const from = event.target instanceof Element ? event.target : null;
    const panel = from?.closest(panels);
    if (!panel || (!panel.open && event.key === 'ArrowUp')) return;
    // The arrows walk from the title through what the panel shows, and back.
    event.preventDefault();
    panel.open = true;
    const stops = [...panel.querySelectorAll('summary, a[href], button:not([tabindex])')].filter((stop) => stop.checkVisibility({ visibilityProperty: true }));
    stops[stops.indexOf(from) + (event.key === 'ArrowDown' ? 1 : -1)]?.focus();
  });

  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    const link = event.target.closest('a[href]');
    const leaves = link && !(event.ctrlKey || event.metaKey || event.shiftKey || event.altKey);
    for (const panel of openPanels()) {
      if (panel.contains(event.target) && !leaves) continue;
      panel.open = false;
      // An entry may lead to a place on this page. Without the focus in the header, the jump keeps clear of it.
      if (link && panel.contains(link)) link.blur();
    }
  });

  document.addEventListener('pointerdown', (event) => {
    // The press keeps the focus where it is, because a panel closes when the focus leaves it.
    if (event.target instanceof Element && event.target.closest('[data-menu-more]')) event.preventDefault();
  });
  document.addEventListener('click', (event) => {
    const body = event.target instanceof Element ? event.target.closest('[data-menu-more]')?.parentElement : null;
    if (!body) return;
    const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
    // What stood just above the button stays in view, so nobody loses their place in the list.
    body.scrollBy({ top: body.clientHeight - 96, behavior: calm ? 'auto' : 'smooth' });
  });

  // Only a move to another element closes the panel: focus that leaves the window, or a click on
  // the panel's own text, has no new target and keeps it open.
  document.addEventListener('focusout', (event) => {
    if (!(event.relatedTarget instanceof Node) || !(event.target instanceof Element)) return;
    const panel = event.target.closest(`${panels}[open]`);
    if (panel && !panel.contains(event.relatedTarget)) panel.open = false;
  });

  // The search script, its stylesheet and the index load with the first opening. What is typed before
  // they arrive is searched for once they have.
  let search;
  let searchAttempts = 0;
  const loadSearch = () => {
    search ??= new Promise((resolve, reject) => {
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = '/assets/site/search.css';
      link.addEventListener('load', resolve, { once: true });
      link.addEventListener('error', () => reject(new Error('The search stylesheet did not load.')), { once: true });
      document.head.append(link);
      // A browser may keep a failed import under its address, so each new attempt has one of its own.
    }).then(() => import(`/assets/site/search.js${searchAttempts ? `?retry=${searchAttempts}` : ''}`)).catch((error) => {
      search = undefined;
      searchAttempts += 1;
      console.error(error);
      document.getElementById('manual-search-status').textContent = 'Search is unavailable. Check your connection and try again, or start here:';
      for (const step of document.querySelectorAll('[data-search-retry], [data-search-help]')) step.hidden = false;
    });
  };

  const openSearch = (dialog) => {
    if (!dialog.open) dialog.showModal();
    // The words of the last search are selected, so typing starts a new one.
    const field = dialog.querySelector('input');
    field.focus();
    field.select();
    loadSearch();
  };

  // Both keys open the search in the application too. A field keeps what is typed in it.
  document.addEventListener('keydown', (event) => {
    const slash = event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey;
    const control = event.key?.toLowerCase() === 'k' && (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey;
    const dialog = document.querySelector('[data-search-dialog]');
    if (!(slash || control) || !dialog || event.isComposing
      || (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]'))) return;
    event.preventDefault();
    openSearch(dialog);
  });

  // The search script follows an Enter that came before it, unless the words have changed since.
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.isComposing && event.target?.id === 'manual-search-input') event.target.dataset.entered = event.target.value;
  });

  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    const dialog = document.querySelector('[data-search-dialog]');
    if (!(dialog instanceof HTMLDialogElement)) return;
    if (event.target.closest('[data-search-open], [data-search-retry]')) {
      openSearch(dialog);
    } else if (event.target === dialog || event.target.closest('[data-search-close], [data-search-dialog] a[href]')) {
      // Outside its content a click lands on the dialog itself, which is its backdrop.
      dialog.close();
    }
  });
})();
