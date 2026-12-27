<?php declare(strict_types=1);

// The list of a page's sections, twice: as a column beside a wide page, and as the bar that stays
// under the header of a narrower one. The stylesheet shows one of them.
return static function (array $sections, Closure $escape, bool $desktop = false): void {
    if ($sections === []) {
        return;
    }
    $list = static function (array $sections) use (&$list, $escape): void { ?>
      <ul>
        <?php foreach ($sections as $section): ?>
          <li><a href="#<?= $escape($section['id']) ?>"><?= $escape($section['title']) ?></a><?php if (($section['children'] ?? []) !== []) {
              $list($section['children']);
          } ?></li>
        <?php endforeach; ?>
      </ul>
    <?php };
    if ($desktop): ?>
      <nav class="section-navigation section-navigation-desktop" aria-label="On this page">
        <p class="section-navigation-title">On this page</p>
        <?php $list($sections); ?>
      </nav>
    <?php else: ?>
      <details class="section-bar" data-section-bar data-pagefind-ignore="all">
        <summary class="disclosure"><span class="section-bar-label">On this page</span><span class="section-bar-current" data-current-section></span></summary>
        <nav class="section-navigation" aria-label="On this page">
          <?php $list($sections); ?>
        </nav>
      </details>
    <?php endif;
};
