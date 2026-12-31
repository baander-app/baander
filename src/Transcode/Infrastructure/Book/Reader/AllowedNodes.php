<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/**
 * What a section may hold. Everything that is not named here is left out: an unknown element gives its
 * contents to its parent, and what could run, open an address or take input goes with its contents.
 *
 * `name`, `form` and the like are missing on purpose, because a browser gives a document a property for some
 * of them.
 */
final class AllowedNodes
{
    public const string EPUB = 'http://www.idpf.org/2007/ops';
    public const string XLINK = 'http://www.w3.org/1999/xlink';
    public const string XML = 'http://www.w3.org/XML/1998/namespace';

    /** Elements that begin and end a block when no style says otherwise. */
    private const string BLOCKS = 'address article aside blockquote caption center dd details dir div dl dt figcaption figure footer form h1 h2 h3 h4 h5 h6 '
        . 'header hgroup hr li main menu nav ol p pre search section summary table tbody td tfoot th thead tr ul body';

    private const string INLINE = 'a abbr acronym area b bdi bdo big br cite code col colgroup data del dfn em font i img ins kbd map mark q rb rp rt rtc ruby s samp small '
        . 'span strike strong sub sup time tt u var wbr';

    /** Elements of HTML that go with what is in them. */
    private const string REMOVED = 'script style link meta base title head template input select textarea datalist progress meter keygen param source track frame frameset';

    /** Elements that stay as another one, because a form is none here. */
    private const array REPLACED = ['form' => 'div', 'fieldset' => 'div', 'legend' => 'div', 'label' => 'span', 'button' => 'span', 'output' => 'span'];

    private const string VOID = 'area br col hr img wbr';

    private const string DRAWING = 'svg g defs symbol use title desc path rect circle ellipse line polyline polygon text tspan textPath image a switch foreignObject view style '
        . 'linearGradient radialGradient stop pattern clipPath mask marker animate animateMotion animateTransform set '
        . 'filter feBlend feColorMatrix feComponentTransfer feComposite feConvolveMatrix feDiffuseLighting feDisplacementMap feDistantLight feDropShadow feFlood feFuncA feFuncB '
        . 'feFuncG feFuncR feGaussianBlur feImage feMerge feMergeNode feMorphology feOffset fePointLight feSpecularLighting feSpotLight feTile feTurbulence';

    private const string DRAWING_REMOVED = 'script metadata handler listener audio video iframe canvas discard mpath';

    private const string FORMULA = 'math menclose merror mfenced mfrac mi mmultiscripts mn mo mover mpadded mphantom mprescripts mroot mrow ms mspace msqrt mstyle msub msubsup msup '
        . 'mtable mtd mtext mtr munder munderover mlabeledtr none semantics';

    private const string FORMULA_REMOVED = 'annotation annotation-xml mglyph';

    /** `aria-` attributes are allowed as well. */
    private const string COMMON = 'id class title lang dir role hidden';

    private const string ATTRIBUTES = 'abbr align alink alt axis bgcolor border cellpadding cellspacing char charoff clear color colspan compact coords datetime face frame headers height '
        . 'hspace link noshade nowrap open reversed rowspan rules scope shape size span start summary text type usemap valign value vlink vspace width';

    private const string DRAWING_ATTRIBUTES = 'accumulate additive amplitude attributeName attributeType azimuth baseFrequency begin bias by calcMode clipPathUnits cx cy d diffuseConstant divisor dur '
        . 'dx dy edgeMode elevation end exponent filterUnits from fr fx fy gradientTransform gradientUnits height in in2 intercept k1 k2 k3 k4 kernelMatrix kernelUnitLength keyPoints '
        . 'keySplines keyTimes lengthAdjust limitingConeAngle markerHeight markerUnits markerWidth maskContentUnits maskUnits max media method min mode numOctaves offset operator order '
        . 'orient origin path pathLength patternContentUnits patternTransform patternUnits points pointsAtX pointsAtY pointsAtZ preserveAlpha preserveAspectRatio primitiveUnits r radius '
        . 'refX refY repeatCount repeatDur requiredExtensions requiredFeatures restart result rotate rx ry scale seed slope spacing specularConstant specularExponent spreadMethod startOffset '
        . 'stdDeviation stitchTiles surfaceScale systemLanguage tableValues targetX targetY textLength to type values version viewBox width x x1 x2 xChannelSelector y y1 y2 '
        . 'yChannelSelector z zoomAndPan';

