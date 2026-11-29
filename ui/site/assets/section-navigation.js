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
  let current = null;
  let frame = null;
  let requested = null;
  let arrival = null;

  function sectionAtReadingPosition() {
    const scrollable = root.scrollHeight - root.clientHeight;
    if (scrollable > 1 && scrollable - window.scrollY <= 1) return ordered.at(-1);

    const readingPosition = Number.parseFloat(getComputedStyle(root).scrollPaddingTop) || 0;
    let section = null;
    for (const entry of ordered) {
      if (entry.target.getBoundingClientRect().top > readingPosition + 1) break;
      section = entry;
    }
    return section;
  }

  function revealCurrent() {
    if (!current || desktop.clientHeight === 0 || desktop.scrollHeight <= desktop.clientHeight || desktop.contains(document.activeElement)) return;

    const link = current.links[0];
    const area = desktop.getBoundingClientRect();
    const item = link.getBoundingClientRect();
    if (item.top < area.top) desktop.scrollTop += item.top - area.top;
    else if (item.bottom > area.bottom) desktop.scrollTop += item.bottom - area.bottom;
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
    }
    revealCurrent();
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

  syncVisit();
})();
