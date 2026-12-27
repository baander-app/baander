<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

use RuntimeException;
use Baander\DevWebsite\WebsiteBuilder;
use Baander\DevWebsite\Metadata\SearchMetadata;
use Baander\DevWebsite\Assets\Screenshots;

/**
 * The site's feature pages. `ui/site/features/index.php` lists the pages in order under groups, each
 * with a picture and with rows for what has no page of its own, and each
 * `ui/site/features/<slug>.php` holds one page. Loading checks everything the
 * files and the pictures alone can show to be wrong and reports all of it at once, each problem
 * under the file that has it. What depends on the manual travels with each page as references,
 * which the builder checks once it has read the manual.
 *
 * `ui/site/features/captures.json` records every picture the capture scripts took: the scene, the
 * application commit, the date and the SHA-256 of each of its files. A page may show only a picture
 * whose files are the recorded ones, so a picture retaken in one theme only or edited by hand fails
 * the build.
 *
 * @phpstan-import-type PublicPage from WebsiteBuilder
 * @phpstan-import-type ManualBlockReference from WebsiteBuilder
 */
final class FeaturePages
{
    public const string DIRECTORY = 'ui/site/features';
    private const string INDEX = self::DIRECTORY . '/index.php';
    private const string OVERVIEW_URL = '/features/';
    /** What the menu and the pages call the overview, whose own title is the section's name. */
    public const string OVERVIEW_NAME = 'All features';
    private const string SECTION = 'Features';
    private const string STYLESHEET = 'features.css';
    private const string TEMPLATES = 'ui/site/templates/';
    /** Above a page's steps, unless they happen elsewhere and the page names them itself. */
    private const string GUIDE_HEADING = 'How it works in the app';
    private const string COMMAND_REFERENCE = '/docs/operator-guide/commands/';
    /** A line in the site's menu fits its column beside the picture in every font. */
    private const int MENU_LINE_LIMIT = 40;

    private const array MANUAL_LINK = ['label' => FeatureField::Text, 'href' => FeatureField::ManualUrl];
    private const array NOTE = ['title' => FeatureField::Text, 'text' => FeatureField::Html];
    private const array INDEX_SHAPE = [
        'description' => FeatureField::Description,
        'opening' => ['headline' => FeatureField::Html, 'lead' => [FeatureField::Html]],
        'groups' => [[
            'id' => FeatureField::Id,
            'title' => FeatureField::Text,
            'lead' => FeatureField::Html,
            'picture' => FeatureField::Figure,
            'pages' => [FeatureField::Id, 0],
            'more?' => [['name' => FeatureField::Text, 'text' => FeatureField::Html, 'planned?' => FeatureField::Flag, 'manual' => self::MANUAL_LINK]],
        ]],
        'outside?' => [FeatureField::Id],
    ];
    private const array PAGE_SHAPE = [
        'name' => FeatureField::Text,
        'summary' => FeatureField::Text,
        'menu?' => FeatureField::Text,
        'description' => FeatureField::Description,
        'headline' => FeatureField::Html,
        'lead' => [FeatureField::Html],
        'hero' => FeatureField::Figure,
        'tour' => [
            [
                'id' => FeatureField::Id,
                'heading' => FeatureField::Html,
                'text' => [FeatureField::Html],
                'figure?' => FeatureField::Figure,
                'layout?' => FeatureField::Layout,
            ],
            2,
            4,
        ],
        'guide' => ['heading?' => FeatureField::Text, 'needs' => FeatureField::Html, 'steps' => [self::NOTE]],
        'planned?' => [self::NOTE],
        'limits' => [FeatureField::Html],
        'manual?' => [self::MANUAL_LINK],
    ];

