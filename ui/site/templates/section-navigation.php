<?php declare(strict_types=1);

return static function (array $sections, Closure $escape, bool $desktop = false): void {
    if ($sections === []) {
        return;
    }
    ?>
    <nav class="section-navigation section-navigation-<?= $desktop ? 'desktop' : 'inline' ?>" aria-label="On this page">
      <?php if ($desktop): ?><p class="section-navigation-title">On this page</p><?php endif; ?>
      <ul>
        <?php foreach ($sections as $section): ?>
          <li><a href="#<?= $escape($section['id']) ?>"><?= $escape($section['title']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <?php
};
