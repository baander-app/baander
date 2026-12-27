<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests;

use Baander\DevWebsite\Content\FeatureField;
use Baander\DevWebsite\Content\FeatureFile;
use Baander\DevWebsite\Content\SearchAnswers;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SearchAnswersTest extends TestCase
{
    private const string PAGE = '<!doctype html><html lang="en"><body><article data-pagefind-body data-pagefind-filter="part:operator">'
        . '<span data-pagefind-meta="label">Operator manual</span><h1 id="installation">Installation</h1><h2 id="one-command">One command</h2></article></body></html>';
    private const string HOME = '<!doctype html><html lang="en"><body><main data-pagefind-body data-pagefind-meta="label:Bånder" data-pagefind-filter="part:home"><h2 id="invited">Invited?</h2></main></body></html>';
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-search-answers-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/ui/site', 0700, true);
        mkdir($this->root . '/staging/assets/site', 0700, true);
        mkdir($this->root . '/staging/docs/installation', 0700, true);
        file_put_contents($this->root . '/staging/index.html', self::HOME);
        file_put_contents($this->root . '/staging/docs/installation/index.html', self::PAGE);
        file_put_contents($this->root . '/staging/404.html', '<!doctype html><html lang="en"><body><p>Nothing here.</p></body></html>');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testEachAnswerIsPublishedWithThePartAndTheLabelOfItsPage(): void
    {
        $this->answers([
            ['words' => ['install'], 'title' => 'Install Bånder', 'url' => '/docs/installation/#one-command', 'text' => 'One command starts it.'],
            ['words' => ['invited'], 'title' => 'Invited to a server', 'url' => '/#invited', 'text' => 'Open the link.'],
        ])->publish($this->root . '/staging');

        self::assertSame([
            ['words' => ['install'], 'title' => 'Install Bånder', 'url' => '/docs/installation/#one-command', 'text' => 'One command starts it.', 'part' => 'operator', 'label' => 'Operator manual'],
            ['words' => ['invited'], 'title' => 'Invited to a server', 'url' => '/#invited', 'text' => 'Open the link.', 'part' => 'home', 'label' => 'Bånder'],
        ], json_decode((string) file_get_contents($this->root . '/staging' . SearchAnswers::PUBLISHED), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testEveryAddressThatLeadsNowhereIsReportedAtOnce(): void
    {
        $answers = $this->answers([
            ['words' => ['update'], 'title' => 'Update', 'url' => '/docs/upgrading/', 'text' => 'A page that does not exist.'],
            ['words' => ['port'], 'title' => 'Port', 'url' => '/docs/installation/#port', 'text' => 'A place that does not exist.'],
            ['words' => ['source'], 'title' => 'Source', 'url' => 'https://github.com/baander-app/baander', 'text' => 'Another site.'],
        ]);
        try {
            $answers->publish($this->root . '/staging');
            self::fail('Answers that lead nowhere were published.');
        } catch (RuntimeException $error) {
            self::assertSame([
                'ui/site/search-answers.php: Update: /docs/upgrading/ names no page of the site',
                'ui/site/search-answers.php: Port: /docs/installation/#port names a place its page does not have',
                'ui/site/search-answers.php: Source: https://github.com/baander-app/baander names no page of the site',
            ], explode("\n", $error->getMessage()));
        }
        self::assertFileDoesNotExist($this->root . '/staging' . SearchAnswers::PUBLISHED);
    }

    public function testProblemsInTheFileAreReportedUnderTheirPlace(): void
    {
        $this->expectExceptionObject(new RuntimeException(implode("\n", [
            'ui/site/search-answers.php: answers[0]: write Bånder, not Baander',
            'ui/site/search-answers.php: answers[1].text: has 126 characters; an answer has at most 125',
            'ui/site/search-answers.php: answers[1].words[1]: must be in lower case',
            'ui/site/search-answers.php: answers[2].words[0]: "install" has more than 2 answers',
        ])));
        $this->answers([
            ['words' => ['install'], 'title' => 'Install Baander', 'url' => '/', 'text' => 'One command.'],
            ['words' => ['install', 'Docker'], 'title' => 'Docker', 'url' => '/', 'text' => str_repeat('a', 126)],
            ['words' => ['install'], 'title' => 'Set up', 'url' => '/', 'text' => 'One command.'],
        ]);
    }

    public function testAMissingFieldIsReported(): void
    {
        $this->expectExceptionObject(new RuntimeException('ui/site/search-answers.php: answers[0].url: missing'));
        $this->answers([['words' => ['install'], 'title' => 'Install', 'text' => 'One command.']]);
    }

    public function testTheSiteFileHoldsAnswersForTheQuestionsOfAHost(): void
    {
        $root = dirname(__DIR__, 3);
        SearchAnswers::load($root);
        $file = FeatureFile::read($root, SearchAnswers::PATH, ['answers' => [[
            'words' => [FeatureField::Text],
            'title' => FeatureField::Text,
            'url' => FeatureField::Text,
            'text' => FeatureField::Text,
        ]]]);
        $words = array_column($file->data['answers'], 'words');
        foreach (['install', 'port', 'update', 'phone', 'backup', 'forgot password'] as $question) {
            self::assertTrue(array_any($words, static fn(array $entries): bool => in_array($question, $entries, true)), $question);
        }
    }

    /** @param list<array<string, mixed>> $answers */
    private function answers(array $answers): SearchAnswers
    {
        file_put_contents($this->root . '/' . SearchAnswers::PATH, '<?php return ' . var_export(['answers' => $answers], true) . ';');

        return SearchAnswers::load($this->root);
    }
}
