<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests;

use Baander\DevWebsite\Content\FeaturePages;
use Baander\DevWebsite\Content\SiteMenu;
use Baander\DevWebsite\WebsiteBuilder;
use PHPUnit\Framework\TestCase;

final class SiteMenuTest extends TestCase
{
    /** A features overview as the feature pages describe it: one audience group with two pages. */
    private const array OVERVIEW = [
        'template' => 'features',
        'url' => '/features/',
        'title' => 'Features',
        'description' => 'A tour of the features.',
        'data' => ['features' => ['groups' => [[
            'id' => 'listeners',
            'title' => 'For listening',
            'lead' => 'Play your music.',
            'pages' => [
                ['name' => 'Music library', 'summary' => 'Browse the collection.', 'url' => '/features/library/'],
                ['name' => 'Player', 'summary' => 'Play songs from a queue.', 'url' => '/features/player/'],
            ],
        ], [
            'id' => 'together',
            'title' => 'Together',
            'lead' => 'Share it.',
            'pages' => [],
        ]]]],
    ];
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-site-menu-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/ui/site/scripts', 0700, true);
        copy(__DIR__ . '/Fixtures/font-metrics.json', $this->root . '/ui/site/scripts/font-metrics.json');
        mkdir($this->root . '/ui/site/templates', 0700, true);
        mkdir($this->root . '/docs-book/part-1-operator-guide', 0700, true);
        mkdir($this->root . '/docs-book/part-2-developer-guide', 0700, true);
        file_put_contents($this->root . '/docs-book/part-1-operator-guide/README.md', '# Operator');
        file_put_contents($this->root . '/docs-book/part-2-developer-guide/README.md', '# Developer');
        $this->menuFile(<<<'PHP'
            'resources' => [
                ['title' => 'Install', 'url' => '/docs/operator-guide/installation/#turnkey', 'description' => 'Start a server.'],
                ['title' => 'Operator manual', 'url' => '/docs/operator-guide/', 'description' => 'Run a server.'],
                ['title' => 'Developer guide', 'url' => '/docs/developer-guide/', 'description' => 'Change the code.'],
            ],
            'footer' => [['title' => 'Source', 'url' => 'https://github.com/baander-app/baander']],
            PHP);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testProductListsTheFeaturePagesByNameAndResourcesOpensWithTheInstallation(): void
    {
        $root = dirname(__DIR__, 3);
        $menu = SiteMenu::load($root, FeaturePages::load($root))->forPage('/');
        [$product, $resources] = $menu['panels'];

        self::assertSame(['Product', 'Resources'], [$product['title'], $resources['title']]);
        self::assertSame(['title' => 'All features', 'url' => '/features/', 'description' => null, 'current' => null], $product['groups'][0]['entries'][0]);
        self::assertContains('/features/library/', array_column($product['groups'][1]['entries'], 'url'));
        self::assertNotContains('/features/developers/', array_column(self::entries($product), 'url'));
        self::assertSame([null], array_values(array_unique(array_column(self::entries($product), 'description'))));

        self::assertSame(
            ['Install', 'What you need', 'Move from another server', 'Invited to a server', 'Operator manual', 'Developer guide', 'Audio Core'],
            array_column(self::entries($resources), 'title'),
        );
        self::assertStringEndsWith('/getting-started/installation/#one-command-install', $menu['install']);
        foreach (self::entries($resources) as $entry) {
            self::assertNotSame('', trim((string) $entry['description']), $entry['title'] . ' has no description');
        }
        self::assertSame(
            ['Install', 'Requirements', 'Manual', 'Features', 'Source', 'Report a problem', 'Apache-2.0 license'],
            array_column($menu['footer'], 'title'),
        );
    }