    /** A browser reads these as the property of the same name, in which an address can stand. */
    private const string PROPERTIES = 'alignment-baseline baseline-shift clip clip-path clip-rule color color-interpolation color-interpolation-filters cursor direction display '
        . 'dominant-baseline fill fill-opacity fill-rule filter flood-color flood-opacity font-family font-size font-size-adjust font-stretch font-style font-variant font-weight '
        . 'glyph-orientation-horizontal glyph-orientation-vertical image-rendering letter-spacing lighting-color marker marker-end marker-mid marker-start mask mask-type opacity overflow '
        . 'paint-order pointer-events shape-rendering stop-color stop-opacity stroke stroke-dasharray stroke-dashoffset stroke-linecap stroke-linejoin stroke-miterlimit stroke-opacity '
        . 'stroke-width text-anchor text-decoration text-rendering transform transform-origin unicode-bidi vector-effect visibility word-spacing writing-mode';

    /** Attributes of an animation that can name a value of what it changes. */
    private const string ANIMATED_VALUES = 'from to by values';

    private const string FORMULA_ATTRIBUTES = 'accent accentunder align bevelled close columnalign columnlines columnspacing columnspan denomalign depth display displaystyle fence form '
        . 'frame framespacing equalcolumns equalrows height intent arg largeop linethickness lquote lspace mathbackground mathcolor mathsize mathvariant maxsize minlabelspacing minsize '
        . 'movablelimits notation numalign open rowalign rowlines rowspacing rowspan rquote rspace scriptlevel separator separators side stretchy subscriptshift superscriptshift '
        . 'symmetric voffset width alttext';

    private const string ANIMATIONS = 'animate animateMotion animateTransform set';

    /** @var array<string, array<string, true>> */
    private static array $sets = [];

    /**
     * The name under which an element stays, or what else becomes of it.
     *
     * @return string|bool false when it goes with its contents, true when its contents stay without it
     */
    public static function element(?string $namespace, string $name): string|bool
    {
        [$allowed, $removed] = match ($namespace) {
            CharacterCount::XHTML => [self::BLOCKS . ' ' . self::INLINE, self::REMOVED],
            CharacterCount::SVG => [self::DRAWING, self::DRAWING_REMOVED],
            CharacterCount::MATHML => [self::FORMULA, self::FORMULA_REMOVED],
            default => ['', ''],
        };

        return match (true) {
            $namespace === CharacterCount::XHTML && isset(self::REPLACED[$name]) => self::REPLACED[$name],
            $namespace === CharacterCount::XHTML && $name === 'body' => true,
            self::has($allowed, $name) => $name,
            default => !self::has($removed, $name),
        };
    }

    public static function isBlock(string $name): bool
    {
        return self::has(self::BLOCKS, $name);
    }

    /** Whether HTML writes the element without an end. */
    public static function isVoid(string $name): bool
    {
        return self::has(self::VOID, $name);
    }

    public static function isAnimation(string $name): bool
    {
        return self::has(self::ANIMATIONS, $name);
    }

    /** Whether an attribute stays as it is. Addresses, styles, properties and animated values are looked at before. */
    public static function attribute(?string $namespace, string $name): bool
    {
        return self::has(self::COMMON, $name) || preg_match('/^aria-[a-z]+$/D', $name) === 1 || self::has(match ($namespace) {
            CharacterCount::XHTML => self::ATTRIBUTES,
            CharacterCount::SVG => self::DRAWING_ATTRIBUTES,
            CharacterCount::MATHML => self::FORMULA_ATTRIBUTES,
            default => '',
        }, $name);
    }

    public static function isProperty(string $name): bool
    {
        return self::has(self::PROPERTIES, $name);
    }

    public static function isAnimatedValue(string $name): bool
    {
        return self::has(self::ANIMATED_VALUES, $name);
    }

    /** An animation can change every attribute but one that holds an address or a style. */
    public static function isAnimatable(string $attribute): bool
    {
        return self::isProperty($attribute) || self::has(self::DRAWING_ATTRIBUTES, $attribute);
    }

    private static function has(string $list, string $name): bool
    {
        self::$sets[$list] ??= array_fill_keys(explode(' ', $list), true);

        return isset(self::$sets[$list][$name]);
    }
}
