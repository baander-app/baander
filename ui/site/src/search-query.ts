/** What the search reads of Pagefind, whose own module loads with the first search. */
export interface Pagefind {
  options(options: { ranking: { metaWeights: Record<string, number> } }): Promise<void>;
  search(query: string, options?: { filters: { part: string } }): Promise<{ results: SearchResult[] }>;
}

export interface SearchResult {
  id: string;
  score: number;
  data(): Promise<SearchPage>;
}

export interface SearchPage {
  url: string;
  // The indexed text with `<` and `>` escaped; locations count its words.
  raw_content: string;
  // `label` names the part of the site a result comes from; each indexed page sets it.
  meta: { title: string; label: string };
  anchors: { element: string; id: string; text: string; location: number }[];
  weighted_locations: { location: number; balanced_score: number }[];
}

/** A hand-kept answer, as the build publishes it from `search-answers.php`. */
export interface Answer {
  words: string[];
  title: string;
  url: string;
  text: string;
  part: string;
  label: string;
}

export interface Findings {
  results: SearchResult[];
  /** The words of the query, each misspelled one as it was meant. */
  meant: string[];
  /** The words that were searched for. */
  known: string[];
  /** The words of the query that no page contains, the misspelled ones included. */
  missing: string[];
  /** The words that only begin like a word of the site. */
  similar: string[];
  /** No page contains all the words, so each result contains some of them. */
  partial: boolean;
}

// The operator manual and the feature pages answer a host's questions. The developer guide and the
// command reference use the same words more often, so their scores count for less.
const partFactors: Record<string, number> = {
  features: 1.1, operator: 1, home: 0.8, reference: 0.6, manual: 0.6, commands: 0.35, developer: 0.3, design: 0.3,
};

// Words that carry a question and not its subject, and the product's own name, which every page has.
const fillers = new Set(('a after am an and any are at be been bander baander but by can cannot cant could did do does doesnt dont for from had has have '
  + 'how i id if im in is isnt it its ive me my no not of on or our please should so that the their them then there these this to us use using '
  + 'want was way we what whats when where wheres which who why will with wont would you your').split(' '));

// Words that say little about which answer fits: "subtitles not working" asks about subtitles.
const faint = new Set('change computer enable find get need new open run see server show showing site system turn up web work working works'.split(' '));
const answerLimit = 2;

/** A word as it is compared: in lower case, without accents and punctuation. */
export const bare = (word: string): string => word.toLowerCase().normalize('NFD').replace(/[^\p{L}\p{N}]/gu, '');

/** The words of a question that carry its subject. */
export const subjectOf = (query: string): string[] => query.split(/\s+/).filter((word) => bare(word) && !fillers.has(bare(word)));

/** A rough stem, so that "installing" and "installation" meet "install". */
function stem(word: string): string {
  const plain = bare(word);
  return plain.length < 5 ? plain : plain.replace(/(?:ation|ing|ed|es|s|e)$/, '');
}

const weight = (word: string): number => faint.has(bare(word)) ? 0.25 : 1;

export const wordsOf = (page: SearchPage): string[] => page.raw_content.split(/\s+/);

/** Whether one letter more, less or other, or two neighbours the other way round, makes one word the other. */
function oneSlipApart(first: string, second: string): boolean {
  let same = 0;
  while (same < first.length && first[same] === second[same]) same += 1;
  const [left, right] = [first.slice(same), second.slice(same)];
  return left.slice(1) === right.slice(1) || left.slice(1) === right || left === right.slice(1)
    || (left.length > 1 && left[0] === right[1] && left[1] === right[0] && left.slice(2) === right.slice(2));
}

/** The words of the hand-kept answers, which name what people look for: a misspelled word may be one of them. */
const vocabularyOf = (answers: Answer[]): string[] =>
  [...new Set(answers.flatMap((answer) => [...answer.words, answer.title]).flatMap(subjectOf).map((word) => word.toLowerCase()))];

/** The site's index with the part each page belongs to, which decides its rank and its manual. */
export class SearchIndex {
  private readonly fits = new Map<string, Promise<'whole' | 'similar' | 'missing'>>();
  private readonly parts = new Map<string, string>();

  private constructor(private readonly pagefind: Pagefind, private readonly vocabulary: string[]) {}

  static async open(pagefind: Pagefind, answers: Answer[]): Promise<SearchIndex> {
    // Pagefind also searches the picture and the label of a page, which are not its subject.
    await pagefind.options({ ranking: { metaWeights: { title: 5, image: 0, image_alt: 0, label: 0 } } });
    return new SearchIndex(pagefind, vocabularyOf(answers));
  }

  partOf(result: SearchResult): string {
    return this.parts.get(result.id) ?? '';
  }