    /**
     * @return list<PublicPage> the overview, then each page in the index's order, then those outside its groups; none while the directory holds no data file
     */
    public static function load(string $root): array
    {
        $root = rtrim($root, '/');
        $paths = array_map(
            static fn(string $path): string => self::DIRECTORY . '/' . basename($path),
            glob($root . '/' . self::DIRECTORY . '/*.php') ?: [],
        );
        if ($paths === []) {
            return [];
        }
        $index = FeatureFile::read($root, self::INDEX, self::INDEX_SHAPE);
        $pages = [];
        foreach (array_diff($paths, [self::INDEX]) as $path) {
            $pages[$path] = FeatureFile::read($root, $path, self::PAGE_SHAPE);
        }
        $order = self::order($index);
        $outside = self::outside($index);
        $screenshots = Screenshots::load($root);
        self::checkOrder($index, $pages, [...$order, ...$outside]);
        self::checkGroups($index);
        self::checkTitles($pages);
        self::checkMenuLines($pages, $order, $outside);
        self::checkRepeats([$index, ...array_values($pages)], 'description', '');
        self::checkRepeats(array_values($pages), 'name', ', so both pages would have one title');
        self::checkPictures($screenshots, [$index, ...array_values($pages)]);
        $errors = [$index, ...array_values($pages)]
            |> (static fn(array $files): array => array_map(static fn(FeatureFile $file): array => $file->errors, $files))
            |> (static fn(array $errors): array => array_merge(...$errors))
            |> array_unique(...);
        if ($errors !== []) {
            throw new RuntimeException(implode("\n", $errors));
        }

        return self::descriptors($index, $pages, $order, $outside, $screenshots);
    }

    private static function path(string $slug): string
    {
        return self::DIRECTORY . '/' . $slug . '.php';
    }

    private static function url(string $slug): string
    {
        return self::OVERVIEW_URL . $slug . '/';
    }

    /** @return ?array{name: string, url: string} the page a feature page stands directly below */
    private static function above(string $slug): ?array
    {
        return self::url($slug) |> SiteMenu::parents(...) |> array_last(...);
    }

    /** @return list<string> the slugs the index lists, in its order across the groups */
    private static function order(FeatureFile $index): array
    {
        $slugs = [];
        foreach (is_array($index->data['groups'] ?? null) ? $index->data['groups'] : [] as $group) {
            foreach (is_array($group) && is_array($group['pages'] ?? null) ? $group['pages'] : [] as $slug) {
                if (is_string($slug)) {
                    $slugs[] = $slug;
                }
            }
        }

        return $slugs;
    }

    /** @return list<string> the slugs of the pages that belong to no group, in the index's order */
    private static function outside(FeatureFile $index): array
    {
        $outside = $index->data['outside'] ?? [];

        return array_values(array_filter(is_array($outside) ? $outside : [], is_string(...)));
    }

    /**
     * A group opens with a picture of the application, and a row leads to an explanation rather than
     * to the reference of a console command.
     */
    private static function checkGroups(FeatureFile $index): void
    {
        foreach (is_array($index->data['groups'] ?? null) ? $index->data['groups'] : [] as $position => $group) {
            if (isset($group['picture']['manual'])) {
                $index->fail(['groups', $position, 'picture'], 'must be a picture of the application');
            }
            foreach (is_array($group['more'] ?? null) ? $group['more'] : [] as $row => $entry) {
                $href = $entry['manual']['href'] ?? null;
                if (is_string($href) && str_starts_with($href, self::COMMAND_REFERENCE)) {
                    $index->fail(['groups', $position, 'more', $row, 'manual', 'href'], 'leads to a console command; link a page that explains the feature');
                }
            }
        }
    }

    /**
     * The index lists every data file once, and every slug it lists has a data file.
     *
     * @param array<string, FeatureFile> $pages
     * @param list<string> $order
     */
    private static function checkOrder(FeatureFile $index, array $pages, array $order): void
    {
        foreach (array_count_values($order) as $slug => $times) {
            if ($times > 1) {
                $index->fail([], 'lists "' . $slug . '" ' . $times . ' times');
            }
            if (!isset($pages[self::path((string) $slug)])) {
                $index->fail([], 'lists "' . $slug . '", which has no data file ' . self::path((string) $slug));
            }
        }
        $listed = array_map(self::path(...), $order);
        foreach ($pages as $path => $page) {
            if (!in_array($path, $listed, true)) {
                $page->fail([], 'not listed in ' . self::INDEX);
            }
        }
    }

