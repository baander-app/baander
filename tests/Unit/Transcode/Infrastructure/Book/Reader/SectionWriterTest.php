<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Book\Reader;

use App\Tests\Fixtures\Books\HostileBook;
use App\Tests\Fixtures\Books\SampleBook;
use App\Tests\Fixtures\Books\UnpackedBook;
use App\Transcode\Infrastructure\Book\Reader\CharacterCount;
use Dom\Element;
use Dom\XMLDocument;
use Dom\XPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class SectionWriterTest extends TestCase
{
    private const string XHTML = 'application/xhtml+xml';
    private const string PNG = "\x89PNG\r\n\x1A\n";

    private ?UnpackedBook $book = null;

    protected function tearDown(): void
    {
        $this->book?->remove();
    }

    #[DataProvider('bodies')]
    public function testABodyIsWrittenAnewFromWhatIsAllowed(string $body, string $written): void
    {
        $files = $this->prepare($body);

        self::assertStringContainsString('<body>' . $written . '</body>', $files['1.xhtml']);
        self::assertSame($this->book->read()->sections[0]->text, self::textOf($files['1.xhtml']), 'The import counts what a client shows.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function bodies(): iterable
    {
        yield 'text with its language, direction and meaning' => [
            '<p id="a" class="b c" lang="ar" xml:lang="ar" dir="rtl" role="note" epub:type="noteref" aria-label="x" title="&quot;y&quot;">1 &lt; 2 &amp; 3</p>',
            '<p id="a" class="b c" lang="ar" xml:lang="ar" dir="rtl" role="note" epub:type="noteref" aria-label="x" title="&quot;y&quot;">1 &lt; 2 &amp; 3</p>',
        ];
        yield 'scripts and events' => ['<p onclick="run()" data-x="1" tabindex="1">a<script>run()</script></p>', '<p>a</p>'];
        yield 'a table and a list' => [
            '<table border="1"><tr><td colspan="2" background="a.png">x</td></tr></table><ol start="3" type="a"><li value="4">y</li></ol>',
            '<table border="1"><tr><td colspan="2">x</td></tr></table><ol start="3" type="a"><li value="4">y</li></ol>',
        ];
        yield 'a form keeps its words' => [
            '<form action="x" id="f"><label for="a">Navn</label><input id="a" value="x"/><select><option>y</option></select><button>Send</button></form>',
            '<div id="f"><span>Navn</span><span>Send</span></div>',
        ];
        yield 'what stands for a film and for an unknown element' => [
            '<video id="v" src="a.mp4" controls="controls"><source src="b.mp4"/><p>Intet billede</p></video><blink>x</blink><canvas>y</canvas>',
            '<span id="v"></span><p>Intet billede</p>xy',
        ];
        yield 'an object that is a picture' => ['<object data="a.png" type="image/png" width="5">Et fyr</object><object data="a.swf">Andet</object>', '<img type="image/png" width="5" alt="Et fyr" src="r/1.png"/>Andet'];
        yield 'pictures' => [
            '<img src="a.png" alt="Et fyr" srcset="b.png 2x" loading="lazy"/><img src="gone.png" alt="Væk"/><img src="https://outside.baander.app/x.png" alt=""/><img src="../OEBPS/a.png"/>',
            '<img src="r/1.png" alt="Et fyr"/><img alt="Væk"/><img alt=""/><img src="r/1.png"/>',
        ];
        yield 'a picture in its own address' => ['<img src="data:image/png;base64,' . base64_encode(self::PNG . 'x') . '"/><img src="data:text/html,x"/>', '<img src="r/1.png"/><img/>'];
        yield 'links' => [
            '<a href="2.xhtml#n%C3%B8d">a</a><a href="#here">b</a><a href="1.xhtml#here">c</a><a href="a.png">d</a><a href="gone.xhtml">e</a><a name="old">f</a>',
            '<a href="2.xhtml#nød">a</a><a href="#here">b</a><a href="#here">c</a><a>d</a><a>e</a><a id="old">f</a>',
        ];
        yield 'links out of the book' => [
            '<a href="https://baander.app/?a=1&amp;b=2" target="_blank" ping="x">a</a><a href="mailto:ghita@baander.app">b</a><a href="javascript:run()">c</a><a href="file:///etc/passwd">d</a><a href="//baander.app">e</a>',
            '<a data-outside="https://baander.app/?a=1&amp;b=2">a</a><a data-outside="mailto:ghita@baander.app">b</a><a>c</a><a>d</a><a>e</a>',
        ];
        yield 'an address with a line in the word' => ['<a href="java&#10;script:run()">a</a><a href=" &#9;https://baander.app/ ">b</a>', '<a>a</a><a data-outside="https://baander.app/">b</a>'];
        yield 'old type' => ['<font size="+1" color="red">a</font><center><big>b</big></center>', '<font color="red" style="font-size:1.125rem;">a</font><center><big>b</big></center>'];
        yield 'styles at an element' => ['<p style="font-size:12px;background:url(a.png)">a</p><p style="behavior:url(a.png)">b</p>', '<p style="font-size:0.75rem;background:url(&quot;r/1.png&quot;)">a</p><p>b</p>'];
        yield 'a sheet in the body is no text' => ['<style>p{color:red}</style><p>a</p>', '<p>a</p>'];
        yield 'a choice of EPUB' => [
            '<epub:switch id="s"><epub:case required-namespace="http://www.w3.org/1998/Math/MathML"><math xmlns="http://www.w3.org/1998/Math/MathML"><mi>x</mi></math></epub:case><epub:default>y</epub:default></epub:switch>'
            . '<epub:switch><epub:case required-namespace="urn:x">x</epub:case><epub:default><b>y</b></epub:default></epub:switch>',
            '<span id="s"></span><math xmlns="http://www.w3.org/1998/Math/MathML"><mi>x</mi></math><b>y</b>',
        ];
        yield 'a formula' => [
            '<math xmlns="http://www.w3.org/1998/Math/MathML" display="block" href="x"><semantics><msup><mi mathvariant="bold">x</mi><mn>2</mn></msup><annotation encoding="TeX">x^2</annotation></semantics></math>',
            '<math xmlns="http://www.w3.org/1998/Math/MathML" display="block"><semantics><msup><mi mathvariant="bold">x</mi><mn>2</mn></msup></semantics></math>',
        ];
        yield 'a drawing' => [
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 9 9" onload="run()"><defs><linearGradient id="g" gradientUnits="userSpaceOnUse"/></defs>'
            . '<rect width="9" fill="url(#g)" stroke="url(https://outside.baander.app/)"/><image xlink:href="a.png" width="5"/><use xlink:href="#g"/><a xlink:href="2.xhtml"><text font-size="12px">x</text></a><script>run()</script></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><defs><linearGradient id="g" gradientUnits="userSpaceOnUse"></linearGradient></defs>'
            . '<rect width="9" fill="url(&quot;#g&quot;)"></rect><image href="r/1.png" width="5"></image><use href="#g"></use><a href="2.xhtml"><text font-size="12px">x</text></a></svg>',
        ];
        yield 'movements in a drawing' => [
            '<svg xmlns="http://www.w3.org/2000/svg"><rect><animate attributeName="opacity" values="0;1" dur="1s"/><set attributeName="href" to="x"/><set attributeName="fill" to="url(https://outside.baander.app/)"/></rect></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><rect><animate attributeName="opacity" values="0;1" dur="1s"></animate><set attributeName="fill"></set></rect></svg>',
        ];
        yield 'HTML in a drawing' => [
            '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><p xmlns="http://www.w3.org/1999/xhtml">x<iframe src="y"/></p></foreignObject></svg>',
            '<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><p xmlns="http://www.w3.org/1999/xhtml">x</p></foreignObject></svg>',
        ];
        yield 'readings' => ['<ruby>漢<rp>(</rp><rt>かん</rt><rp>)</rp></ruby>', '<ruby>漢<rp>(</rp><rt>かん</rt><rp>)</rp></ruby>'];
        yield 'comments and instructions' => ['a<!-- x --><?run x?>b', 'ab'];
        yield 'a carriage return' => ['<pre title="a&#13;&#10;b">a&#13;b</pre>', '<pre title="a&#13;&#10;b">a&#13;b</pre>'];
    }

    public function testTheHeadHasTheSheetsInTheirOrderAndTheLanguageOfTheBook(): void
    {
        $files = $this->prepare(
            '<p>x</p><style>p{margin:1rem}</style>',
            '<link rel="stylesheet" href="a.css" media="screen"/><style>p{color:red}</style><link rel="alternate stylesheet" href="a.css"/><link rel="stylesheet" href="gone.css"/><script src="a.js"/><meta http-equiv="refresh" content="0"/>',
            ['OEBPS/a.css' => 'html{font-size:20px}p{font-size:1rem;background:url(a.png)}'],
        );

        self::assertStringContainsString(
            ' lang="da" xml:lang="da"><head><title>Fyret ved Havet</title><style>:where(body){font-size:1.25em}</style><link rel="stylesheet" type="text/css" href="s/1.css" media="screen"/>'
            . '<style>p{color:red;}</style><style>p{margin:1.25rem;}</style></head>',
            $files['1.xhtml'],
        );
        self::assertSame('p{font-size:1.25rem;background:url("../r/1.png");}', $files['s/1.css']);
        self::assertSame([['entry' => 3, 'name' => 'r/1.png', 'key' => null, 'scrambled' => 0]], $this->book->resources());
    }

    /** HTML lets a reference and CSS an escape name characters that XML does not allow. */
    #[DataProvider('forbiddenCharacters')]
    public function testNoCharacterMakesASectionUnreadable(string $document): void
    {
        $this->book = new UnpackedBook([
            'OEBPS/book.opf' => SampleBook::package(['1.xhtml' => self::XHTML], ['1.xhtml']),
            'OEBPS/1.xhtml' => $document,
        ]);

        $files = $this->book->prepare();

        self::assertStringStartsWith('x', self::textOf($files['1.xhtml']));
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenCharacters(): iterable
    {
        $html = static fn(string $head, string $body = ''): string => '<html><head>' . $head . '</head><body><p>x<br></p>' . $body . '</body></html>';
        yield 'in a title' => [$html('<title>One&#1;Two&#xFFFF;</title>')];
        yield 'in a condition' => [$html('<style media="&#1;">p{color:red}</style>')];
        yield 'in a style of a drawing' => [$html('', '<svg><style>&#1;p{}&#xFFFF;</style><text font-family="&#1;">x</text></svg>')];
        yield 'as an escape in a string' => [SampleBook::section('<p>x</p>', '<style>p::before{content:"\FFFF \1 "}p[title="\FFFE "]{color:red}</style>')];
        yield 'as an escape in a name' => [SampleBook::section('<p style="font-family:a\FFFF b">x</p>', '<style>p{font-family:a\FFFF b}</style>')];
    }

    /**
     * Each level shows the one below it ten times: nine such lines hang a browser.
     *
     * @param string $open  the start of a part, in which %d is its level
     * @param string $child what names the level below, %d
     * @param string $style rules of a sheet for the level below, %1$d, in the elements of this one, %2$d
     */
    #[DataProvider('repetitions')]
    public function testAPartOfADrawingThatIsRepeatedWithoutEndLosesItsName(string $open, string $child, string $style = ''): void
    {
        $element = (string) preg_replace('/^<(\w+).*$/', '$1', $open);
        $part = static fn(int $level, string $contents): string => sprintf($open, $level, max(0, $level - 1)) . $contents . '</' . $element . '>';
        $parts = $part(0, '<rect width="1"/>');
        $css = '';
        foreach (range(1, 8) as $level) {
            $named = str_replace(['%d', '%s'], [(string) ($level - 1), 'l' . $level], $child);
            $parts .= $part($level, str_repeat($named, 10));
            $css .= sprintf($style, $level - 1, $level);
        }
        $drawing = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><style>' . $css . '</style><defs>' . $parts . '</defs></svg>';

        $files = $this->prepare('<p>x</p>' . $drawing . '<img src="b.svg" alt=""/>', extra: ['OEBPS/b.svg' => $drawing]);

        foreach ([$files['1.xhtml'], $files['r/1.svg']] as $written) {
            self::assertStringNotContainsString(' id="a5"', $written);
            self::assertStringNotContainsString(' id="a7"', $written);
        }
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: string}> */
    public static function repetitions(): iterable
    {
        yield 'use' => ['<g id="a%d">', '<use xlink:href="#a%d"/>'];
        yield 'use of a symbol' => ['<symbol id="a%d">', '<use href="#a%d"/>'];
        yield 'masks' => ['<mask id="a%d">', '<rect mask="url(#a%d)"/>'];
        yield 'clip paths' => ['<clipPath id="a%d">', '<rect clip-path="url(#a%d)"/>'];
        yield 'patterns' => ['<pattern id="a%d">', '<rect fill="url(\'#a%d\')"/>'];
        yield 'markers' => ['<marker id="a%d">', '<path d="M0 0L1 1" marker-end="url(#a%d)"/>'];
        yield 'an escaped address' => ['<mask id="a%d">', '<rect mask="\75 rl(#a%d)"/>'];
        yield 'styles at the elements' => ['<mask id="a%d">', '<rect style="mask:url(#a%d)"/>'];
        yield 'own properties at the elements' => ['<mask id="a%d" style="--m:url(#a%d)">', '<rect class="%s" mask="var(--m)"/>'];
        yield 'rules of a sheet' => ['<mask id="a%d">', '<rect class="%s"/>', '.l%2$d{mask:url(#a%1$d)}'];
        yield 'rules in rules' => ['<mask id="a%d">', '<rect class="%s"/>', 'svg{.l%2$d{mask:url(#a%1$d)}}'];
        yield 'rules in a condition' => ['<mask id="a%d">', '<rect class="%s"/>', '@media all{.l%2$d{mask:url(#a%1$d)}}'];
        yield 'own properties of a sheet' => ['<mask id="a%d">', '<rect class="%s" mask="var(--m)"/>', '.l%2$d{--m:url(#a%1$d)}'];
        yield 'movements' => ['<mask id="a%d">', '<rect class="%s"/>', '@keyframes k%2$d{from{mask:url(#a%1$d)}}.l%2$d{animation:k%2$d 9s}'];
        yield 'selectors that are not understood' => ['<mask id="a%d">', '<rect class="%s"/>', '.l%2$d:-x-new(1){color:red}.l%2$d::part(x){mask:url(#a%1$d)}'];
    }

    public function testAFewLevelsStay(): void
    {
        $part = static fn(int $level): string => '<g id="a' . $level . '">' . str_repeat('<use href="#a' . ($level - 1) . '"/>', 10) . '</g>';
        $drawing = '<svg xmlns="http://www.w3.org/2000/svg"><g id="a0"><rect/></g>' . implode('', array_map($part, [1, 2, 3])) . '<use href="#a3"/></svg>';

        self::assertStringContainsString(' id="a3"', $this->prepare('<p>x</p>' . $drawing)['1.xhtml']);
    }

    public function testAnOrdinaryDrawingKeepsItsNames(): void
    {
        $drawing = '<svg xmlns="http://www.w3.org/2000/svg"><style>.cls-1{fill:none}.cls-2{clip-path:url(#clip)}.cls-3{fill:url(#paint)}</style><defs><clipPath id="clip"><rect class="cls-1"/></clipPath>'
            . '<linearGradient id="paint">' . str_repeat('<stop/>', 200) . '</linearGradient><symbol id="glyph"><path d="M0 0"/></symbol><marker id="arrow"><path d="M0 0"/></marker></defs>'
            . '<g class="cls-2">' . str_repeat('<use href="#glyph"/><rect class="cls-3"/>', 5_000) . '<path d="' . str_repeat('L1 1', 2_000) . '" marker-mid="url(#arrow)"/></g><g id="ring"><use href="#ring"/></g></svg>';

        $written = $this->prepare('<p>x</p>' . $drawing)['1.xhtml'];

        foreach (['clip', 'paint', 'glyph', 'arrow'] as $id) {
            self::assertStringContainsString(' id="' . $id . '"', $written);
        }
        self::assertStringNotContainsString('id="ring"', $written, 'A circle.');
    }

    public function testManyModestRepetitionsAddUpToOneLimit(): void
    {
        $files = $this->prepare('<p>x</p><svg xmlns="http://www.w3.org/2000/svg"><g id="large">' . str_repeat('<rect/>', 5_000) . '</g><g id="small"><rect/></g>'
            . str_repeat('<use href="#large"/><use href="#small"/>', 1_000) . '</svg>');

        self::assertStringNotContainsString('id="large"', $files['1.xhtml'], 'Five million rectangles.');
        self::assertStringContainsString('id="small"', $files['1.xhtml']);
    }

    /** Without it full stops stand at the wrong end of their lines. */
    #[DataProvider('directions')]
    public function testASectionInALanguageFromRightToLeftSaysSo(string $language, string $html, string $body, string $head, bool $isAdded, string $text = 'שלום abc.'): void
    {
        $this->book = new UnpackedBook([
            'OEBPS/book.opf' => SampleBook::package(['1.xhtml' => self::XHTML, 'a.css' => 'text/css'], ['1.xhtml'], '<dc:language>' . $language . '</dc:language>'),
            'OEBPS/1.xhtml' => str_replace('<body>', '<body ' . $body . '>', SampleBook::section('<p>' . $text . '</p>', $head, $html)),
            'OEBPS/a.css' => '@media screen{body.a{direction:ltr}}',
        ]);

        self::assertSame($isAdded ? 1 : 0, preg_match('/<body[^>]* dir="rtl"[^>]*>/', $this->book->prepare()['1.xhtml']));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4: bool, 5?: string}> */
    public static function directions(): iterable
    {
        yield 'by the language of the book' => ['ar', '', '', '', true];
        yield 'by its own' => ['en', 'xml:lang="he"', '', '', true];
        yield 'by that of its body' => ['en', 'lang="en"', 'lang="fa"', '', true];
        yield 'not in another language than the book' => ['ar', 'lang="en"', '', '', false];
        yield 'not where the document says it' => ['ar', 'dir="ltr"', '', '', false];
        yield 'not where the body says it' => ['ar', '', 'dir="ltr"', '', false];
        yield 'not where a style at the body says it' => ['ar', '', 'style="color:red;direction:ltr"', '', false];
        yield 'not where a sheet says it' => ['ar', '', '', '<style>html,p{direction:rtl}</style>', false];
        yield 'not where a linked sheet says it for its class' => ['ar', '', 'class="a"', '<link rel="stylesheet" href="a.css"/>', false];
        yield 'not where most letters go the other way, as in a licence at the end' => ['he', '', '', '', false, 'This is no שלום.'];
        yield 'though a sheet says it for others' => ['ar', '', '', '<link rel="stylesheet" href="a.css"/><style>p,td{direction:rtl}</style>', true];
    }

    public function testAnImportStandsInItsSheetAndACircleEnds(): void
    {
        $files = $this->prepare('<p>x</p>', '<style>@import "sub/a.css";</style><link rel="stylesheet" href="sub/a.css"/>', [
            'OEBPS/sub/a.css' => '@import "b.css";p{color:red}',
            'OEBPS/sub/b.css' => '@import "a.css";p{background:url(../a.png)}',
        ]);

        self::assertStringContainsString('<style>p{background:url("r/1.png");}p{color:red;}</style>', $files['1.xhtml']);
        self::assertSame('p{background:url("../r/1.png");}p{color:red;}', $files['s/1.css']);
    }

    public function testADrawingThatIsShownAsAPictureIsWrittenAnewToo(): void
    {
        $files = $this->prepare('<img src="b.svg" alt=""/><img src="b.svg" alt=""/>', extra: [
            'OEBPS/b.svg' => '<?xml-stylesheet href="b.css"?><!DOCTYPE svg><svg xmlns="http://www.w3.org/2000/svg" xmlns:epub="http://www.idpf.org/2007/ops" epub:type="x" onload="run()"><style>text{font-size:9px}</style><image href="a.png"/><image href="b.svg"/></svg>',
            'OEBPS/b.css' => 'rect{fill:red}',
        ]);

        self::assertStringContainsString('<img src="r/1.svg" alt=""/><img src="r/1.svg" alt=""/>', $files['1.xhtml']);
        self::assertSame(
            '<svg xmlns="http://www.w3.org/2000/svg"><style>rect{fill:red;}</style><style>text{font-size:9px;}</style><image href="../r/2.png"></image><image href="../r/1.svg"></image></svg>',
            $files['r/1.svg'],
        );
    }

    public function testScrambledFontsComeWithTheirKeys(): void
    {
        $font = "OTTO" . random_bytes(60);
        $key = sha1('urn:uuid:6f0c7e52-3b7e-4d0a-9a53-0d5b0c1f7a11', true);
        $adobe = (string) hex2bin('6f0c7e523b7e4d0a9a530d5b0c1f7a11');
        $encryption = '';
        foreach (['a' => 'http://www.idpf.org/2008/embedding', 'b' => 'http://ns.adobe.com/pdf/enc#RC', 'c' => 'http://www.idpf.org/2008/embedding'] as $name => $method) {
            $encryption .= '<EncryptedData><EncryptionMethod Algorithm="' . $method . '"/><CipherData><CipherReference URI="OEBPS/' . $name . '.otf"/></CipherData></EncryptedData>';
        }
        $faces = implode('', array_map(static fn(string $name): string => '@font-face{font-family:' . $name . ';src:url(' . $name . '.otf)}', ['a', 'b', 'c']));
        $this->prepare('<p>x</p>', '<style>' . $faces . '</style>', [
            'OEBPS/a.otf' => $font ^ str_pad('', 64, $key),
            'OEBPS/b.otf' => $font ^ str_pad('', 64, $adobe),
            'OEBPS/c.otf' => $font,
            'META-INF/encryption.xml' => '<encryption>' . $encryption . '</encryption>',
        ]);

        self::assertSame(
            [['r/1.otf', bin2hex($key), 1040], ['r/2.otf', bin2hex($adobe), 1024], ['r/3.otf', null, 0]],
            array_map(static fn(array $resource): array => [$resource['name'], $resource['key'], $resource['scrambled']], $this->book->resources()),
            'A font that is whole needs no key, whatever the book says.',
        );
    }

    public function testDrawingsAndPicturesInTheReadingOrderBecomeSections(): void
    {
        $this->book = new UnpackedBook([
            'OEBPS/book.opf' => SampleBook::package(['a.svg' => 'image/svg+xml', 'b.png' => 'image/png'], ['a.svg', 'b.png']),
            'OEBPS/a.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><title>Fyr</title><text>x</text></svg>',
            'OEBPS/b.png' => self::PNG,
        ]);

        $files = $this->book->prepare();

        self::assertStringContainsString('<title>Fyr</title></head><body style="margin:0"><svg xmlns="http://www.w3.org/2000/svg"><title>Fyr</title><text>x</text></svg></body>', $files['1.xhtml']);
        self::assertStringContainsString('<img alt="" src="r/1.png"', $files['2.xhtml']);
        self::assertSame(["\u{FFFC}", "\u{FFFC}"], array_map(self::textOf(...), [$files['1.xhtml'], $files['2.xhtml']]));
    }

    /** What the lists of the reader let through is looked at here without them. */
    public function testNothingOfAHostileBookCanRunOrOpenAnotherAddress(): void
    {
        $path = sys_get_temp_dir() . '/baander-hostile-' . bin2hex(random_bytes(8)) . '.epub';
        HostileBook::write($path);
        $archive = new ZipArchive();
        $archive->open($path);
        $contents = [];
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $contents[(string) $archive->getNameIndex($index)] = (string) $archive->getFromIndex($index);
        }
        $archive->close();
        unlink($path);
        $this->book = new UnpackedBook($contents);

        $files = $this->book->prepare();

        self::assertCount(6, $this->book->read()->sections);
        foreach ($files as $name => $file) {
            if (str_ends_with($name, '.css')) {
                self::assertHarmlessStyle($file, $name);
                continue;
            }
            $document = XMLDocument::createFromString($file);
            self::assertNull($document->doctype);
            self::assertSame(0, new XPath($document)->query('//processing-instruction()|//comment()')->length, $name);
            foreach (new XPath($document)->query('//*') as $element) {
                self::assertInstanceOf(Element::class, $element);
                self::assertHarmless($element, $name);
            }
        }
        foreach (['1', '2', '3', '4', '5'] as $section) {
            self::assertStringStartsWith(HostileBook::TEXT, self::textOf($files[$section . '.xhtml']));
        }
    }

    private static function assertHarmless(Element $element, string $file): void
    {
        self::assertNotContains(strtolower($element->localName), [
            'script', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'base', 'meta', 'video', 'audio', 'source', 'template', 'frame', 'applet', 'handler', 'include',
        ], $file);
        self::assertContains($element->namespaceURI, [CharacterCount::XHTML, CharacterCount::SVG, CharacterCount::MATHML], $file);
        if ($element->localName === 'style') {
            self::assertHarmlessStyle($element->textContent ?? '', $file);
        }
        foreach ($element->attributes as $attribute) {
            $isNamespace = $attribute->namespaceURI === 'http://www.w3.org/2000/xmlns/';
            self::assertDoesNotMatchRegularExpression('/^on/i', $attribute->localName, $file);
            if ($isNamespace || $attribute->localName === 'data-outside') {
                continue;
            }
            if ($attribute->localName === 'src' || $attribute->localName === 'href') {
                self::assertMatchesRegularExpression('~^(?:(?:\.\./)?[rs]/\d+\.[a-z0-9]+|(?:\d+\.xhtml)?(?:#.+)?)$~D', $attribute->value, $file);
            } else {
                self::assertDoesNotMatchRegularExpression('~outside\.baander\.app|javascript:~i', $attribute->value, $file . ' ' . $attribute->name);
            }
        }
    }

    private static function assertHarmlessStyle(string $css, string $file): void
    {
        // A text is no address where nothing reads it as one.
        $css = (string) preg_replace('/(?<!url\()"[^"]*"/', '""', $css);
        self::assertDoesNotMatchRegularExpression('~outside\.baander\.app|@import|image-set|\bsrc\(|\\\\~i', $css, $file);
        preg_match_all('/url\(([^)]*)\)/i', $css, $addresses);
        foreach ($addresses[1] as $address) {
            self::assertMatchesRegularExpression('~^"(?:(?:\.\./)?r/\d+\.[a-z0-9]+|#[^"]+)"$~D', $address, $file);
        }
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array<string, string>
     */
    private function prepare(string $body, string $head = '', array $extra = []): array
    {
        $this->book = new UnpackedBook([
            'OEBPS/book.opf' => SampleBook::package(['1.xhtml' => self::XHTML, '2.xhtml' => self::XHTML], ['1.xhtml', '2.xhtml'], '<dc:language>da</dc:language>'),
            'OEBPS/1.xhtml' => SampleBook::section($body, $head),
            'OEBPS/2.xhtml' => SampleBook::section('<p id="nød">y</p>'),
            'OEBPS/a.png' => self::PNG,
            ...$extra,
        ]);

        return $this->book->prepare();
    }

    private static function textOf(string $xhtml): string
    {
        $body = XMLDocument::createFromString($xhtml)->getElementsByTagName('body')->item(0);
        self::assertNotNull($body);

        return CharacterCount::of($body)->contents();
    }
}
