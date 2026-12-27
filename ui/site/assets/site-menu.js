(() => {
  // The listeners sit on the document, so they work from the first paint, before the body has parsed.
  const panels = 'details[data-site-menu]';
  const openPanels = () => document.querySelectorAll(`${panels}[open]`);
  const close = (panel) => {
    panel.open = false;
  };

  // A panel taller than the window says so at its lower edge until its end is in view.
  const watched = new WeakSet();
  const watchEnd = (panel) => {
    const end = panel.querySelector('[data-menu-end]');
    if (!end || watched.has(end)) return;
    watched.add(end);
    const body = end.parentElement;
    new IntersectionObserver((entries) => {
      body.toggleAttribute('data-more', !entries.at(-1).isIntersecting);
    }, { root: body }).observe(end);
  };

  // A disclosure's toggle event does not bubble, so it is heard while it travels down to the panel.
  document.addEventListener('toggle', (event) => {
    if (!(event.target instanceof HTMLDetailsElement) || !event.target.matches(panels) || !event.target.open) return;
    watchEnd(event.target);
    event.target.querySelector(':scope > summary ~ * a[href]')?.focus({ preventScroll: true });
  }, true);

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    for (const panel of openPanels()) {
      close(panel);
      panel.querySelector(':scope > summary')?.focus({ preventScroll: true });
    }
  });

  document.addEventListener('click', (event) => {
    // The phone menu presses the header's appearance button; only a press by the visitor counts as outside.
    if (!(event.target instanceof Element) || !event.isTrusted) return;
    const link = event.target.closest('a[href]');
    const leaves = link && !(event.ctrlKey || event.metaKey || event.shiftKey || event.altKey);
    for (const panel of openPanels()) {
      if (panel.contains(event.target) && !leaves) continue;
      close(panel);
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
    if (panel && !panel.contains(event.relatedTarget)) close(panel);
  });

  // On a phone the header has no room for the appearance button, so the menu presses it.
  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-appearance-switch]')) return;
    document.querySelector('[data-appearance-toggle]')?.click();
  });

  // The search script, its stylesheet and the index load with the first opening. What is typed before
  // they arrive is searched for once they have.
  let search;
  const loadSearch = () => {
    search ??= new Promise((resolve, reject) => {
      const link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = '/assets/site/search.css';
      link.addEventListener('load', resolve, { once: true });
      link.addEventListener('error', () => reject(new Error('The search stylesheet did not load.')), { once: true });
      document.head.append(link);
    }).then(() => import('/assets/site/search.js')).catch((error) => {
      search = undefined;
      console.error(error);
      const status = document.getElementById('manual-search-status');
      if (status) status.textContent = 'Search is unavailable. Close it and open it to try again.';
    });
  };

  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    const dialog = document.querySelector('[data-search-dialog]');
    if (!(dialog instanceof HTMLDialogElement)) return;
    if (event.target.closest('[data-search-open]')) {
      dialog.showModal();
      loadSearch();
    } else if (event.target === dialog || event.target.closest('[data-search-close], [data-search-dialog] a[href]')) {
      // Outside its content a click lands on the dialog itself, which is its backdrop.
      dialog.close();
    }
  });
})();
