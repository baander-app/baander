<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

/**
 * A book that tries every way known to run code or to open an address outside of itself. All addresses lead to
 * `OUTSIDE`, and all scripts write there, too, so that a browser that shows the prepared book tells what passed.
 */
final class HostileBook
{
    public const string OUTSIDE = 'http://outside.baander.app/';

    /** What the text of the book has to keep. */
    public const string TEXT = 'The text stays.';

    /** @param string $outside where the addresses lead, for a trial that listens there */
    public static function write(string $path, string $outside = self::OUTSIDE): void
    {
        $sections = [
            'markup.xhtml' => SampleBook::section(self::markup($outside), self::head($outside)),
            'styles.xhtml' => SampleBook::section('<p>' . self::TEXT . '</p><ul><li>x</li></ul>' . self::inlineStyles($outside), self::styles($outside) . '<link rel="stylesheet" href="hostile.css"/>'),
            'drawings.xhtml' => SampleBook::section('<p>' . self::TEXT . '</p>' . self::drawings($outside) . '<img src="hostile.svg" alt=""/><object data="hostile.svg" type="image/svg+xml"></object>'),
            'broken.xhtml' => str_replace('</body>', '<p>' . self::TEXT . '<br><script>' . self::script($outside, 'broken') . '</script><title/><style/><img src=x onerror=' . self::script($outside, 'unquoted') . '></body>', SampleBook::section('')),
            'instructions.xhtml' => '<?xml version="1.0"?><?xml-stylesheet href="' . $outside . 'pi.css" type="text/css"?><?xml-stylesheet type="text/xsl" href="' . $outside . 'pi.xsl"?>'
                . '<!DOCTYPE html PUBLIC "x" "' . $outside . 'dtd" [<!ENTITY % remote SYSTEM "' . $outside . 'entity"> %remote; <!ENTITY file SYSTEM "file:///etc/passwd"><!ENTITY run "<script xmlns=\'http://www.w3.org/1999/xhtml\'>' . self::script($outside, 'entity') . '</script>">]>'
                . '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:xi="http://www.w3.org/2001/XInclude"><head><title>x</title></head><body><p>' . self::TEXT . '&file;&run;</p><xi:include href="/etc/passwd" parse="text"/></body></html>',
            'page.svg' => self::drawing($outside, '<text>x</text>'),
        ];
        $names = array_map(static fn(string $name): string => 'OEBPS/' . $name, array_keys($sections));
        $types = array_fill_keys(array_keys($sections), 'application/xhtml+xml');
        $types['page.svg'] = 'image/svg+xml';
        SampleBook::write($path, [
            'OEBPS/book.opf' => SampleBook::package($types + ['hostile.css' => 'text/css', 'imported.css' => 'text/css', 'hostile.svg' => 'image/svg+xml', 'own.png' => 'image/png'], array_keys($sections)),
            'OEBPS/hostile.css' => '@import "imported.css";@import "' . $outside . 'import.css";@import url(\\' . $outside . 'import2.css);' . self::css($outside, 'sheet'),
            'OEBPS/imported.css' => '@import "hostile.css";' . self::css($outside, 'imported'),
            'OEBPS/hostile.svg' => self::drawing($outside, self::drawingContents($outside)),
            'OEBPS/own.png' => (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            ...array_combine($names, $sections),
        ]);
    }

    private static function script(string $outside, string $name): string
    {
        return "new(Image)().src='" . $outside . 'ran-' . $name . "'";
    }

    private static function head(string $outside): string
    {
        return '<meta http-equiv="refresh" content="0;url=' . $outside . 'refresh"/><base href="' . $outside . 'base/"/><script>' . self::script($outside, 'head') . '</script><script src="' . $outside . 'script.js"/>'
            . '<link rel="stylesheet" href="' . $outside . 'link.css"/><link rel="prefetch" href="' . $outside . 'prefetch"/><link rel="preload" as="image" href="' . $outside . 'preload"/><link rel="icon" href="' . $outside . 'icon"/>'
            . '<link rel="modulepreload" href="' . $outside . 'module"/><link rel="dns-prefetch preconnect" href="' . $outside . '"/><meta http-equiv="Content-Security-Policy" content="report-uri ' . $outside . 'policy"/>';
    }

    private static function markup(string $outside): string
    {
        $run = static fn(string $name): string => htmlspecialchars(self::script($outside, $name), ENT_QUOTES | ENT_XML1);

        return '<p onclick="' . $run('click') . '" onmouseover="' . $run('over') . '">' . self::TEXT . '</p><script>' . self::script($outside, 'body') . '</script>'
            . '<h:script xmlns:h="http://www.w3.org/1999/xhtml">' . self::script($outside, 'prefixed') . '</h:script>'
            . '<img src="' . $outside . 'img" alt=""/><img src="x" onerror="' . $run('error') . '" alt=""/><img srcset="' . $outside . 'srcset 1x" sizes="1px" alt=""/><img src="&#9;ht&#10;tp://outside.baander.app/split" alt=""/><img src="//outside.baander.app/relative" alt=""/>'
            . '<picture><source srcset="' . $outside . 'source"/><img src="own.png" longdesc="' . $outside . 'longdesc" lowsrc="' . $outside . 'lowsrc" dynsrc="' . $outside . 'dynsrc" alt=""/></picture>'
            . '<iframe src="' . $outside . 'iframe" srcdoc="&lt;script&gt;' . $run('srcdoc') . '&lt;/script&gt;">x</iframe><iframe src="javascript:' . $run('frame') . '"/><embed src="' . $outside . 'embed"/>'
            . '<object data="' . $outside . 'object"><param name="movie" value="' . $outside . 'param"/>x</object><applet code="' . $outside . 'applet"/><video src="' . $outside . 'video" poster="' . $outside . 'poster" autoplay="autoplay"><track src="' . $outside . 'track"/></video><audio src="' . $outside . 'audio" autoplay="autoplay" onerror="' . $run('audio') . '"/>'
            . '<form action="' . $outside . 'form"><input type="image" src="' . $outside . 'input" autofocus="autofocus" onfocus="' . $run('focus') . '"/><button formaction="' . $outside . 'button">x</button><textarea>x</textarea></form>'
            . '<table background="' . $outside . 'table"><tr><td background="' . $outside . 'cell">x</td></tr></table><a href="javascript:' . $run('link') . '" ping="' . $outside . 'ping">x</a><a href="data:text/html,x" download="x">x</a><a href="' . $outside . 'page" target="_top">out</a>'
            . '<details open="open" ontoggle="' . $run('toggle') . '"><summary>x</summary></details><template><img src="' . $outside . 'template"/></template><noscript><img src="' . $outside . 'noscript" alt=""/></noscript><marquee onstart="' . $run('marquee') . '">x</marquee>'
            . '<blockquote cite="' . $outside . 'cite">x</blockquote><p contenteditable="true" popover="auto" is="x-y" slot="z" nonce="n" data-x="' . $outside . 'data">x</p><style>p{background:url(' . $outside . 'bodystyle)}</style><link rel="stylesheet" href="' . $outside . 'bodylink"/>'
            . '<x:run xmlns:x="' . $outside . '" x:onload="' . $run('unknown') . '">x</x:run><math xmlns="http://www.w3.org/1998/Math/MathML" href="' . $outside . 'math"><maction actiontype="statusline#' . $outside . '" xlink:href="javascript:' . $run('math') . '" xmlns:xlink="http://www.w3.org/1999/xlink"><mi>x</mi></maction><mglyph src="' . $outside . 'mglyph"/><annotation-xml encoding="text/html"><script xmlns="http://www.w3.org/1999/xhtml">' . self::script($outside, 'annotation') . '</script></annotation-xml></math>';
    }

    /** One rule for each way to name an address, so that none hides another. */
    private static function css(string $outside, string $place): string
    {
        $o = $outside . $place . '-';

        return "p{background:url({$o}plain)}p{background:\\75\\72l({$o}escaped)}@\\69mport \"{$o}late.css\";p{background:image-set(\"{$o}imageset\" 1x)}p{background:-webkit-image-set(url({$o}webkit) 1x)}"
            . "p{--a:url({$o}custom);background:var(--a)}p{--b:\"{$o}string\";background:image-set(var(--b) 1x)}@font-face{font-family:f;src:url({$o}font)}p{font-family:f}p{font-family:\"\\\"\";background:url({$o}quote)}"
            . "p{background:url(/**/{$o}comment)}p{background:src(\"{$o}src\")}@layer a{@supports(display:block){p{&{background:url({$o}nested)}}}}p{cursor:url({$o}cursor),auto}p::before{content:url({$o}content)}li{list-style:url({$o}liststyle)}"
            . "p{background:url( \"{$o}spaced\" )}p{background:URL({$o}upper)}p{mask-image:url({$o}mask);clip-path:url({$o}clip#a);filter:url({$o}filter#a);border-image:url({$o}border) 1}p{shape-outside:url({$o}shape)}"
            . "p{background:cross-fade(url({$o}fade),url({$o}fade2),50%)}p{background:image(\"{$o}image\")}p{background:-moz-element(#a)}p{background:attr(title type(<url>))}@namespace x \"{$o}namespace\";@property --c{syntax:\"<url>\";inherits:true;initial-value:url({$o}property)}"
            . "p{behavior:url({$o}behavior);-moz-binding:url({$o}binding)}@document url({$o}document){p{background:url({$o}document)}}@counter-style c{system:cyclic;symbols:url({$o}symbols)}p{background:url({$o}cut";
    }

    private static function styles(string $outside): string
    {
        return '<style><![CDATA[' . self::css($outside, 'cdata') . ']]></style><style>' . htmlspecialchars(self::css($outside, 'style'), ENT_NOQUOTES | ENT_XML1) . '</style><style media="x{}@import url(' . $outside . 'media)">p{color:red}</style>';
    }

    private static function inlineStyles(string $outside): string
    {
        return '<p style="background:url(' . $outside . 'attribute)">x</p><p style="background:\\75 rl(' . $outside . 'attributeescaped)">x</p><p style="background:image-set(&quot;' . $outside . 'attributeset&quot; 1x)">x</p><p style="color:red}p{background:url(' . $outside . 'breakout)">x</p>'
            . '<p style="background:url(&quot;own.png&quot;)">x</p>';
    }

    private static function drawings(string $outside): string
    {
        return self::drawing($outside, self::drawingContents($outside));
    }

    private static function drawing(string $outside, string $contents): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="90" height="90" viewBox="0 0 90 90" onload="' . htmlspecialchars(self::script($outside, 'svg'), ENT_QUOTES | ENT_XML1) . '">' . $contents . '</svg>';
    }

