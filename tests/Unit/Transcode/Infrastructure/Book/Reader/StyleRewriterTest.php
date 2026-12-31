<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book\Reader;

use App\Transcode\Infrastructure\Book\Reader\StyleLengths;
use App\Transcode\Infrastructure\Book\Reader\StyleRewriter;
use App\Transcode\Infrastructure\Book\Reader\StyleSubject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StyleRewriterTest extends TestCase
{
    private const string OUTSIDE = 'https://outside.baander.app/x';

    #[DataProvider('addresses')]
    public function testAnAddressSurvivesOnlyAsAFileOfTheBook(string $css, string $rewritten): void
    {
        self::assertSame($rewritten, self::rewrite($css));
    }

    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        $outside = self::OUTSIDE;
        yield 'a file of the book' => ["p{background:url(a.png) no-repeat}q{content:url('a.png') \"x\"}", 'p{background:url("../r/a.png") no-repeat;}q{content:url("../r/a.png") "x";}'];
        yield 'a part of the document' => ['p{mask:url(#m)}', 'p{mask:url("#m");}'];
        yield 'outside' => ["p{background:url({$outside}) red}", 'p{background:none red;}'];
        yield 'an escaped name' => ["p{background:\\75\\72l({$outside})}", 'p{background:none;}'];
        yield 'an escaped name in capitals' => ["p{background:\\55 RL( '{$outside}' )}", 'p{background:none;}'];
        yield 'a comment that is part of the address' => ["p{background:url(/**/{$outside})}", 'p{background:none;}'];
        yield 'behind an escaped quote' => ["p{font-family:\"\\\"\";background:url({$outside})}", 'p{font-family:"\22 ";background:none;}'];
        yield 'an address without an end' => ["p{color:red;background:url({$outside}", 'p{color:red;background:none;}'];
        yield 'a set of pictures' => ["p{background:image-set(\"{$outside}\" 1x);background:-webkit-image-set(url(a.png) 1x);color:red}", 'p{color:red;}'];
        yield 'a text that a set would read' => ["p{--a:\"{$outside}\";background:image-set(var(--a) 1x)}", "p{--a:\"{$outside}\";}"];
        yield 'an address in a property of the book' => ["p{--a:url({$outside});background:var(--a)}", 'p{--a:none;background:var(--a);}'];
        yield 'src()' => ["p{background:src(\"{$outside}\");color:red}", 'p{color:red;}'];
        yield 'a function that nobody knows' => ["p{background:later(\"{$outside}\");color:red}", 'p{color:red;}'];
        yield 'an attribute that is read as an address' => ['p{background:attr(title type(<url>));background:attr(title url);content:attr(title);margin:attr(x,1px)}', 'p{content:attr(title);margin:attr(x,1px);}'];
        yield 'a picture for light and one for dark, of which one is gone' => ["p{shape-outside:light-dark(url({$outside}),url({$outside}));color:light-dark(red,blue)}", 'p{color:light-dark(red,blue);}'];
        yield 'a choice between nothing and nothing' => ['p{shape-outside:light-dark(none,/**/NONE);color:red}', 'p{color:red;}'];
        yield 'nested rules' => ["@layer a{@supports (display:block){p{&:hover{background:url({$outside})}}}}", '@layer a{@supports (display:block){p{&:hover{background:none;}}}}'];
        yield 'a condition' => ["@supports (background:url({$outside})){p{color:red}}q{color:red}", 'q{color:red;}'];
        yield 'code of old browsers' => ['p{behavior:url(a.htc);-moz-binding:url(a.png);width:expression(alert(1));color:red}', 'p{color:red;}'];
        yield 'at-rules that open addresses' => ["@document url({$outside}){p{color:red}}@namespace x \"{$outside}\";q{color:red}", 'q{color:red;}'];
        yield 'fonts, of which one is there' => [
            "@font-face{font-family:f;src:url({$outside}) format('woff'),url(gone.ttf),url(a.ttf) format('truetype'),local('Arial')}",
            '@font-face{font-family:f;src:url("../r/font-a.ttf") format("truetype"),local("Arial");}',
        ];
        yield 'fonts, of which none is there' => ["@font-face{font-family:f;src:url({$outside})}", '@font-face{font-family:f;}'];
    }

    #[DataProvider('syntax')]
    public function testASheetIsReadAsABrowserReadsIt(string $css, string $rewritten): void
    {
        self::assertSame($rewritten, self::rewrite($css));
    }

    /** @return iterable<string, array{string, string}> */
    public static function syntax(): iterable
    {
        yield 'selectors' => [
            "a:hover,b>c~d[e='f g']:not(.x):nth-child(2n+1)::after{margin:-1px 0 .5em auto!important}",
            'a:hover,b>c~d[e="f g"]:not(.x):nth-child(2n+1)::after{margin:-1px 0 .5em auto!important;}',
        ];
        yield 'escaped names' => ['#a\:b .\31 23{color:red}', '#a\3a b .\31 23{color:red;}'];
        yield 'a unit that would be an exponent' => ['p{width:1\65 3}', 'p{width:1\65 3;}'];
        yield 'names of other languages' => ['.første{color:red}', '.første{color:red;}'];
        yield 'a comment keeps names apart' => ['p/* x */.a{margin:1px/**/2px}', 'p/**/.a{margin:1px/**/2px;}'];
        yield 'marks of HTML' => ['<!-- p{color:red} -->', 'p{color:red;}'];
        yield 'a string that a line ends' => ["p{color:red}q{content:\"a\n}r{color:red}", 'p{color:red;}r{color:red;}'];
        yield 'a stray bracket' => ['p{color:red}}q{color:red}', 'p{color:red;}q{color:red;}'];
        yield 'a declaration without sense' => ['p{color red;*zoom:1;color:blue}', 'p{color:blue;}'];
        yield 'a backslash at the end' => ['p{color:red;x:\\', 'p{color:red;}'];
        yield 'rules in rules' => ['.a{color:red;.b &{color:blue}@media print{color:black}}', '.a{color:red;.b &{color:blue;}@media print{color:black;}}'];
        yield 'conditions' => ['@media (min-width:600px) and (orientation:landscape){p{color:red}}@media screen{}', '@media (min-width:600px) and (orientation:landscape){p{color:red;}}'];
        yield 'at-rules for paper and for nobody' => ['@charset "x";@page{margin:1cm}@unknown x{p{color:red}}@unknown y;q{color:red}', 'q{color:red;}'];
        yield 'a movement' => ['@keyframes a{from{opacity:0}50.5%{opacity:.5}}', '@keyframes a{from{opacity:0;}50.5%{opacity:.5;}}'];
        yield 'the characters of a font' => ['@font-face{unicode-range:U+0025-00FF,u+4??,U+1E3}', '@font-face{unicode-range:U+0025-00FF,u+4??,U+1E3;}'];
        yield 'filters of old browsers' => ["p{filter:progid:DXImageTransform.Microsoft.gradient(startColorstr='#1',endColorstr='#2');color:red}", 'p{color:red;}'];
    }

    #[DataProvider('layout')]
    public function testLengthsBreaksAndNamesBecomeWhatTheClientsLayOut(string $css, string $rewritten): void
    {
        self::assertSame($rewritten, self::rewrite($css));
    }

    /** @return iterable<string, array{string, string}> */
    public static function layout(): iterable
    {
        yield 'sizes of type and lines' => ['p{font-size:12px;line-height:18pt;font:italic 10pt/1.2 serif}', 'p{font-size:0.75rem;line-height:1.5rem;font:italic 0.83333rem/1.2 serif;}'];
        yield 'named sizes' => ['p{font-size:small;font:X-Large serif}', 'p{font-size:0.8125rem;font:1.5rem serif;}'];
        yield 'sizes that follow the text already' => ['p{font-size:1.2em;line-height:1.5;font-size:90%}', 'p{font-size:1.2em;line-height:1.5;font-size:90%;}'];
        yield 'other lengths' => ['p{margin:12px;text-indent:1pt}', 'p{margin:12px;text-indent:1pt;}'];
        yield 'shares of the window' => [
            'p{width:50vw;height:calc(100vh - 2em);margin:1vmin 2dvw}',
            'p{width:calc(50 * var(--book-width));height:calc(calc(100 * var(--book-height)) - 2em);margin:calc(1 * min(var(--book-width), var(--book-height))) calc(2 * var(--book-width));}',
        ];
        yield 'forced breaks, twice because Firefox knows only the first value' => [
            'p{page-break-before:always;break-after:page;break-before:recto!important;break-after:column}',
            'p{break-before:page;break-before:column;break-after:page;break-after:column;break-before:page!important;break-before:column!important;break-after:page;break-after:column;}',
        ];
        yield 'breaks to avoid' => [
            'p{page-break-after:avoid;page-break-inside:avoid;break-after:avoid-page;break-before:auto}',
            'p{break-after:avoid;break-inside:avoid;break-after:avoid-column;break-before:auto;}',
        ];
        yield 'names of EPUB' => [
            'p{-epub-hyphens:auto;-epub-writing-mode:vertical-rl;-epub-text-combine:horizontal;-epub-text-orientation:sideways-right;-epub-text-transform:-epub-fullwidth;-epub-text-emphasis-style:dot}',
            'p{hyphens:auto;writing-mode:vertical-rl;text-combine-upright:all;text-orientation:sideways;text-transform:full-width;text-emphasis-style:dot;}',
        ];
    }

    #[DataProvider('roots')]
    public function testASizeOfTheRootGoesIntoWhatIsMeasuredAgainstIt(string $css, ?float $size, string $rewritten): void
    {
        self::assertSame($size, new StyleRewriter(self::address(...))->sheet($css)->rootSize);
        self::assertSame($rewritten, self::rewrite($css, new StyleLengths($size ?? 1.0)));
    }

    /** @return iterable<string, array{string, ?float, string}> */
    public static function roots(): iterable
    {
        yield 'percent, and the body in em' => ['html{font-size:62.5%;color:red}body{font-size:1.6em}', 0.625, 'html{color:red;}body{font-size:1em;}'];
        yield 'pixels, and the body in percent' => [':root{font-size:10px}body.a{font-size:160%}', 0.625, 'body.a{font-size:100%;}'];
        yield 'root units' => ['html{font-size:62.5%}p{font-size:1.6rem;margin:1rem;width:calc(2rem + 1px)}', 0.625, 'p{font-size:1rem;margin:0.625rem;width:calc(1.25rem + 1px);}'];
        yield 'absolute lengths and em below the body' => ['html{font-size:20px}p{font-size:16px;line-height:1.5em}body p{font-size:2em}', 1.25, 'p{font-size:1rem;line-height:1.5em;}body p{font-size:2em;}'];
        yield 'one rule for all' => [
            'html,body,p{font-size:125%;color:red}',
            1.25,
            'html{color:red;}body{font-size:156.25%;color:red;}p{font-size:125%;color:red;}',
        ];
        yield 'the shorthand' => ['html{font:20px/1.5 serif}body{font:1em/2em serif}', 1.25, 'html{font:1rem/1.5 serif;}body{font:1.25em/2em serif;}'];
        yield 'a size that is computed' => ['html{font-size:20px}body{font-size:calc(1em + 1px)}', 1.25, 'body{font-size:calc(1.25em + 0.0625rem);}'];
        yield 'a body that takes over the size of the root' => ['html{font-size:20px}body{font:inherit;font-size:inherit !important}p{font-size:inherit}', 1.25, 'body{font:inherit;font-size:1.25em;font-size:1.25em !important;}p{font-size:inherit;}'];
        yield 'the size of the browser' => ['body{font-size:initial}', null, 'body{font-size:1rem;}'];
        yield 'the last one counts' => ['html{font-size:20px}html{font-size:24px}', 1.5, ''];
        yield 'one under a condition does not' => ['@media (min-width:640px){html{font-size:20px;color:red}}', null, '@media (min-width:640px){html{color:red;}}'];
        yield 'one that depends on the window does not' => ['html{font-size:2vw}', null, ''];
        yield 'none' => ['body{font-size:1.6em}p{margin:1rem}', null, 'body{font-size:1.6em;}p{margin:1rem;}'];
    }

    public function testAnImportIsReplacedByTheSheetInItsConditions(): void
    {
        $import = static function (string $address): ?StyleRewriter {
            return $address === 'other.css' ? new StyleRewriter(self::address(...))->sheet('@namespace epub "http://www.idpf.org/2007/ops";q{color:blue}') : null;
        };
        $rewrite = static fn(string $css): StyleRewriter => new StyleRewriter(self::address(...), import: $import)->sheet($css);

        $plain = $rewrite('@charset "utf-8";@import "other.css";@import url(gone.css);p{color:red}@import url(other.css);');
        self::assertSame('q{color:blue;}p{color:red;}', $plain->css, 'An import behind a rule is none.');
        self::assertSame(['@namespace epub "http://www.idpf.org/2007/ops";'], array_values($plain->namespaces));
        self::assertSame(
            '@layer base{@supports (display:grid){@media screen and (width>1px){q{color:blue;}}}}',
            $rewrite('@import url("other.css") layer(base) supports(display:grid) screen and (width>1px);')->css,
        );
        self::assertSame('', $rewrite('@import "other.css" url(x);')->css);
    }

    public function testAStyleAttributeCannotLeaveItsElement(): void
    {
        self::assertSame('margin:0;', new StyleRewriter(self::address(...))->declarations('margin:0;color:red}p{color:blue'));
        self::assertSame('font-size:2em;', new StyleRewriter(self::address(...), new StyleLengths(1.25))->declarations('font-size:1.6em', StyleSubject::Body));
    }

    public function testADrawingKeepsItsLengths(): void
    {
        $css = 'text{font-size:12px;width:5vw;margin:1rem;}';

        self::assertSame($css, self::rewrite($css, new StyleLengths(1.25, isDrawing: true)));
    }

    public function testNestedSelectorsAreReadOnceAtEachLevel(): void
    {
        $css = str_repeat('html,body,p{', 20) . 'color:red' . str_repeat('}', 20);

        $start = hrtime(true);
        $rewritten = self::rewrite($css, new StyleLengths(1.25));

        self::assertLessThan(2.0, (hrtime(true) - $start) / 1e9);
        self::assertSame(3, substr_count($rewritten, 'color:red'), 'Once for the root, once for the body and once for the rest.');
        self::assertSame(
            '@media print{body{font-size:125%;}p{font-size:100%;}}',
            self::rewrite('@media print{html,body,p{font-size:100%}}', new StyleLengths(1.25)),
            'A rule in a condition is one at the top.',
        );
        self::assertSame('div{html,body{font-size:100%;}}', self::rewrite('div{html,body{font-size:100%}}', new StyleLengths(1.25)));
    }

    public function testNoDepthEndsTheReader(): void
    {
        self::assertSame('p{color:red;}', self::rewrite(str_repeat('@media all{', 10_000) . 'p{color:red}' . str_repeat('}', 10_000) . 'p{color:red}'));
    }

    private static function rewrite(string $css, StyleLengths $lengths = new StyleLengths()): string
    {
        return new StyleRewriter(self::address(...), $lengths)->sheet($css)->css;
    }

    private static function address(string $address, bool $isFont): ?string
    {
        return in_array($address, ['a.png', 'a.ttf'], true) ? '../r/' . ($isFont ? 'font-' : '') . $address : null;
    }
}
