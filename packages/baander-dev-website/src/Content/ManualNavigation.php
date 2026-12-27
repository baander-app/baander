<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

/**
 * The manual's pages in one order, for each guide: its first page, then its chapters, each followed by
 * the pages it lists, and a page followed by the pages that belong to it. The sidebar shows this order,
 * and the previous and the next page follow it, so they never lead anywhere the sidebar does not show.
 * They stay within a guide.
 *
 * @phpstan-type ManualLink array{url: string, title: string}
 * @phpstan-type ChapterPage array{url: string, title: string, group?: string, children?: list<ManualLink>}
 * @phpstan-type Chapter array{url: string, title: string, children?: list<ChapterPage>}
 */
final readonly class ManualNavigation
{
    /** @var array<string, array{above: list<ManualLink>, previous: ?ManualLink, next: ?ManualLink}> */
    private array $places;

    /** @param array{operator: list<Chapter>, developer: list<Chapter>} $guides each guide's chapters, its first page before them */
    public function __construct(public array $guides)
    {
        $places = [];
        foreach ($guides as $chapters) {
            $order = self::inOrder($chapters, []);
            foreach ($order as $position => ['page' => $page, 'above' => $above]) {
                $places[$page['url']] = [
                    'above' => $above,
                    'previous' => $order[$position - 1]['page'] ?? null,
                    'next' => $order[$position + 1]['page'] ?? null,
                ];
            }
        }
        $this->places = $places;
    }

    public function lists(string $url): bool
    {
        return isset($this->places[$url]);
    }

    /** @return list<ManualLink> the chapter and the page the page at this URL stands below, outermost first */
    public function above(string $url): array
    {
        return $this->places[$url]['above'] ?? [];
    }

    /** @return array{previous: ?ManualLink, next: ?ManualLink} */
    public function neighbors(string $url): array
    {
        return ['previous' => $this->places[$url]['previous'] ?? null, 'next' => $this->places[$url]['next'] ?? null];
    }

    /**
     * @param list<Chapter|ChapterPage> $entries
     * @param list<ManualLink> $above
     * @return list<array{page: ManualLink, above: list<ManualLink>}>
     */
    private static function inOrder(array $entries, array $above): array
    {
        $order = [];
        foreach ($entries as $entry) {
            $page = ['url' => $entry['url'], 'title' => $entry['title']];
            $order = [...$order, ['page' => $page, 'above' => $above], ...self::inOrder($entry['children'] ?? [], [...$above, $page])];
        }

        return $order;
    }
}
