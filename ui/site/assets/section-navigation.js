(() => {
  function fragmentId(hash) {
    try {
      return decodeURIComponent(hash.slice(1));
    } catch {
      return '';
    }
  }

  const sections = new Map();
  for (const link of document.querySelectorAll('.section-navigation a[href^="#"]')) {
    const id = fragmentId(link.hash);
    const target = document.getElementById(id);
    if (!target) continue;

    if (!sections.has(id)) sections.set(id, { target, links: [] });
    sections.get(id).links.push(link);
  }
  if (sections.size === 0) return;

  const ordered = [...sections.values()];
  const root = document.documentElement;
  const desktop = document.querySelector('.section-navigation-desktop');
  const bar = document.querySelector('[data-section-bar]');
  const barList = bar?.querySelector('nav');
  const barTitle = bar?.querySelector('[data-current-section]');
  let current = null;
  let frame = null;
  let requested = null;
  let arrival = null;

  function sectionAtReadingPosition() {
    const scrollable = root.scrollHeight - root.clientHeight;
    if (scrollable > 1 && scrollable - window.scrollY <= 1) return ordered.at(-1);

    // The page's own scroll padding is off while the focus is in the header or the bar.
    const readingPosition = Number.parseFloat(getComputedStyle(desktop).scrollMarginTop) || 0;
    let section = null;
    for (const entry of ordered) {
      if (entry.target.getBoundingClientRect().top > readingPosition + 1) break;
      section = entry;
    }
    return section;
  }

  function revealCurrent(list) {
    const link = current?.links.find((candidate) => list?.contains(candidate));
    if (!link || list.clientHeight === 0 || list.scrollHeight <= list.clientHeight || list.contains(document.activeElement)) return;

    const area = list.getBoundingClientRect();
    const item = link.getBoundingClientRect();
    if (item.top < area.top) list.scrollTop += item.top - area.top;
    else if (item.bottom > area.bottom) list.scrollTop += item.bottom - area.bottom;
  }

  // The list ends above the window's lower edge, wherever the bar stands.
  function fitBar() {
    if (!bar?.open) return;
    const room = window.innerHeight - bar.getBoundingClientRect().bottom - 24;
    barList.style.setProperty('--section-room', `${Math.max(200, Math.floor(room))}px`);
  }

  function update() {
    frame = null;
    const position = window.scrollY;
    // A native fragment jump can stop short at the end of the page.
    if (requested) {
      arrival = { section: requested, position };
      requested = null;
    }
    if (arrival && arrival.position !== position) arrival = null;

    const next = arrival?.section ?? sectionAtReadingPosition();
    if (next !== current) {
      for (const link of current?.links ?? []) link.removeAttribute('aria-current');
      for (const link of next?.links ?? []) link.setAttribute('aria-current', 'location');
      current = next;
      if (barTitle) barTitle.textContent = current?.links[0].textContent ?? '';
    }
    fitBar();
    revealCurrent(desktop);
  }

  function schedule() {
    if (frame === null) frame = requestAnimationFrame(update);
  }

  function selectFragment() {
    requested = sections.get(fragmentId(location.hash));
    arrival = null;
    schedule();
  }

  function syncVisit(event) {
    const navigation = performance.getEntriesByType('navigation')[0];
    if (event?.persisted || navigation?.type === 'back_forward') {
      schedule();
    } else {
      selectFragment();
    }
  }

  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', schedule);
  window.addEventListener('hashchange', selectFragment);
  window.addEventListener('pageshow', syncVisit);
  const content = ordered[0].target.closest('main');
  if (content) new ResizeObserver(schedule).observe(content);

  for (const { links } of ordered) {
    for (const link of links) {
      link.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        // Activating the same fragment again can scroll without firing hashchange.
        if (link.hash === location.hash) selectFragment();
      });
    }
  }

  if (bar) {
    bar.addEventListener('toggle', () => {
      fitBar();
      if (bar.open) revealCurrent(barList);
    });
    // The list lies over the page, so it goes once it has led somewhere, and when the reader turns away from it.
    document.addEventListener('click', (event) => {
      if (event.target instanceof Element && bar.contains(event.target) && !event.target.closest('a[href]')) return;
      bar.open = false;
    });
    bar.addEventListener('focusout', (event) => {
      if (event.relatedTarget instanceof Node && !bar.contains(event.relatedTarget)) bar.open = false;
    });
    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !bar.open) return;
      bar.open = false;
      bar.querySelector('summary').focus({ preventScroll: true });
    });
  }

  syncVisit();
})();
