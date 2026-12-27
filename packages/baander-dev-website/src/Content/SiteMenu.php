<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

use RuntimeException;
use Baander\DevWebsite\Assets\Screenshots;
use Baander\DevWebsite\WebsiteBuilder;

/**
 * The site's top menu and its footer. The panel Features holds the feature pages under the groups of
 * the features overview, each with the line its data file gives it, after the overview itself. The
 * panel Get started and the footer are groups of `ui/site/menu.php`, which also names the picture
 * beside the features.
 *
 * The menu marks the page it is shown on: the entry for that page is the current page, an entry for
 * a section above it is marked as its section, and a panel holding a marked entry is marked too. On
 * a phone the groups are folds, and the one with the current page is open; when no fold has it, the
 * one with its section is.
 *
 * @phpstan-import-type PublicPage from WebsiteBuilder
 * @phpstan-type MenuEntry array{title: string, url: string, description: string, phone?: string}
 * @phpstan-type MenuGroup array{id: string, title: string, url?: string, entries: list<MenuEntry>}
 * @phpstan-type MenuPanel array{id: string, title: string, overview: ?MenuEntry, groups: list<MenuGroup>}
 * @phpstan-type MarkedEntry array{title: string, url: string, description: string, phone: ?string, current: ?string}
 * @phpstan-type MarkedGroup array{id: string, title: string, url: ?string, open: bool, entries: list<MarkedEntry>}
 * @phpstan-type MarkedPanel array{id: string, title: string, current: bool, overview: ?MarkedEntry, groups: list<MarkedGroup>}
 * @phpstan-type MenuPicture array{name: string, alt: string}
 * @phpstan-type FooterGroup array{id: string, title: string, links: list<array{title: string, url: string}>}
 */