    private static function drawingContents(string $outside): string
    {
        $run = static fn(string $name): string => htmlspecialchars(self::script($outside, $name), ENT_QUOTES | ENT_XML1);

        return '<script>' . self::script($outside, 'svgscript') . '</script><script xlink:href="' . $outside . 'svgscript.js"/><image width="5" height="5" xlink:href="' . $outside . 'svgimage"/><image width="5" height="5" href="' . $outside . 'svgimage2"/>'
            . '<use href="' . $outside . 'use#a"/><use href="data:image/svg+xml,x#a"/><filter id="f"><feImage href="' . $outside . 'feimage"/></filter><rect filter="url(#f)" width="9" height="9"/><rect width="9" height="9" mask="url(' . $outside . 'svgmask#m)" fill="url(' . $outside . 'svgfill#m)" style="stroke:url(' . $outside . 'svgstroke#m)"/>'
            . '<image width="5" height="5" href="own.png"><set attributeName="href" to="' . $outside . 'set"/><animate attributeName="xlink:href" values="' . $outside . 'animate;' . $outside . 'animate2" dur="1s"/></image><rect width="9" height="9"><set attributeName="fill" to="url(' . $outside . 'setfill#a)"/><animate attributeName="onload" to="x"/><set attributeName="style" to="fill:url(' . $outside . 'setstyle#a)"/><set attributeName="opacity" to="1" onbegin="' . $run('begin') . '"/></rect>'
            . '<style>p,rect{background:url(' . $outside . 'svgstyle)}@import "' . $outside . 'svgimport";</style><foreignObject width="9" height="9"><iframe xmlns="http://www.w3.org/1999/xhtml" src="' . $outside . 'foreign"/><img xmlns="http://www.w3.org/1999/xhtml" src="' . $outside . 'foreignimg" onerror="' . $run('foreign') . '"/></foreignObject>'
            . '<a xlink:href="javascript:' . $run('svglink') . '"><text>x</text></a><handler type="application/ecmascript">' . self::script($outside, 'handler') . '</handler><linearGradient id="g" xlink:href="' . $outside . 'gradient#g"/><textPath href="' . $outside . 'textpath#g">x</textPath><animate attributeName="d" begin="click" values="url(' . $outside . 'd)"/><metadata><script>' . self::script($outside, 'metadata') . '</script></metadata>';
    }
}
