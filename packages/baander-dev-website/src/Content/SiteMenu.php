<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

use RuntimeException;
use Baander\DevWebsite\WebsiteBuilder;

/**
 * The site's top menu and its footer links. Product holds the feature pages under the groups of the
 * features overview, by name alone, after the overview itself. Resources and the footer are lists of
 * `ui/site/menu.php`, and each Resources entry has a description there. The first Resources entry
 * leads to the installation; the header and the invitation at the end of a page link to it too.
 *
 * The menu marks the page it is shown on: the entry for that page is the current page, an entry for
 * a section the page belongs to (the features, the operator manual or the developer guide) is marked
 * as its section, and a panel holding a marked entry is marked too.
 *
 * @phpstan-import-type PublicPage from WebsiteBuilder
 * @phpstan-type MenuEntry array{title: string, url: string, description: ?string}
 * @phpstan-type MarkedEntry array{title: string, url: string, description: ?string, current: ?string}
 * @phpstan-type MarkedPanel array{title: string, current: bool, groups: list<array{title: ?string, entries: list<MarkedEntry>}>}
 * @phpstan-type FooterLink array{title: string, url: string}
 */
final readonly class SiteMenu
{
    public const string PATH = 'ui/site/menu.php';
    private const array SHAPE = [
        'resources' => [['title' => FeatureField::Text, 'url' => FeatureField::Text, 'description' => FeatureField::Text]],
        'footer' => [['title' => FeatureField::Text, 'url' => FeatureField::Text]],
    ];
    /** Entries whose pages head a section: the entry is marked on every page below it. */
    private const array SECTIONS = ['/features/', '/docs/operator-guide/', '/docs/developer-guide/'];

    /**
     * @param array<string, list<array{title: ?string, entries: list<MenuEntry>}>> $panels each panel's groups by its title
     * @param list<FooterLink> $footer
     */
    private function __construct(private array $panels, private array $footer, private string $install) {}

    /** @param list<PublicPage> $featurePages the features overview and its pages, as FeaturePages loads them */
    public static function load(string $root, array $featurePages): self
    {
        $file = FeatureFile::read(rtrim($root, '/'), self::PATH, self::SHAPE);
        if ($file->errors !== []) {
            throw new RuntimeException(implode("\n", $file->errors));
        }
        $overview = array_find($featurePages, static fn(array $page): bool => $page['template'] === 'features')
            ?? throw new RuntimeException(self::PATH . ': the menu lists the feature pages, but there is no features overview');
        /** @var list<array{title: string, pages: list<array{name: string, url: string}>}> $groups */
        $groups = $overview['data']['features']['groups'];
        // A group whose pages are still to come has only rows on the overview.
        $listed = array_filter($groups, static fn(array $group): bool => $group['pages'] !== []) |> array_values(...);
        /** @var array{resources: non-empty-list<MenuEntry>, footer: list<FooterLink>} $menu */
        $menu = $file->data;
        $entry = static fn(string $title, string $url): array => ['title' => $title, 'url' => $url, 'description' => null];

        return new self(
            [
                'Product' => [
                    ['title' => null, 'entries' => [$entry('All features', $overview['url'])]],
                    ...array_map(static fn(array $group): array => [
                        'title' => $group['title'],
                        'entries' => array_map(static fn(array $page): array => $entry($page['name'], $page['url']), $group['pages']),
                    ], $listed),
                ],
                'Resources' => [['title' => null, 'entries' => $menu['resources']]],
            ],
            $menu['footer'],
            $menu['resources'][0]['url'],
        );
    }

    /** @return array{install: string, panels: list<MarkedPanel>, footer: list<FooterLink>} the menu with the entries for the page at this URL marked */
    public function forPage(string $url): array
    {
        $mark = static fn(array $entry): array => [...$entry, 'current' => match (true) {
            // An entry that leads to a place on the homepage does not stand for the homepage.
            $url !== '/' && strtok($entry['url'], '#') === $url => 'page',
            in_array($entry['url'], self::SECTIONS, true) && str_starts_with($url, $entry['url']) => 'true',
            default => null,
        }];
        $panels = [];
        foreach ($this->panels as $title => $groups) {
            $groups = array_map(static fn(array $group): array => [...$group, 'entries' => array_map($mark, $group['entries'])], $groups);
            $marked = array_any(
                $groups,
                static fn(array $group): bool => array_any($group['entries'], static fn(array $entry): bool => $entry['current'] !== null),
            );
            $panels[] = ['title' => $title, 'current' => $marked, 'groups' => $groups];
        }

        return ['install' => $this->install, 'panels' => $panels, 'footer' => $this->footer];
    }
}
