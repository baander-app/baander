<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Content;

use Dom\HTMLDocument;
use RuntimeException;

/**
 * The hand-kept answers of `ui/site/search-answers.php`: the words people type, and the page and place
 * that answer them in one sentence. The search shows an answer before the pages it ranks. Publishing
 * checks every address against the rendered pages and writes the answers as one file, each with the
 * part and the label its page is indexed under.
 *
 * @phpstan-type Answer array{words: list<string>, title: string, url: string, text: string}
 */
final readonly class SearchAnswers
{
    public const string PATH = 'ui/site/search-answers.php';
    public const string PUBLISHED = '/assets/site/search-answers.json';
    private const array SHAPE = [
        'answers' => [['words' => [FeatureField::Text], 'title' => FeatureField::Text, 'url' => FeatureField::Text, 'text' => FeatureField::Text]],
    ];
    /** The sentence stands in full on two lines of the dialog. */
    private const int TEXT_LIMIT = 125;
    /** The search shows two answers at most, so a third one for the same words would never appear. */
    private const int ANSWERS_PER_ENTRY = 2;

    /** @param list<Answer> $answers */
    private function __construct(private array $answers) {}

    public static function load(string $root): self
    {
        $file = FeatureFile::read(rtrim($root, '/'), self::PATH, self::SHAPE);
        if ($file->errors === []) {
            /** @var list<Answer> $answers */
            $answers = $file->data['answers'];
            self::check($file, $answers);
        }
        if ($file->errors !== []) {
            throw new RuntimeException(implode("\n", $file->errors));
        }

        return new self($answers ?? []);
    }

    /** @param list<Answer> $answers */
    private static function check(FeatureFile $file, array $answers): void
    {
        $uses = [];
        foreach ($answers as $position => $answer) {
            if (mb_strlen($answer['text']) > self::TEXT_LIMIT) {
                $file->fail(['answers', $position, 'text'], 'has ' . mb_strlen($answer['text']) . ' characters; an answer has at most ' . self::TEXT_LIMIT);
            }
            if (ProductName::misspelled(htmlspecialchars($answer['title'] . ' ' . $answer['text'])) !== []) {
                $file->fail(['answers', $position], 'write Bånder, not Baander');
            }
            foreach ($answer['words'] as $entry => $words) {
                $uses[$words] = ($uses[$words] ?? 0) + 1;
                $problem = match (true) {
                    $words !== mb_strtolower($words) => 'must be in lower case',
                    $uses[$words] > self::ANSWERS_PER_ENTRY => '"' . $words . '" has more than ' . self::ANSWERS_PER_ENTRY . ' answers',
                    default => null,
                };
                if ($problem !== null) {
                    $file->fail(['answers', $position, 'words', $entry], $problem);
                }
            }
        }
    }

    /** Writes the answers into the rendered site; every address that leads nowhere is reported at once. */
    public function publish(string $staging): void
    {
        $errors = [];
        $published = [];
        foreach ($this->answers as $answer) {
            try {
                $published[] = [...$answer, ...self::indexedAs($staging, $answer['url'])];
            } catch (RuntimeException $error) {
                $errors[] = self::PATH . ': ' . $answer['title'] . ': ' . $error->getMessage();
            }
        }
        if ($errors !== []) {
            throw new RuntimeException(implode("\n", $errors));
        }
        $json = json_encode($published, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($staging . self::PUBLISHED, $json) === false) {
            throw new RuntimeException('Cannot write the search answers.');
        }
    }

    /** @return array{part: string, label: string} */
    private static function indexedAs(string $staging, string $url): array
    {
        [$path, $fragment] = [...explode('#', $url, 2), null];
        $file = $staging . $path . 'index.html';
        if (preg_match('~^/(?:[a-z0-9-]+/)*$~', $path) !== 1 || !is_file($file)) {
            throw new RuntimeException($url . ' names no page of the site');
        }
        $document = HTMLDocument::createFromFile($file, LIBXML_NOERROR, 'UTF-8');
        if ($fragment !== null && $document->getElementById($fragment) === null) {
            throw new RuntimeException($url . ' names a place its page does not have');
        }
        $body = $document->querySelector('[data-pagefind-body]') ?? throw new RuntimeException($url . ' leads to a page the search does not index');
        $labelled = $body->querySelector('[data-pagefind-meta="label"]');
        $label = $labelled === null ? self::inlineValue($body->getAttribute('data-pagefind-meta'), 'label') : $labelled->textContent;

        return [
            'part' => self::inlineValue($body->getAttribute('data-pagefind-filter'), 'part') ?? throw new RuntimeException($url . ' leads to a page without a part'),
            'label' => $label ?? throw new RuntimeException($url . ' leads to a page without a label'),
        ];
    }

    /** The value Pagefind reads from an attribute written as `name:value`. */
    private static function inlineValue(?string $attribute, string $name): ?string
    {
        return $attribute !== null && str_starts_with($attribute, $name . ':') ? substr($attribute, strlen($name) + 1) : null;
    }
}
