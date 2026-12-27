<?php declare(strict_types=1);
// One picture of the application, $screenshot: a name and an alternative text. A picture below the
// first view adds 'loading' => 'lazy', and one that stands beside text adds 'place' => 'side'. In the
// site's menu, 'place' => 'menu', a picture is so narrow that only its phone crop is readable.
//
// The sources differ by appearance and by the width of the page, so a browser downloads one file. A
// light source keeps its condition on the width in data-light-when, from which appearance.js writes
// the media of a visitor who chose an appearance.
$picture = $site['screenshots'][$screenshot['name']]
    ?? throw new RuntimeException('The picture "' . $screenshot['name'] . '" has no capture record.');
$place = $screenshot['place'] ?? 'full';
$lazy = ($screenshot['loading'] ?? '') === 'lazy';
$widest = $picture['full']['dark']['width'];
// A lazy picture is laid out before it loads, so a browser that can measures its place itself.
$sizes = ($lazy ? 'auto, ' : '') . match ($place) {
    'menu' => '320px',
    'side' => '(max-width: 640px) calc(100vw - 48px), min(calc(50vw - 48px), 536px, ' . $widest . 'px)',
    default => '(max-width: 640px) calc(100vw - 48px), min(calc(100vw - 64px), ' . $widest . 'px)',
};
// Below 994 px the 11 px text of a whole window would shrink under 9 px, and beside text a picture has half the page.
// A picture wider than the space beside text can carry shows its phone crop there on every page.
$narrow = match ($place) {
    'menu' => [],
    'side' => ['phone' => $widest > 600 ? 'all' : '(max-width: 993px)'],
    default => ['phone' => '(max-width: 640px)', 'tablet' => '(max-width: 993px)'],
};
$rest = $place === 'menu' && $picture['phone'] !== null ? 'phone' : 'full';
$sources = [];
foreach ([...$narrow, $rest => ''] as $view => $when) {
    foreach (['light', 'dark'] as $appearance) {
        $file = $picture[$view][$appearance] ?? null;
        if ($file !== null && ($view !== $rest || $appearance === 'light')) {
            $sources[] = ['light' => $appearance === 'light', 'when' => $when, 'file' => $file];
        }
    }
}
$fallback = $picture[$rest]['dark'];
?>
<picture>
  <?php foreach ($sources as ['light' => $light, 'when' => $when, 'file' => $file]): ?>
    <source
      <?php if ($light): ?>data-light-when="<?= $escape($when) ?>"<?php endif; ?>
      media="<?= $escape(implode(' and ', array_filter([$when, $light ? '(prefers-color-scheme: light)' : '']))) ?>"
      srcset="<?= $escape($file['srcset']) ?>"
      sizes="<?= $escape($sizes) ?>"
      width="<?= $file['width'] ?>"
      height="<?= $file['height'] ?>"
    >
  <?php endforeach; ?>
  <img
    src="<?= $escape($fallback['src']) ?>"
    srcset="<?= $escape($fallback['srcset']) ?>"
    sizes="<?= $escape($sizes) ?>"
    width="<?= $fallback['width'] ?>"
    height="<?= $fallback['height'] ?>"
    <?= $lazy ? 'loading="lazy"' : 'fetchpriority="high"' ?>
    alt="<?= $escape($screenshot['alt']) ?>"
  >
</picture>
