<?php declare(strict_types=1);
// One page of the design system section. The page's body comes from design-system/<slug>.php, which
// receives $section, $borrowed and $swatch besides the variables every template has.
$section = $data['designSystem'];
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
/** A section borrowed from a design document, under its own heading. */
$borrowed = static function (string $id) use ($section, $escape): string {
    $part = $section['borrowed'][$id] ?? throw new RuntimeException('The design system page ' . $section['slug'] . ' borrows no section ' . $id . '.');

    return '<section class="ds-borrowed" aria-labelledby="' . $escape($id) . '"><h2 id="' . $escape($id) . '">' . $escape($part['title']) . '</h2>'
        . $part['html'] . '</section>';
};
/** A color shown as a swatch beside its code; the code carries the value. */
$swatch = static fn (string $color): string => '<span class="ds-swatch" style="--swatch: ' . $escape($color) . '" aria-hidden="true"></span><code>' . $escape($color) . '</code>';
?>
<div class="manual-layout design-system">
  <aside class="chapter-sidebar" aria-label="Design system pages">
    <?php
    $searchLabel = 'Search';
    include __DIR__ . '/sidebar-search.php';
    ?>
    <details class="chapter-navigation" open><?= $foldedWhenNarrow ?>
      <summary class="disclosure"><span>Design system</span></summary>
      <nav aria-label="Design system">
        <ul class="chapter-list">
          <?php foreach ($section['navigation'] as $link): ?>
            <li><a href="<?= $escape($link['url']) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>><?= $escape($link['title']) ?></a></li>
          <?php endforeach; ?>
        </ul>
        <ul class="chapter-list chapter-others">
          <?php foreach ($section['related'] as $link): ?>
            <li><a href="<?= $escape($link['url']) ?>"><?= $escape($link['title']) ?> <?= $arrow() ?></a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
    </details>
  </aside>
  <main id="main" class="manual-main">
    <?php include __DIR__ . '/breadcrumb.php'; ?>
    <article class="manual-article ds-article" data-pagefind-body data-pagefind-filter="part:design">
      <span class="visually-hidden" data-pagefind-meta="label" data-pagefind-ignore>Design system</span>
      <h1><?= $escape($section['title']) ?></h1>
      <p class="ds-opening"><?= $section['opening'] ?></p>
      <?php include __DIR__ . '/design-system/' . $section['slug'] . '.php'; ?>
    </article>
  </main>
</div>
<?php include __DIR__ . '/footer.php'; ?>