    /**
     * A page of a group has a line in the site's menu; a page outside the groups has no entry there.
     *
     * @param array<string, FeatureFile> $pages
     * @param list<string> $order
     * @param list<string> $outside
     */
    private static function checkMenuLines(array $pages, array $order, array $outside): void
    {
        foreach ($pages as $path => $page) {
            $line = $page->data['menu'] ?? null;
            $slug = basename($path, '.php');
            $problem = match (true) {
                $line === null => $page->data !== [] && in_array($slug, $order, true) ? 'missing' : null,
                in_array($slug, $outside, true) => 'the menu has no entry for a page outside the groups',
                is_string($line) && mb_strlen($line) > self::MENU_LINE_LIMIT => 'has ' . mb_strlen($line) . ' characters; a line in the menu has at most ' . self::MENU_LINE_LIMIT,
                default => null,
            };
            if ($problem !== null) {
                $page->fail(['menu'], $problem);
            }
        }
    }

    /**
     * A page's title is its name, the section and the site's name, and must fit in full.
     *
     * @param array<string, FeatureFile> $pages
     */
    private static function checkTitles(array $pages): void
    {
        foreach ($pages as $path => $page) {
            $section = self::above(basename($path, '.php'))['name'] ?? null;
            $title = is_string($page->data['name'] ?? null) ? SearchMetadata::fullTitle($page->data['name'], $section) : '';
            if (mb_strlen($title) > SearchMetadata::TITLE_LIMIT) {
                $page->fail(['name'], 'makes the title "' . $title . '", which has ' . mb_strlen($title) . ' characters; a title has at most ' . SearchMetadata::TITLE_LIMIT);
            }
        }
    }

