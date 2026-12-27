<?php declare(strict_types=1);
// One picture of the application, $screenshot: a name and an alternative text. A picture below the
// first view adds 'loading' => 'lazy', and one that stands beside text adds 'place' => 'side'.
//
// The sources differ by appearance and by the width of the page, so a browser downloads one file. A
// light source keeps its condition on the width in data-light-when, from which appearance.js writes
// the media of a visitor who chose an appearance.
$picture = $site['screenshots'][$screenshot['name']]
    ?? throw new RuntimeException('The picture "' . $screenshot['name'] . '" has no capture record.');
$side = ($screenshot['place'] ?? 'full') === 'side';
$lazy = ($screenshot['loading'] ?? '') === 'lazy';
$widest = $picture['full']['dark']['width'];
// A lazy picture is laid out before it loads, so a browser that can measures its place itself.
$sizes = ($lazy ? 'auto, ' : '') . '(max-width: 640px) calc(100vw - 48px), '
    . ($side ? 'min(calc(50vw - 48px), 536px, ' . $widest . 'px)' : 'min(calc(100vw - 64px), ' . $widest . 'px)');
// Below 994 px the 11 px text of a whole window would shrink under 9 px, and beside text a picture has half the page.
// A picture wider than the space beside text can carry shows its phone crop there on every page.
$narrow = $side ? ['phone' => $widest > 600 ? 'all' : '(max-width: 993px)'] : ['phone' => '(max-width: 640px)', 'tablet' => '(max-width: 993px)'];
$sources = [];
foreach ([...$narrow, 'full' => ''] as $view => $when) {
    foreach (['light', 'dark'] as $appearance) {
        $file = $picture[$view][$appearance] ?? null;
        if ($file !== null && ($view !== 'full' || $appearance === 'light')) {
            $sources[] = ['light' => $appearance === 'light', 'when' => $when, 'file' => $file];
        }
    }
}
['full' => ['dark' => $fallback]] = $picture;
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
