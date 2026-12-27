(() => {
  const LIGHT = '(prefers-color-scheme: light)';
  const preference = window.matchMedia(LIGHT);
  const storageKey = 'baander-site-appearance';
  let choice = null;
  let button = null;
  // On a phone the header has no room for the button, so the menu holds one that says it in words.
  let entry = null;
  try {
    const saved = localStorage.getItem(storageKey);
    if (saved === 'light' || saved === 'dark') choice = saved;
  } catch {
    // System preference and the current page's toggle still work without storage.
  }
  // The media of a picture's light source: the system's preference decides until the visitor chooses.
  // Without a matching light source the picture falls through to its dark one.
  const dress = (source) => {
    const when = source.dataset.lightWhen;
    const media = { light: when || 'all', dark: 'not all' }[choice ?? ''] ?? [when, LIGHT].filter(Boolean).join(' and ');
    if (source.media !== media) source.media = media;
  };
  const dressAll = () => {
    for (const source of document.querySelectorAll('source[data-light-when]')) dress(source);
  };
  const apply = () => {
    const mode = choice ?? (preference.matches ? 'light' : 'dark');
    document.documentElement.dataset.theme = mode === 'light' ? 'balanced' : 'dark';
    const label = `Switch to ${mode === 'light' ? 'dark' : 'light'} mode`;
    if (button) {
      button.setAttribute('aria-label', label);
      button.title = label;
    }
    if (entry) entry.textContent = label;
  };
  apply();
  preference.addEventListener('change', apply);

  // A visitor's choice reaches each source as the parser inserts it, before the picture picks a
  // file, so only a file the browser fetched ahead of the parser can be of the other appearance.
  let parsing = null;
  if (choice !== null && document.readyState === 'loading') {
    parsing = new MutationObserver((records) => {
      for (const { addedNodes } of records) {
        for (const node of addedNodes) {
          if (node instanceof HTMLSourceElement && node.dataset.lightWhen !== undefined) dress(node);
        }
      }
    });
    parsing.observe(document.documentElement, { childList: true, subtree: true });
  }

  // The header renders the toggle at full size and the stylesheet reveals it once the root
  // carries a theme, which this script set above, so the header never changes size. Clicks are
  // handled from the document so the button works from its first paint, before the body has parsed.
  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-appearance-toggle], [data-appearance-switch]')) return;
    choice = document.documentElement.dataset.theme === 'balanced' ? 'dark' : 'light';
    apply();
    dressAll();
    try {
      localStorage.setItem(storageKey, choice);
    } catch {
      // Keep the manual choice for this page when storage is unavailable.
    }
  });
  const connect = () => {
    parsing?.disconnect();
    if (choice !== null) dressAll();
    button = document.querySelector('[data-appearance-toggle]');
    entry = document.querySelector('[data-appearance-switch]');
    if (button || entry) apply();
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', connect, { once: true });
  else connect();
})();