    /**
     * @param list<FeatureFile> $files
     * @param string $consequence what the repetition leads to, appended to the problem
     */
    private static function checkRepeats(array $files, string $key, string $consequence): void
    {
        $first = [];
        foreach ($files as $file) {
            $value = $file->data[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            if (isset($first[$value])) {
                $file->fail([$key], 'repeats the ' . $key . ' of ' . $first[$value] . $consequence);
            }
            $first[$value] ??= $file->path;
        }
    }

    /**
     * Every picture a page shows is one the capture scripts recorded, with the recorded files.
     *
     * @param list<FeatureFile> $files
     */
    private static function checkPictures(Screenshots $screenshots, array $files): void
    {
        foreach ($files as $file) {
            foreach ($file->pictures as $name => $at) {
                foreach ($screenshots->problems($name) as $problem) {
                    $file->fail($at, $problem);
                }
            }
        }
    }

    /**
     * @param array<string, FeatureFile> $pages
     * @param list<string> $order
     * @param list<string> $outside
     * @return list<PublicPage>
     */
    private static function descriptors(FeatureFile $index, array $pages, array $order, array $outside, Screenshots $screenshots): array
    {
        $listed = [...$order, ...$outside];
        $cards = array_combine($listed, array_map(static fn(string $slug): array => [
            'name' => $pages[self::path($slug)]->data['name'],
            'summary' => $pages[self::path($slug)]->data['summary'],
            'menu' => $pages[self::path($slug)]->data['menu'] ?? null,
            'url' => self::url($slug),
        ], $listed));
        $groups = [];
        foreach ($index->data['groups'] as $group) {
            $groups += array_fill_keys($group['pages'], ['id' => $group['id'], 'title' => $group['title']]);
        }
        $neighbour = static fn(?string $slug): ?array => $slug === null
            ? null
            : ['name' => $cards[$slug]['name'], 'url' => $cards[$slug]['url']];

        return [
            self::overview($index, $cards),
            ...array_map(static fn(string $slug, int $position): array => self::page($pages[self::path($slug)], $cards[$slug], [
                'group' => $groups[$slug],
                'previous' => $neighbour($order[$position - 1] ?? null),
                'next' => $neighbour($order[$position + 1] ?? null),
                'overview' => ['name' => self::OVERVIEW_NAME, 'url' => self::OVERVIEW_URL],
            ], $screenshots), $order, array_keys($order)),
            ...array_map(static fn(string $slug): array => self::page($pages[self::path($slug)], $cards[$slug], [
                'group' => null,
                'previous' => null,
                'next' => null,
                'overview' => self::above($slug),
            ], $screenshots), $outside),
        ];
    }

    /**
     * @param array<string, array{name: string, summary: string, menu: ?string, url: string}> $cards each page's name, summary, line in the menu and URL, by slug
     * @return PublicPage
     */
    private static function overview(FeatureFile $index, array $cards): array
    {
        return [
            'template' => 'features',
            'url' => self::OVERVIEW_URL,
            'title' => self::SECTION,
            'description' => $index->data['description'],
            'stylesheet' => self::STYLESHEET,
            'sources' => [self::DIRECTORY, self::TEMPLATES . 'features.php'],
            'references' => self::references($index, 'features'),
            'data' => ['features' => [
                ...$index->data,
                'groups' => array_map(static fn(array $group): array => [
                    ...$group,
                    'pages' => array_map(static fn(string $slug): array => $cards[$slug], $group['pages']),
                    'more' => array_map(static fn(array $row): array => ['planned' => false, ...$row], $group['more'] ?? []),
                ], $index->data['groups']),
            ]],
        ];
    }

    /**
     * @param array{name: string, summary: string, menu: ?string, url: string} $card
     * @param array<string, mixed> $navigation the page's group, its neighbours in the index's order and the overview; a page outside the groups has neither group nor neighbours
     * @return PublicPage
     */
    private static function page(FeatureFile $page, array $card, array $navigation, Screenshots $screenshots): array
    {
        return [
            'template' => 'feature',
            'url' => $card['url'],
            'title' => $card['name'],
            'description' => $page->data['description'],
            'stylesheet' => self::STYLESHEET,
            'trail' => SiteMenu::parents($card['url']),
            'sources' => self::sources($page, $screenshots),
            'references' => self::references($page, 'feature'),
            'data' => ['feature' => self::feature($page), ...$navigation],
        ];
    }

    /**
     * The page as its template renders it, with every optional part present.
     *
     * @return array<string, mixed>
     */
    private static function feature(FeatureFile $page): array
    {
        return [
            ...$page->data,
            'tour' => array_map(static fn(array $section): array => ['layout' => 'side', 'figure' => null, ...$section], $page->data['tour']),
            'guide' => ['heading' => self::GUIDE_HEADING, ...$page->data['guide']],
            'planned' => $page->data['planned'] ?? [],
            'manual' => $page->data['manual'] ?? [],
        ];
    }

    /**
     * The files whose newest commit dates a page: its data file, the feature templates, its
     * pictures and the manual pages it borrows blocks from.
     *
     * @return list<string>
     */
    private static function sources(FeatureFile $page, Screenshots $screenshots): array
    {
        $pictures = array_map($screenshots->paths(...), array_keys($page->pictures));
        $manual = array_map(static fn(array $block): string => 'docs-book/' . $block['manual'], $page->blocks);

        return [
            $page->path,
            self::TEMPLATES . 'feature.php',
            self::TEMPLATES . 'features.php',
            self::TEMPLATES . 'feature-figure.php',
            ...array_merge(...$pictures),
            ...array_unique($manual),
        ];
    }

    /**
     * @param string $key the name the template data keeps the file's data under
     * @return array{file: string, links: list<string>, blocks: list<ManualBlockReference>}
     */
    private static function references(FeatureFile $file, string $key): array
    {
        return [
            'file' => $file->path,
            'links' => array_values(array_unique($file->links)),
            'blocks' => array_map(static fn(array $block): array => [...$block, 'into' => [$key, ...$block['into']]], $file->blocks),
        ];
    }
}
