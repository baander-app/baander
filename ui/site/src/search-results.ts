import { bare, wordsOf, type Answer, type SearchPage } from './search-query';

/** A stretch of a page under one heading; the opening is what stands above the first heading below the title. */
interface Section {
  title: string;
  url: string;
  opening: boolean;
  start: number;
  end: number;
  score: number;
}

const sectionLimit = 3;
const excerptLength = 36;
// How far before the match an excerpt may begin to start with a sentence, so the match stays in sight.
const excerptLead = 9;

export function pageItem(page: SearchPage): HTMLLIElement {
  const words = wordsOf(page).map((word) => word.replaceAll('&lt;', '<').replaceAll('&gt;', '>'));
  const hits = new Map(page.weighted_locations.map(({ location, balanced_score }) => [location, balanced_score]));
  const matched = new Set([...hits.keys()].map((location) => bare(words[location] ?? '')));
  const heading = (text: string): Node[] => {
    const parts = text.split(/\s+/);
    return marked(parts, (index) => matched.has(bare(parts[index])));
  };
  const title = heading(page.meta.title);
  const [opening, ...sections] = sectionsOf(page, words.length, hits);
  // A page whose title matches is what was asked for, so its opening introduces it.
  if (title.some((node) => node instanceof HTMLElement)) opening.score = Infinity;
  // Pagefind finds sections in page order; on a long page such as the glossary the strongest ones count.
  const best = [opening, ...sections].filter((section) => section.score > 0)
    .sort((first, second) => second.score - first.score).slice(0, sectionLimit);

  const item = document.createElement('li');
  item.append(hit({
    title, url: page.url, label: page.meta.label,
    excerpt: best.includes(opening) || !best.length ? excerpt(words, opening, hits) : [],
  }));
  for (const section of best) {
    if (!section.opening) item.append(hit({ title: heading(section.title), url: section.url, excerpt: excerpt(words, section, hits) }));
  }
  return item;
}

export function answerItem(answer: Answer): HTMLLIElement {
  const item = document.createElement('li');
  item.append(hit({ title: [answer.title], url: answer.url, label: answer.label, excerpt: [answer.text] }));
  return item;
}

/** One target: its link covers the title, the label and the excerpt. */
function hit(content: { title: (Node | string)[]; url: string; label?: string; excerpt: (Node | string)[] }): HTMLElement {
  const target = document.createElement('div');
  target.className = 'search-hit';
  const line = document.createElement('p');
  line.className = 'search-line';
  const link = document.createElement('a');
  link.href = content.url;
  link.append(...content.title);
  line.append(link);
  if (content.label === undefined) {
    link.className = 'search-section';
  } else {
    const label = document.createElement('span');
    label.className = 'search-context';
    label.textContent = content.label;
    line.append(' ', label);
  }
  target.append(line);
  if (content.excerpt.length) {
    const text = document.createElement('p');
    text.className = 'search-excerpt';
    text.append(...content.excerpt);
    target.append(text);
  }
  return target;
}

/** The opening of a page, then its sections. */
function sectionsOf(page: SearchPage, length: number, hits: Map<number, number>): Section[] {
  const headings = page.anchors
    .filter((anchor) => /^h[1-6]$/.test(anchor.element) && anchor.text.trim())
    .sort((first, second) => first.location - second.location);
  const title = headings.find((anchor) => anchor.element === 'h1');
  const others = headings.filter((anchor) => anchor !== title);
  const score = (from: number, to: number): number =>
    [...hits].reduce((total, [location, weight]) => location >= from && location < to ? total + weight : total, 0);
  const section = (heading: { text: string; location: number } | undefined, url: string, end: number): Section => ({
    title: heading?.text.trim() ?? '',
    url,
    opening: heading === title,
    start: heading ? heading.location + heading.text.trim().split(/\s+/).length : 0,
    end,
    score: score(heading?.location ?? 0, end),
  });
  return [
    section(title, page.url, others[0]?.location ?? length),
    ...others.map((heading, index) => section(heading, `${page.url}#${heading.id}`, others[index + 1]?.location ?? length)),
  ];
}

/**
 * The densest place of a section with its matches marked, from the start of a sentence where one is near.
 * The opening of a page introduces it, so there the first match counts.
 */
function excerpt(words: string[], section: Section, hits: Map<number, number>): (Node | string)[] {
  const inside = [...hits].filter(([location]) => location >= section.start && location < section.end);
  const weight = (from: number): number =>
    inside.reduce((total, [location, score]) => location >= from && location < from + excerptLength - excerptLead ? total + score : total, 0);
  const first = inside[0]?.[0] ?? section.start;
  const match = section.opening ? first : inside.reduce((best, [location]) => weight(location) > weight(best) ? location : best, first);
  let start = match;
  while (start > section.start && match - start < excerptLead && !/[.!?:]$/.test(words[start - 1])) start -= 1;
  const cut = start > section.start && !/[.!?]$/.test(words[start - 1]);
  const end = Math.min(section.end, start + excerptLength);
  return [
    ...(cut ? ['… '] : []),
    ...marked(words.slice(start, end), (index) => hits.has(start + index)),
    ...(end < section.end && !/[.!?]$/.test(words[end - 1]) ? ['…'] : []),
  ];
}

/** The words as text, the matching ones inside a mark. */
function marked(words: string[], matches: (index: number) => boolean): Node[] {
  return words.flatMap((word, index) => {
    const space = document.createTextNode(index ? ' ' : '');
    if (!matches(index)) return [space, document.createTextNode(word)];
    const mark = document.createElement('mark');
    mark.textContent = word;
    return [space, mark];
  });
}
