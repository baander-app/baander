import { answersTo, bare, SearchIndex, subjectOf, type Answer, type Findings, type Pagefind, type SearchResult } from './search-query';
import { answerItem, pageItem } from './search-results';

// The parts a search keeps to when it starts in a manual.
const scopes: Record<string, { name: string; parts: string[] }> = {
  operator: { name: 'operator manual', parts: ['operator', 'commands'] },
  developer: { name: 'developer guide', parts: ['developer'] },
};
const pageSize = 8;
const wordLimit = 12;

// The page renders the dialog, and the menu script loads this one when somebody first opens it.
const mount = document.querySelector<HTMLElement>('#manual-search');
const frame = mount?.closest('dialog');
if (mount && frame) mountSearch(mount, frame);

function mountSearch(container: HTMLElement, dialog: HTMLDialogElement): void {
  const part = <T extends HTMLElement>(selector: string): T => container.querySelector<T>(selector)
    ?? (() => { throw new Error(`The search has no ${selector}.`); })();
  const input = part<HTMLInputElement>('#manual-search-input');
  const body = part('[data-search-body]');
  const status = part('#manual-search-status');
  const results = part('#manual-search-results');
  const more = part('[data-search-more]');
  const widen = part('[data-search-widen]');
  const retry = part('[data-search-retry]');
  const help = part('[data-search-help]');
  const scopeButtons = [...container.querySelectorAll<HTMLElement>('[data-search-in]')];

  let scope = scopes[container.dataset.searchScope ?? ''];
  let generation = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;
  let attempts = 0;
  let library: Promise<{ index: SearchIndex; answers: Answer[] }> | undefined;
  let found: { pages: SearchResult[]; shown: number; status: (shown: number) => string } | undefined;
  // Enter pressed before the results are there opens the first one as soon as they are.
  let opensFirst = false;
  // Results show other pages' text, so the fonts for every indexed character load only once results appear.
  let resultFonts = container.dataset.resultFonts;

  /** Shows one state of the dialog: its status and, of the parts below it, only the named ones. */
  const show = (text: string, ...visible: HTMLElement[]): void => {
    for (const element of [results, more, widen, retry, help]) element.hidden = !visible.includes(element);
    if (results.hidden) results.replaceChildren();
    results.setAttribute('aria-busy', 'false');
    status.textContent = text;
  };

  const fail = (error: unknown, current: number): void => {
    console.error(error);
    library = undefined;
    if (current === generation) show('Search is unavailable. Check your connection and try again, or start here:', retry, help);
  };

  const update = (): void => {
    generation += 1;
    const current = generation;
    clearTimeout(timer);
    opensFirst = false;
    const words = subjectOf(input.value).slice(0, wordLimit);
    if (!words.length) {
      show(scope ? `Searches the ${scope.name}.` : 'Searches the whole site.');
      // Words that only ask, such as "what is this", have no subject. While somebody types, one may follow.
      if (bare(input.value)) timer = setTimeout(() => show('These may help:', help), 600);
      return;
    }
    // The results of the words before stay until the new ones replace them, so the dialog keeps its size.
    if (results.hidden) show('Searching…');
    results.setAttribute('aria-busy', 'true');
    timer = setTimeout(() => {
      search(words, current).catch((error) => fail(error, current));
    }, 150);
  };

  async function load(): Promise<{ index: SearchIndex; answers: Answer[] }> {
    // A browser may keep a failed import under its address, so each new attempt has one of its own.
    const moduleUrl = `/pagefind/pagefind.js${attempts ? `?retry=${attempts}` : ''}`;
    attempts += 1;
    const [pagefind, answers] = await Promise.all([
      import(moduleUrl) as Promise<Pagefind>,
      fetch('/assets/site/search-answers.json').then((response) => response.json() as Promise<Answer[]>),
    ]);
    return { index: await SearchIndex.open(pagefind, answers), answers };
  }

  async function search(words: string[], current: number): Promise<void> {
    library ??= load();
    const { index, answers } = await library;
    if (current !== generation) return;
    const findings = await index.find(words);
    const inScope = (name: string): boolean => !scope || scope.parts.includes(name);
    // An answer outside the manual is better than none; its label says where it leads.
    const [here, anywhere] = [answers.filter((answer) => inScope(answer.part)), answers].map((some) => answersTo(findings.meant, some));
    const shownAnswers = here.length ? here : anywhere;
    const answered = new Set(shownAnswers.map((answer) => answer.url.split('#')[0]));
    // A page that an answer leads to is not listed a second time.
    const pages = findings.results.filter((result) => inScope(index.partOf(result)));
    const first = await Promise.all(pages.slice(0, pageSize + answered.size).map((result) => result.data()));
    if (current !== generation) return;
    pages.splice(0, first.length, ...pages.slice(0, first.length).filter((_, position) => !answered.has(first[position].url)));

    const elsewhere = pages.length ? 0 : findings.results.length;
    if (elsewhere) widen.textContent = `Search the whole site (${counted(elsewhere)})`;
    if (!pages.length && !shownAnswers.length) {
      if (elsewhere) {
        show(`The ${scope.name} does not mention this.`, widen);
      } else {
        show(`${unmentioned(findings.missing.length ? findings.missing : words)} These may help:`, help);
      }
    } else {
      found = { pages, shown: 0, status: (shown) => describe(findings, shown, pages.length) };
      const items = await nextItems();
      if (current !== generation) return;
      results.replaceChildren(...shownAnswers.map(answerItem), ...items);
      loadResultFonts();
      show(found.status(found.shown), results, ...(found.shown < pages.length ? [more] : []), ...(elsewhere && scope ? [widen] : []));
      body.scrollTop = 0;
    }
    if (opensFirst) open();
  }

  async function nextItems(): Promise<HTMLLIElement[]> {
    if (!found) return [];
    const next = found.pages.slice(found.shown, found.shown + pageSize);
    found.shown += next.length;
    return (await Promise.all(next.map((result) => result.data()))).map(pageItem);
  }

  function loadResultFonts(): void {
    if (!resultFonts) return;
    const stylesheet = document.createElement('link');
    stylesheet.rel = 'stylesheet';
    stylesheet.href = resultFonts;
    document.head.append(stylesheet);
    resultFonts = undefined;
  }

  /** Follows the first result, or the one step there is without any. */
  function open(): void {
    [results.querySelector('a'), widen, retry].find((target) => target?.checkVisibility())?.click();
  }

  function searchIn(name: string): void {
    scope = scopes[name];
    for (const button of scopeButtons) button.setAttribute('aria-pressed', String(button.dataset.searchIn === name));
    update();
  }

  function clear(): void {
    input.value = '';
    input.focus();
    update();
  }

  input.addEventListener('input', update);
  retry.addEventListener('click', () => {
    input.focus();
    update();
  });
  widen.addEventListener('click', () => {
    input.focus();
    searchIn('');
  });
  for (const button of scopeButtons) button.addEventListener('click', () => searchIn(button.dataset.searchIn ?? ''));
  more.addEventListener('click', () => {
    if (results.getAttribute('aria-busy') === 'true') return;
    const current = generation;
    results.setAttribute('aria-busy', 'true');
    nextItems().then((items) => {
      if (current !== generation || !found) return;
      results.append(...items);
      results.setAttribute('aria-busy', 'false');
      status.textContent = found.status(found.shown);
      more.hidden = found.shown >= found.pages.length;
      items[0]?.querySelector('a')?.focus();
    }).catch((error) => fail(error, current));
  });

  // Escape clears the words first and closes second. Browsers differ in what the key does in a search
  // field, so it is taken there; from anywhere else, and from a phone's back gesture, it asks the dialog.
  dialog.addEventListener('cancel', (event) => {
    if (event.target !== dialog || !input.value) return;
    event.preventDefault();
    clear();
  });
  container.addEventListener('keydown', (event) => {
    if (event.isComposing) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      if (input.value) clear();
      else dialog.close();
    } else if (event.key === 'Enter' && event.target === input) {
      event.preventDefault();
      if (results.getAttribute('aria-busy') === 'true') opensFirst = true;
      else open();
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      const stops = [input, ...results.querySelectorAll('a'), more].filter((stop) => stop.checkVisibility());
      const position = stops.findIndex((stop) => stop === document.activeElement);
      if (position < 0) return;
      event.preventDefault();
      stops[Math.max(0, Math.min(stops.length - 1, position + (event.key === 'ArrowDown' ? 1 : -1)))].focus();
    }
  });

  // The index loads while the first words are typed. If that fails, the first search tries again.
  library = load();
  library.catch(() => { library = undefined; });
  // The field takes text and Enter before this script arrives.
  update();
  opensFirst = input.value !== '' && input.dataset.entered === input.value;
}

const counted = (count: number): string => `${count} ${count === 1 ? 'page' : 'pages'}`;

const quoted = (words: string[], conjunction: string): string =>
  words.map((word) => `“${word}”`).join(', ').replace(/, (?=[^,]*$)/, ` ${conjunction} `);

const unmentioned = (words: string[]): string => `No page mentions ${quoted(words, 'or')}.`;

/** Says how many pages there are and, when they fit only loosely, in which way. */
function describe({ known, missing, similar, partial }: Findings, shown: number, total: number): string {
  const strangers = [...missing, ...similar];
  const loosely = [
    ...(strangers.length ? [unmentioned(strangers)] : []),
    ...(partial ? ['No page has all of these words.'] : []),
  ];
  if (!total) return [...loosely, 'This may help:'].join(' ');
  const kind = (() => {
    if (partial) return 'with some of them';
    if (similar.length) return 'with a similar word';
    return missing.length ? `for ${quoted(known, 'and')}` : '';
  })();
  const pages = kind ? `${total === 1 ? 'page' : 'pages'} ${kind}` : `matching ${total === 1 ? 'page' : 'pages'}`;
  return [...loosely, `${shown < total ? `Showing ${shown} of ${total}` : total} ${pages}.`].join(' ');
}