  async find(words: string[]): Promise<Findings> {
    const asked = (await Promise.all(words.map((word) => this.spelled(word)))).flat();
    const fits = await Promise.all(asked.map((word) => this.fit(word)));
    const corrected = new Map(asked.flatMap((word, index) => {
      const meant = fits[index] === 'whole' ? undefined : this.corrected(word);
      return meant ? [[word, meant] as const] : [];
    }));
    const missing = asked.filter((word, index) => fits[index] === 'missing' || corrected.has(word));
    const similar = asked.filter((word, index) => fits[index] === 'similar' && !corrected.has(word));
    const known = asked.flatMap((word) => corrected.get(word) ?? (missing.includes(word) ? [] : word));
    const results = known.length ? await this.ranked(known.join(' ')) : [];
    const partial = !results.length && known.length > 1;
    return {
      results: partial ? await this.withSomeOf(known) : results,
      meant: words.map((word) => corrected.get(word) ?? word), known, missing, similar, partial,
    };
  }

  private corrected(word: string): string | undefined {
    const typed = bare(word);
    // A word that is still being typed is no slip, and neither is one that only an answer has.
    if (typed.length < 5 || this.vocabulary.some((other) => bare(other).startsWith(typed))) return undefined;
    return this.vocabulary.find((other) => other.length >= 5 && oneSlipApart(typed, bare(other)));
  }

  /** An address, a path or a key such as `192.168.1.20` that no page has as one word is asked for by its parts. */
  private async spelled(word: string): Promise<string[]> {
    const pieces = word.split(/[^\p{L}\p{N}]+/u).filter(Boolean);
    return pieces.length < 2 || await this.fit(word) === 'whole' ? [word] : pieces;
  }

  /**
   * Pagefind answers a word it lacks with the longest indexed word that begins it: "unraid" finds the
   * option "-u". A quoted word matches only itself in its other endings; without such a match the words
   * the best pages were found by tell a word that is still being typed or misspelled from an unknown one.
   */
  private fit(word: string): Promise<'whole' | 'similar' | 'missing'> {
    const typed = bare(word);
    const known = this.fits.get(typed);
    if (known) return known;
    const fit = (async () => {
      if ((await this.pagefind.search(`"${word.replaceAll('"', '')}"`)).results.length) return 'whole';
      const pages = await Promise.all((await this.ranked(word)).slice(0, 3).map((result) => result.data()));
      const found = pages.flatMap((page) => {
        const words = wordsOf(page);
        return page.weighted_locations.map(({ location }) => bare(words[location] ?? ''));
      });
      if (found.some((other) => other.includes(typed))) return 'whole';
      const resembles = Math.max(4, Math.ceil(typed.length * 0.6));
      return typed.length >= 4 && found.some((other) => other.startsWith(typed.slice(0, resembles))) ? 'similar' : 'missing';
    })();
    this.fits.set(typed, fit);
    return fit;
  }

  private async ranked(query: string): Promise<SearchResult[]> {
    // A result does not say which part its page belongs to, so each part is asked by itself. A search
    // without words would name the pages of a part at once, but loads the whole index for it.
    const byPart = await Promise.all(Object.entries(partFactors).map(async ([part, factor]) => {
      const { results } = await this.pagefind.search(query, { filters: { part } });
      return results.map((result) => {
        this.parts.set(result.id, part);
        // Pagefind releases a result's data once its result object is collected, so `data` keeps that object.
        return { id: result.id, score: result.score * factor, data: () => result.data() };
      });
    }));
    return byScore(byPart.flat());
  }

  /** Pages with some of the words; one that has more of them stands before one that has fewer. */
  private async withSomeOf(words: string[]): Promise<SearchResult[]> {
    const merged = new Map<string, SearchResult & { matches: number }>();
    for (const results of await Promise.all(words.map((word) => this.ranked(word)))) {
      for (const result of results) {
        const other = merged.get(result.id);
        merged.set(result.id, other ? { ...other, matches: other.matches + 1, score: other.score + result.score } : { ...result, matches: 1 });
      }
    }
    return byScore([...merged.values()].map((result) => ({ ...result, score: result.score * result.matches })));
  }
}

const byScore = (results: SearchResult[]): SearchResult[] => results.sort((first, second) => second.score - first.score);

/**
 * The hand-kept answers whose words are all in the question and carry most of it, the closest first.
 * The last word may still be growing.
 */
export function answersTo(words: string[], answers: Answer[]): Answer[] {
  const asked = new Set(words.map(stem));
  const total = words.reduce((sum, word) => sum + weight(word), 0);
  const last = stem(words.at(-1) ?? '');
  // A word that is begun counts for a little less than a whole one, so "port" is not "portainer".
  const share = (word: string): number => asked.has(word) ? 1 : last.length >= 4 && word.startsWith(last) ? 0.9 : 0;
  const closeness = (answer: Answer): number => Math.max(...answer.words.map((entry) => {
    const shares = subjectOf(entry).map((word) => share(stem(word)) * weight(word));
    return shares.includes(0) ? 0 : shares.reduce((sum, value) => sum + value, 0) / total;
  }));
  const fitting = answers.map((answer) => ({ answer, closeness: closeness(answer) })).filter((entry) => entry.closeness >= 0.6);
  const best = Math.max(...fitting.map((entry) => entry.closeness));
  return fitting.filter((entry) => entry.closeness === best).slice(0, answerLimit).map(({ answer }) => answer);
}
