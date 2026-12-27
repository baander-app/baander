(() => {
  const list = document.querySelector('.chapter-navigation');
  const chapters = list?.querySelector('nav');
  if (!chapters) return;

  // A list that scrolls keeps the wheel when it reaches its end. Chromium lets a list that fits keep it
  // too, and the page would then stand still under the pointer, so only a list that scrolls is marked.
  const watch = new ResizeObserver(() => {
    list.toggleAttribute('data-scrolls', list.scrollHeight > list.clientHeight);
  });
  watch.observe(list);
  watch.observe(chapters);

  // Long chapters can push the current page's link below the visible part of the sidebar.
  // Scroll only the sidebar's own scroll area so the link is centred; the page stays put.
  const current = chapters.querySelector('a[aria-current="page"]');
  if (!current) return;
  const reveal = () => {
    let container = current.parentElement;
    while (container && container !== document.body) {
      const { overflowY } = getComputedStyle(container);
      if ((overflowY === 'auto' || overflowY === 'scroll') && container.scrollHeight > container.clientHeight) break;
      container = container.parentElement;
    }
    if (!container || container === document.body) return;
    const link = current.getBoundingClientRect();
    const area = container.getBoundingClientRect();
    // The names of the open chapter and the open group stick to the upper edge and cover what passes below them.
    const covered = Number.parseFloat(getComputedStyle(container).scrollPaddingTop) || 0;
    if (link.top >= area.top + covered && link.bottom <= area.bottom) return;
    container.scrollTop += link.top - area.top - covered - (container.clientHeight - covered - link.height) / 2;
  };
  reveal();
  // In a narrow window the list is closed until somebody opens it.
  list.addEventListener('toggle', () => {
    if (list.open) reveal();
  });
})();
