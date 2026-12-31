<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Rewrites the lengths of a style so that they follow the size of the text and of the page that a client sets. */
#[Exclude]
final readonly class StyleLengths
{
    private const float ROOT_PIXELS = 16.0;

    private const array PIXELS = ['px' => 1.0, 'pt' => 96 / 72, 'pc' => 16.0, 'in' => 96.0, 'cm' => 96 / 2.54, 'mm' => 96 / 25.4, 'q' => 96 / 101.6];

    /** The sizes that a browser gives these names, whatever the size of the root is. */
    private const array NAMED_PIXELS = [
        'xx-small' => 9.0, 'x-small' => 10.0, 'small' => 13.0, 'medium' => 16.0, 'large' => 18.0, 'x-large' => 24.0, 'xx-large' => 32.0, 'xxx-large' => 48.0,
    ];

    private const string WIDTH = 'var(--book-width)';
    private const string HEIGHT = 'var(--book-height)';

    private const array PAGE = [
        'vw' => self::WIDTH, 'vi' => self::WIDTH, 'vh' => self::HEIGHT, 'vb' => self::HEIGHT,
        'vmin' => 'min(' . self::WIDTH . ', ' . self::HEIGHT . ')', 'vmax' => 'max(' . self::WIDTH . ', ' . self::HEIGHT . ')',
    ];

    /**
     * @param float $root      the size that the publisher gives the root, as a multiple of 16 pixels
     * @param bool  $isDrawing whether the lengths are those of a drawing, which grows and shrinks as a whole
     */
    public function __construct(public float $root = 1.0, public bool $isDrawing = false)
    {
    }

    /** @param bool $isTextSize whether the length is the size of the text or of a line */
    public function dimension(StyleToken $token, bool $isTextSize): string
    {
        $unit = strtolower($token->unit);
        $page = self::PAGE[preg_replace('/^[sld](?=v)/', '', $unit)] ?? null;

        return match (true) {
            $this->isDrawing => $token->css(),
            $page !== null => 'calc(' . $token->value . ' * ' . $page . ')',
            $isTextSize && isset(self::PIXELS[$unit]) => self::number((float) $token->value * self::PIXELS[$unit] / self::ROOT_PIXELS) . 'rem',
            $unit === 'rem' && $this->root !== 1.0 => self::number((float) $token->value * $this->root) . 'rem',
            default => $token->css(),
        };
    }

    /** A size that the body measures against the root. */
    public function ofRoot(StyleToken $token): string
    {
        return $token->kind === StyleTokenKind::Percentage
            ? self::number((float) $token->value * $this->root) . '%'
            : self::number((float) $token->value * $this->root) . $token->unit;
    }

    public static function named(string $size): ?string
    {
        $pixels = self::NAMED_PIXELS[strtolower($size)] ?? null;

        return $pixels === null ? null : self::number($pixels / self::ROOT_PIXELS) . 'rem';
    }

    /** The size of the root as a multiple of 16 pixels; null for one that depends on the window or on more. */
    public static function multiple(StyleToken $token): ?float
    {
        $unit = strtolower($token->unit);
        $multiple = match (true) {
            $token->kind === StyleTokenKind::Percentage => (float) $token->value / 100,
            $token->kind === StyleTokenKind::Ident => (self::NAMED_PIXELS[strtolower($token->value)] ?? 0.0) / self::ROOT_PIXELS,
            $token->kind !== StyleTokenKind::Dimension => 0.0,
            $unit === 'em', $unit === 'rem' => (float) $token->value,
            default => (float) $token->value * (self::PIXELS[$unit] ?? 0.0) / self::ROOT_PIXELS,
        };

        return $multiple > 0.0 ? $multiple : null;
    }

    public static function number(float $number): string
    {
        $digits = rtrim(sprintf('%.5F', $number), '0');

        return rtrim($digits, '.');
    }
}