    public function testThePageItselfIsTheCurrentEntryAndItsSectionAndPanelAreMarked(): void
    {
        $menu = SiteMenu::load($this->root, [self::OVERVIEW]);
        $panels = static fn(string $url): array => $menu->forPage($url)['panels'];

        [$product, $resources] = $panels('/docs/developer-guide/testing/');
        self::assertFalse($product['current']);
        self::assertTrue($resources['current']);
        self::assertSame(['Install' => null, 'Operator manual' => null, 'Developer guide' => 'true'], self::marks($resources));

        [$product, $resources] = $panels('/features/player/');
        self::assertTrue($product['current']);
        self::assertFalse($resources['current']);
        self::assertSame(['All features' => 'true', 'Music library' => null, 'Player' => 'page'], self::marks($product));

        self::assertSame(['All features' => 'page', 'Music library' => null, 'Player' => null], self::marks($panels('/features/')[0]));
        $onHomepage = $panels('/');
        self::assertFalse(array_any($onHomepage, static fn(array $panel): bool => $panel['current']));
    }

    public function testAnEntryThatLeadsToAPlaceOnAPageIsTheCurrentOneOnThatPage(): void
    {
        [, $resources] = SiteMenu::load($this->root, [self::OVERVIEW])->forPage('/docs/operator-guide/installation/')['panels'];
        self::assertSame(['Install' => 'page', 'Operator manual' => 'true', 'Developer guide' => null], self::marks($resources));
    }

    public function testAGroupWithoutPagesStaysOutOfTheMenu(): void
    {
        [$product] = SiteMenu::load($this->root, [self::OVERVIEW])->forPage('/')['panels'];
        self::assertSame([null, 'For listening'], array_column($product['groups'], 'title'));
    }

    public function testAMenuFileWithoutADescriptionFailsTheBuildNamingTheEntry(): void
    {
        $this->menuFile(<<<'PHP'
            'resources' => [
                ['title' => 'Install', 'url' => '/docs/operator-guide/installation/'],
                ['title' => 'Operator manual', 'url' => '/docs/operator-guide/', 'description' => ''],
            ],
            'footer' => [['title' => 'Source', 'url' => 'https://github.com/baander-app/baander']],
            PHP);

        $this->expectExceptionMessage(
            "ui/site/menu.php: resources[0].description: missing\nui/site/menu.php: resources[1].description: must be a non-empty string",
        );
        SiteMenu::load($this->root, [self::OVERVIEW]);
    }

    public function testEveryTemplateReceivesTheMenuMarkedForItsOwnPage(): void
    {
        foreach (['page', 'home', '404', 'feature'] as $template) {
            file_put_contents(
                $this->root . '/ui/site/templates/' . $template . '.php',
                '<?php echo json_encode(array_map(static fn(array $panel): bool => $panel["current"], $site["menu"]["panels"]), JSON_THROW_ON_ERROR);',
            );
        }
        new WebsiteBuilder($this->root, 'https://github.com/baander-app/baander/tree/abc123', SiteMenu::load($this->root, [self::OVERVIEW]))
            ->build(publicPages: [[
                'template' => 'feature', 'url' => '/features/player/', 'title' => 'Player',
                'description' => 'Play songs from a queue.', 'data' => [],
            ]]);

        self::assertSame('[false,true]', file_get_contents($this->root . '/var/website/docs/developer-guide/index.html'));
        self::assertSame('[true,false]', file_get_contents($this->root . '/var/website/features/player/index.html'));
        self::assertSame('[false,false]', file_get_contents($this->root . '/var/website/index.html'));
        self::assertSame('[false,false]', file_get_contents($this->root . '/var/website/404.html'));
    }

    private function menuFile(string $body): void
    {
        file_put_contents($this->root . '/ui/site/menu.php', "<?php\n\nreturn [\n" . $body . "\n];\n");
    }

    /**
     * @param array{groups: list<array{entries: list<array{title: string, url: string, description: ?string, current: ?string}>}>} $panel
     * @return list<array{title: string, url: string, description: ?string, current: ?string}>
     */
    private static function entries(array $panel): array
    {
        return array_merge(...array_column($panel['groups'], 'entries'));
    }

    /**
     * @param array{groups: list<array{entries: list<array{title: string, url: string, description: ?string, current: ?string}>}>} $panel
     * @return array<string, ?string> each entry's current-page mark by its title
     */
    private static function marks(array $panel): array
    {
        $entries = self::entries($panel);

        return array_combine(array_column($entries, 'title'), array_column($entries, 'current'));
    }
}