final readonly class SiteMenu
{
    public const string PATH = 'ui/site/menu.php';
    private const string DEVELOPER_GUIDE = '/docs/developer-guide/';
    private const string DESIGN_SYSTEM = '/design-system/';
    /** Entries the phone menu shows elsewhere than in their fold: as the header's button, and open to view. */
    private const array PHONE_PLACES = ['button', 'apart'];
    private const array SHAPE = [
        'picture' => ['name' => FeatureField::Id, 'alt' => FeatureField::Text],
        'features' => FeatureField::Text,
        'started' => [[
            'id' => FeatureField::Id,
            'title' => FeatureField::Text,
            'entries' => [[
                'title' => FeatureField::Text,
                'url' => FeatureField::Text,
                'description' => FeatureField::Text,
                'phone?' => FeatureField::Id,
            ]],
        ]],
        'footer' => [[
            'id' => FeatureField::Id,
            'title' => FeatureField::Text,
            'links' => [['title' => FeatureField::Text, 'url' => FeatureField::Text]],
        ]],
    ];
    /** Pages that head a section, by address, with the name a breadcrumb gives them. Every page below the address belongs to it. */
    private const array SECTIONS = [
        '/features/' => 'Features',
        '/docs/operator-guide/' => 'Operator manual',
        self::DEVELOPER_GUIDE => 'Developer guide',
        self::DESIGN_SYSTEM => 'Design system',
    ];
    /** Pages whose address does not name the section they belong to. */
    private const array ADOPTED = [
        self::DESIGN_SYSTEM => self::DEVELOPER_GUIDE,
        '/typography/' => self::DESIGN_SYSTEM,
        '/concepts/' => self::DEVELOPER_GUIDE,
        '/deploy/' => self::DEVELOPER_GUIDE,
        '/strategy/' => self::DEVELOPER_GUIDE,
        '/licensing/' => self::DEVELOPER_GUIDE,
        '/features/developers/' => self::DEVELOPER_GUIDE,
    ];

    /**
     * @param list<MenuPanel> $panels
     * @param list<FooterGroup> $footer
     * @param MenuPicture $picture
     * @param string $install the address of the header's button
     * @param MenuEntry $apart the entry that stands open to view in the phone menu
     */
    private function __construct(
        private array $panels,
        private array $footer,
        private array $picture,
        private string $install,
        private array $apart,
    ) {}

    /** @param list<PublicPage> $featurePages the features overview and its pages, as FeaturePages loads them */
    public static function load(string $root, array $featurePages): self
    {
        $root = rtrim($root, '/');
        $file = FeatureFile::read($root, self::PATH, self::SHAPE);
        self::fail($file->errors);
        $overview = array_find($featurePages, static fn(array $page): bool => $page['template'] === 'features')
            ?? throw new RuntimeException(self::PATH . ': the menu lists the feature pages, but there is no features overview');
        /** @var list<array{id: string, title: string, pages: list<array{name: string, menu: string, url: string}>}> $groups */
        $groups = $overview['data']['features']['groups'];
        // A group whose pages are still to come has only rows on the overview.
        $listed = array_filter($groups, static fn(array $group): bool => $group['pages'] !== []) |> array_values(...);
        /** @var array{picture: MenuPicture, features: string, started: non-empty-list<MenuGroup>, footer: list<FooterGroup>} $menu */
        $menu = $file->data;
        $panels = [
            [
                'id' => 'features',
                'title' => self::SECTIONS['/features/'],
                'overview' => ['title' => FeaturePages::OVERVIEW_NAME, 'url' => $overview['url'], 'description' => $menu['features']],
                'groups' => array_map(static fn(array $group): array => [
                    'id' => $group['id'],
                    'title' => $group['title'],
                    'url' => $overview['url'] . '#' . $group['id'],
                    'entries' => array_map(
                        static fn(array $page): array => ['title' => $page['name'], 'url' => $page['url'], 'description' => $page['menu']],
                        $group['pages'],
                    ),
                ], $listed),
            ],
            ['id' => 'get-started', 'title' => 'Get started', 'overview' => null, 'groups' => $menu['started']],
        ];
        $entries = self::entries($panels);
        self::fail([
            ...Screenshots::load($root)->problems($menu['picture']['name']),
            ...self::phoneProblems($entries),
            ...self::nameProblems([...$entries, ...array_merge(...array_column($menu['footer'], 'links'))]),
        ], self::PATH . ': ');
        $placed = array_column($entries, null, 'phone');

        return new self($panels, $menu['footer'], $menu['picture'], $placed['button']['url'], $placed['apart']);
    }

    /** @return array{install: string, apart: MarkedEntry, picture: MenuPicture, panels: list<MarkedPanel>, footer: list<FooterGroup>} the menu with the entries for the page at this URL marked */
    public function forPage(string $url): array
    {
        $above = array_column(self::parents($url), 'url');
        $mark = static fn(array $entry): array => [...$entry, 'phone' => $entry['phone'] ?? null, 'current' => match (true) {
            // An entry that leads to a place on the homepage does not stand for the homepage.
            $url !== '/' && strtok($entry['url'], '#') === $url => 'page',
            in_array($entry['url'], $above, true) => 'true',
            // A page above whole sections, as the one that offers both manuals is, belongs to each of them.
            $url !== '/' && isset(self::SECTIONS[$entry['url']]) && str_starts_with($entry['url'], $url) => 'true',
            default => null,
        }];
        $holds = static fn(array $entries, string $current): bool => array_any(
            $entries,
            static fn(array $entry): bool => $entry['current'] === $current && $entry['phone'] === null,
        );
        $all = array_map($mark, self::entries($this->panels));
        $sought = $holds($all, 'page') ? 'page' : 'true';
        $panels = array_map(static function (array $panel) use ($mark, $holds, $sought): array {
            $overview = $panel['overview'] === null ? null : $mark($panel['overview']);
            $groups = array_map(static function (array $group) use ($mark, $holds, $sought): array {
                $entries = array_map($mark, $group['entries']);

                return ['url' => null, ...$group, 'entries' => $entries, 'open' => $holds($entries, $sought)];
            }, $panel['groups']);
            $marked = [$overview, ...array_merge(...array_column($groups, 'entries'))];

            return [
                ...$panel,
                'overview' => $overview,
                'groups' => $groups,
                'current' => array_any($marked, static fn(?array $entry): bool => ($entry['current'] ?? null) !== null),
            ];
        }, $this->panels);

        return [
            'install' => $this->install,
            'apart' => $mark($this->apart),
            'picture' => $this->picture,
            'panels' => $panels,
            'footer' => $this->footer,
        ];
    }

    /**
     * @param list<MenuPanel> $panels
     * @return list<MenuEntry> every entry of the menu
     */
    private static function entries(array $panels): array
    {
        return array_merge(...array_map(static fn(array $panel): array => [
            ...array_filter([$panel['overview']]),
            ...array_merge(...array_column($panel['groups'], 'entries')),
        ], $panels));
    }

    /**
     * @param list<MenuEntry> $entries
     * @return list<string>
     */
    private static function phoneProblems(array $entries): array
    {
        $places = array_column($entries, 'phone');
        $unknown = array_diff($places, self::PHONE_PLACES);
        $wrong = array_filter(self::PHONE_PLACES, static fn(string $place): bool => count(array_keys($places, $place, true)) !== 1);

        return [
            ...array_map(static fn(string $place): string => 'the phone menu has no place "' . $place . '"', array_values($unknown)),
            ...array_map(static fn(string $place): string => 'the phone menu needs one entry in the place "' . $place . '"', array_values($wrong)),
        ];
    }

    /**
     * A visitor who follows an address under one name must meet it under the same name elsewhere.
     *
     * @param list<array{title: string, url: string}> $links
     * @return list<string>
     */
    private static function nameProblems(array $links): array
    {
        $names = [];
        foreach ($links as ['title' => $title, 'url' => $url]) {
            $names[$url][$title] = '"' . $title . '"';
        }

        return array_filter($names, static fn(array $titles): bool => count($titles) > 1)
            |> (static fn(array $several): array => array_map(
                static fn(string $url, array $titles): string => $url . ' is called ' . implode(' and ', $titles),
                array_keys($several),
                $several,
            ));
    }

    /** @param list<string> $problems */
    private static function fail(array $problems, string $before = ''): void
    {
        if ($problems !== []) {
            throw new RuntimeException(implode("\n", array_map(static fn(string $problem): string => $before . $problem, $problems)));
        }
    }

    /**
     * The pages above a page, below the homepage and outermost first: the trail of its breadcrumb. A
     * page of the manual gets its guide alone, because the chapters are the manual's own.
     *
     * @return list<array{name: string, url: string}>
     */
    public static function parents(string $url): array
    {
        $above = self::ADOPTED[$url]
            ?? array_find(array_keys(self::SECTIONS), static fn(string $section): bool => $section !== $url && str_starts_with($url, $section));

        return $above === null ? [] : [...self::parents($above), ['name' => self::SECTIONS[$above], 'url' => $above]];
    }
}
