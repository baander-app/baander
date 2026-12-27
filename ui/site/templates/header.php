<?php declare(strict_types=1);
$menu = $site['menu'];
$markCurrent = static fn (?string $mark): string => $mark === null ? '' : ' aria-current="' . $mark . '"';
$menuGroups = static function (array $panel) use ($escape, $markCurrent): void {
    foreach ($panel['groups'] as $group): ?>
      <div class="menu-group">
        <?php if ($group['title'] !== null): ?>
          <p class="menu-group-title"><?= $escape($group['title']) ?></p>
        <?php endif; ?>
        <ul>
          <?php foreach ($group['entries'] as $entry): ?>
            <li class="menu-entry">
              <a href="<?= $escape($entry['url']) ?>"<?= $markCurrent($entry['current']) ?>><?= $escape($entry['title']) ?></a>
              <?php if ($entry['description'] !== null): ?>
                <span class="menu-entry-description"><?= $escape($entry['description']) ?></span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endforeach;
};
// The menu script shows the button while the panel has more below its lower edge. It is for a pointer:
// the keyboard and a screen reader reach every entry without it.
$menuEnd = '<span class="menu-end" data-menu-end></span><button class="menu-more" type="button" tabindex="-1" aria-hidden="true" data-menu-more>More below ' . $arrow('down') . '</button>';
?>
<header class="site-header">
  <div class="header-inner">
    <a class="brand" href="/" aria-label="Bånder home"><img src="/assets/site/logo.svg" width="32" height="32" alt=""><span>Bånder</span></a>
    <nav aria-label="Main navigation">
      <?php foreach ($menu['panels'] as $panel): ?>
        <details class="menu-panel" name="site-menu" data-site-menu>
          <summary<?= $panel['current'] ? ' aria-current="true"' : '' ?>><?= $escape($panel['title']) ?></summary>
          <div class="menu-panel-body menu-panel-<?= $escape(strtolower($panel['title'])) ?>"><div class="menu-groups"><?php $menuGroups($panel); ?></div><?= $menuEnd ?></div>
        </details>
      <?php endforeach; ?>
      <a class="menu-source" href="<?= $escape($site['repositoryUrl']) ?>">Source <?= $arrow('out') ?></a>
      <details class="menu-phone" name="site-menu" data-site-menu>
        <summary<?= array_any($menu['panels'], static fn (array $panel): bool => $panel['current']) ? ' aria-current="true"' : '' ?>>Menu</summary>
        <div class="menu-panel-body">
          <?php // On a phone the way to the installation comes before the tour. ?>
          <?php foreach (array_reverse($menu['panels']) as $panel): ?>
            <div class="menu-section">
              <p class="menu-section-title"><?= $escape($panel['title']) ?></p>
              <?php $menuGroups($panel); ?>
            </div>
          <?php endforeach; ?>
          <div class="menu-section menu-phone-end">
            <button type="button" data-appearance-switch>Switch between light and dark</button>
            <a href="<?= $escape($site['repositoryUrl']) ?>">Source <?= $arrow('out') ?></a>
          </div>
          <?= $menuEnd ?>
        </div>
      </details>
    </nav>
    <div class="header-actions">
      <button class="header-icon" type="button" data-search-open aria-label="Search" aria-haspopup="dialog">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
      </button>
      <button class="header-icon theme-toggle" type="button" data-appearance-toggle aria-label="Switch between light and dark mode">
        <svg class="theme-icon-sun" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5"/></svg>
        <svg class="theme-icon-moon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.5 13.5A8.5 8.5 0 0 1 10.5 3a8.5 8.5 0 1 0 10 10.5Z"/></svg>
      </button>
      <a class="button header-install" href="<?= $escape($menu['install']) ?>">Install</a>
    </div>
  </div>
</header>
<span id="header-end" hidden></span>
<dialog class="search-dialog" aria-labelledby="manual-search-label" data-search-dialog>
  <section id="manual-search" aria-labelledby="manual-search-label">
    <div class="search-head">
      <label id="manual-search-label" for="manual-search-input">Search Bånder</label>
      <button class="search-close" type="button" data-search-close>Close</button>
    </div>
    <input id="manual-search-input" type="search" placeholder="Find a feature, a task or a setting" autocomplete="off" spellcheck="false" aria-describedby="manual-search-status" aria-controls="manual-search-results" autofocus>
    <p id="manual-search-status" role="status" aria-live="polite">Search the features and both manuals.</p>
    <ol id="manual-search-results" hidden></ol>
  </section>
</dialog>
