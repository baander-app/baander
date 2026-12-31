<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests;

use Baander\DevWebsite\Content\FeaturePages;
use Baander\DevWebsite\Content\SiteMenu;
use Baander\DevWebsite\Tests\Fixtures\RecordedPictures;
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
                ['name' => 'Music library', 'summary' => 'Browse the collection.', 'menu' => 'Every album', 'url' => '/features/library/'],
                ['name' => 'Player', 'summary' => 'Play songs from a queue.', 'menu' => 'Every song', 'url' => '/features/player/'],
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
        $pictures = new RecordedPictures($this->root);
        $pictures->picture('albums');
        $pictures->record(['albums' => RecordedPictures::files('albums')]);
        $this->menuFile();
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testFeaturesHoldsTheFeaturePagesWithTheirLinesAndGetStartedTwoGroupsThatOpenWithTheInstallation(): void
    {
        $root = dirname(__DIR__, 3);
        $menu = SiteMenu::load($root, FeaturePages::load($root))->forPage('/');
        [$features, $started] = $menu['panels'];

        self::assertSame(['Features', 'Get started'], [$features['title'], $started['title']]);
        self::assertSame(['All features', '/features/', null], [$features['overview']['title'] ?? null, $features['overview']['url'] ?? null, $features['overview']['current'] ?? null]);
        self::assertSame(['Listening', 'Watching and reading', 'Together', 'On your devices', 'Running it'], array_column($features['groups'], 'title'));
        self::assertSame('/features/#listening', $features['groups'][0]['url']);
        self::assertSame('/features/library/', $features['groups'][0]['entries'][0]['url']);
        self::assertNotContains('/features/developers/', array_column(self::entries($features), 'url'));

        $groups = array_column($started['groups'], 'entries', 'title');
        self::assertSame(
            [
                'Set up' => ['Install', 'What you need', 'Try it beside your server', 'Connect a phone or TV', 'Invited to a server'],
                'Manuals and code' => ['Operator manual', 'Developer guide', 'Contribute', 'Audio Core', 'Source code'],
            ],
            array_map(static fn(array $entries): array => array_column($entries, 'title'), $groups),
        );
        foreach ([...self::entries($features), ...self::entries($started)] as $entry) {
            self::assertNotSame('', trim($entry['description']), $entry['title'] . ' has no line');
        }
        self::assertStringEndsWith('/getting-started/installation/#one-command-install', $menu['install']);
        self::assertSame('Invited to a server', $menu['apart']['title']);
        self::assertSame(['Set up', 'Features and manuals', 'Project'], array_column($menu['footer'], 'title'));
    }

    public function testThePageItselfIsTheCurrentEntryAndItsSectionAndPanelAreMarked(): void
    {
        $panels = fn(string $url): array => $this->menu()->forPage($url)['panels'];

        [$features, $started] = $panels('/docs/developer-guide/testing/');
        self::assertFalse($features['current']);
        self::assertTrue($started['current']);
        self::assertSame(['Install' => null, 'Invited' => null, 'Operator manual' => null, 'Developer guide' => 'true', 'Audio Core' => null], self::marks($started));

        [$features, $started] = $panels('/features/player/');
        self::assertTrue($features['current']);
        self::assertFalse($started['current']);
        self::assertSame(['All features' => 'true', 'Music library' => null, 'Player' => 'page'], self::marks($features));

        [$features] = $panels('/features/');
        self::assertSame(['All features' => 'page', 'Music library' => null, 'Player' => null], self::marks($features));
        $onHomepage = $panels('/');
        self::assertSame([false, false], array_column($onHomepage, 'current'));
    }

    public function testAnEntryThatLeadsToAPlaceOnAPageIsTheCurrentOneOnThatPage(): void
    {
        [, $started] = $this->menu()->forPage('/docs/operator-guide/installation/')['panels'];
        self::assertSame(['Install' => 'page', 'Invited' => null, 'Operator manual' => 'true', 'Developer guide' => null, 'Audio Core' => null], self::marks($started));
    }

    public function testAPageThatStandsUnderAManualMarksThatManualAndThePageOfBothMarksBoth(): void
    {
        foreach (['/design-system/', '/design-system/color/', '/typography/', '/concepts/', '/deploy/', '/strategy/', '/licensing/', '/features/developers/'] as $url) {
            [$features, $started] = $this->menu()->forPage($url)['panels'];
            self::assertFalse($features['current'], $url);
            self::assertSame(['Developer guide' => 'true'], array_filter(self::marks($started)), $url);
        }
        [, $started] = $this->menu()->forPage('/docs/')['panels'];
        self::assertSame(['Operator manual' => 'true', 'Developer guide' => 'true'], array_filter(self::marks($started)));
    }

    public function testTheParentsOfAPageAreTheTrailOfItsBreadcrumbWithoutTheHomepage(): void
    {
        $names = static fn(string $url): array => array_column(SiteMenu::parents($url), 'name');
        self::assertSame([['name' => 'Features', 'url' => '/features/']], SiteMenu::parents('/features/player/'));
        self::assertSame(['Developer guide'], $names('/features/developers/'));
        self::assertSame(['Developer guide', 'Design system'], $names('/design-system/color/'));
        self::assertSame(['Developer guide', 'Design system'], $names('/typography/'));
        self::assertSame(['Developer guide'], $names('/licensing/'));
        self::assertSame(['Operator manual'], $names('/docs/operator-guide/media/subsonic-api/'));
        foreach (['/', '/404.html', '/features/', '/bac/', '/docs/', '/docs/operator-guide/', '/docs/developer-guide/'] as $url) {
            self::assertSame([], $names($url), $url);
        }
    }

    public function testOnAPhoneTheFoldWithThePageIsOpenElseTheOneWithItsSection(): void
    {
        $open = function (string $url): array {
            $groups = array_merge(...array_column($this->menu()->forPage($url)['panels'], 'groups'));

            return array_filter($groups, static fn(array $group): bool => $group['open']) |> (static fn(array $open): array => array_column($open, 'title'));
        };
        self::assertSame([], $open('/'));
        self::assertSame(['For listening'], $open('/features/player/'));
        self::assertSame([], $open('/features/'));
        self::assertSame(['Read'], $open('/docs/developer-guide/testing/'));
        // The header's button stands for the installation on a phone, so its fold holds no mark.
        self::assertSame(['Read'], $open('/docs/operator-guide/installation/'));
    }

    public function testAGroupWithoutPagesStaysOutOfTheMenu(): void
    {
        [$features] = $this->menu()->forPage('/')['panels'];
        self::assertSame(['For listening'], array_column($features['groups'], 'title'));
    }

    public function testAMenuFileWithoutALineFailsTheBuildNamingTheEntry(): void
    {
        $file = self::file();
        unset($file['started'][0]['entries'][0]['description']);
        $file['started'][0]['entries'][1]['description'] = '';
        $this->menuFile($file);
        self::assertSame(
            "ui/site/menu.php: started[0].entries[0].description: missing\nui/site/menu.php: started[0].entries[1].description: must be a non-empty string",
            $this->failure(),
        );
    }

    public function testAPictureWithoutARecordAPhonePlaceTakenTwiceAndASecondNameForAnAddressFailTheBuild(): void
    {
        $file = self::file();
        $file['picture']['name'] = 'films';
        $file['started'][0]['entries'][1]['phone'] = 'button';
        $file['footer'][0]['links'][] = ['title' => 'Manual', 'url' => '/docs/operator-guide/'];
        $this->menuFile($file);
        self::assertSame(implode("\n", [
            'ui/site/menu.php: picture "films" has no record in ui/site/features/captures.json',
            'ui/site/menu.php: the phone menu needs one entry in the place "button"',
            'ui/site/menu.php: the phone menu needs one entry in the place "apart"',
            'ui/site/menu.php: /docs/operator-guide/ is called "Operator manual" and "Manual"',
        ]), $this->failure());

        $file = self::file();
        $file['started'][1]['entries'][0]['phone'] = 'top';
        $this->menuFile($file);
        self::assertSame('ui/site/menu.php: the phone menu has no place "top"', $this->failure());
    }

    public function testEveryTemplateReceivesTheMenuMarkedForItsOwnPage(): void
    {
        foreach (['page', 'home', '404', 'feature'] as $template) {
            file_put_contents(
                $this->root . '/ui/site/templates/' . $template . '.php',
                '<?php echo json_encode(array_map(static fn(array $panel): bool => $panel["current"], $site["menu"]["panels"]), JSON_THROW_ON_ERROR);',
            );
        }
        new WebsiteBuilder($this->root, 'https://github.com/baander-app/baander/tree/abc123', $this->menu())
            ->build(publicPages: [[
                'template' => 'feature', 'url' => '/features/player/', 'title' => 'Player',
                'description' => 'Play songs from a queue.', 'data' => [],
            ]]);

        self::assertSame('[false,true]', file_get_contents($this->root . '/var/website/docs/developer-guide/index.html'));
        self::assertSame('[true,false]', file_get_contents($this->root . '/var/website/features/player/index.html'));
        self::assertSame('[false,false]', file_get_contents($this->root . '/var/website/index.html'));
        self::assertSame('[false,false]', file_get_contents($this->root . '/var/website/404.html'));
    }

    private function menu(): SiteMenu
    {
        return SiteMenu::load($this->root, [self::OVERVIEW]);
    }

    private function failure(): string
    {
        try {
            $this->menu();
        } catch (\RuntimeException $error) {
            return $error->getMessage();
        }
        self::fail('An invalid menu file must fail.');
    }

    /** @param ?array<string, mixed> $file what the menu file returns; without it, a valid menu */
    private function menuFile(?array $file = null): void
    {
        file_put_contents($this->root . '/ui/site/menu.php', '<?php return ' . var_export($file ?? self::file(), true) . ';');
    }

    /** @return array<string, mixed> */
    private static function file(): array
    {
        return [
            'picture' => ['name' => 'albums', 'alt' => 'A grid of albums.'],
            'features' => 'Also radio',
            'started' => [
                ['id' => 'set-up', 'title' => 'Set up', 'entries' => [
                    ['title' => 'Install', 'url' => '/docs/operator-guide/installation/#turnkey', 'description' => 'Start a server', 'phone' => 'button'],
                    ['title' => 'Invited', 'url' => '/#invited', 'description' => 'Join a server', 'phone' => 'apart'],
                ]],
                ['id' => 'read', 'title' => 'Read', 'entries' => [
                    ['title' => 'Operator manual', 'url' => '/docs/operator-guide/', 'description' => 'Run a server'],
                    ['title' => 'Developer guide', 'url' => '/docs/developer-guide/', 'description' => 'Change the code'],
                    ['title' => 'Audio Core', 'url' => '/bac/', 'description' => 'Two codecs'],
                ]],
            ],
            'footer' => [['id' => 'project', 'title' => 'Project', 'links' => [
                ['title' => 'Source code', 'url' => 'https://github.com/baander-app/baander'],
            ]]],
        ];
    }

    /**
     * @param array{overview: ?array{title: string, url: string, description: string, current: ?string}, groups: list<array{entries: list<array{title: string, url: string, description: string, current: ?string}>}>} $panel
     * @return list<array{title: string, url: string, description: string, current: ?string}>
     */
    private static function entries(array $panel): array
    {
        return [...array_filter([$panel['overview']]), ...array_merge(...array_column($panel['groups'], 'entries'))];
    }

    /**
     * @param array{overview: ?array{title: string, url: string, description: string, current: ?string}, groups: list<array{entries: list<array{title: string, url: string, description: string, current: ?string}>}>} $panel
     * @return array<string, ?string> each entry's current-page mark by its title
     */
    private static function marks(array $panel): array
    {
        return array_column(self::entries($panel), 'current', 'title');
    }
}
