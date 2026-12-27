<?php declare(strict_types=1);
$menu = $site['menu'];
$markCurrent = static fn (?string $mark): string => $mark === null ? '' : ' aria-current="' . $mark . '"';
$leavesTheSite = static fn (string $url): bool => !str_starts_with($url, '/');
$menuEntry = static function (array $entry) use ($escape, $arrow, $markCurrent, $leavesTheSite): void { ?>
  <li class="menu-entry">
    <a href="<?= $escape($entry['url']) ?>"<?= $markCurrent($entry['current']) ?>><?= $escape($entry['title']) ?><?= $leavesTheSite($entry['url']) ? ' ' . $arrow('out') : '' ?></a>
    <span class="menu-entry-line"><?= $escape($entry['description']) ?></span>
  </li>
<?php };
$menuPicture = static function () use ($menu, $site, $escape): void {
    $screenshot = [...$menu['picture'], 'place' => 'menu', 'loading' => 'lazy'];
    include __DIR__ . '/screenshot.php';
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
          <div class="menu-panel-body menu-panel-<?= $escape($panel['id']) ?>">
            <div class="menu-panel-content">
              <div class="menu-groups">
                <?php foreach ($panel['groups'] as $group): ?>
                  <?php $label = 'menu-' . $group['id']; ?>
                  <div class="menu-group">
                    <p class="menu-group-title" id="<?= $escape($label) ?>"><?php if ($group['url'] === null): ?><?= $escape($group['title']) ?><?php else: ?><a href="<?= $escape($group['url']) ?>"><?= $escape($group['title']) ?></a><?php endif; ?></p>
                    <ul aria-labelledby="<?= $escape($label) ?>">
                      <?php array_walk($group['entries'], $menuEntry); ?>
                    </ul>
                  </div>
                <?php endforeach; ?>
              </div>
              <?php if ($panel['overview'] !== null): ?>
                <div class="menu-picture"><?php $menuPicture(); ?></div>
                <ul class="menu-overview"><?php $menuEntry($panel['overview']); ?></ul>
              <?php endif; ?>
            </div>
            <?= $menuEnd ?>
          </div>
        </details>
      <?php endforeach; ?>
      <a class="menu-source" href="<?= $escape($site['repositoryUrl']) ?>">Source code <?= $arrow('out') ?></a>
      <details class="menu-phone" name="site-menu" data-site-menu>
        <summary>Menu</summary>
        <div class="menu-panel-body">
          <?php foreach ($menu['panels'] as $position => $panel): ?>
            <?php // The answer to an invitation stands open to view, after the first panel's folds. ?>
            <?php if ($position === 1): ?>
              <ul class="menu-section"><?php $menuEntry($menu['apart']); ?></ul>
            <?php endif; ?>
            <div class="menu-section">
              <h2 class="menu-section-title"><?= $escape($panel['title']) ?></h2>
              <?php foreach ($panel['groups'] as $group): ?>
                <?php $label = 'phone-' . $group['id']; ?>
                <details class="menu-fold"<?= $group['open'] ? ' open' : '' ?>>
                  <summary id="<?= $escape($label) ?>"><?= $escape($group['title']) ?></summary>
                  <ul aria-labelledby="<?= $escape($label) ?>">
                    <?php foreach ($group['entries'] as $entry): ?>
                      <?php if ($entry['phone'] === null) {
                          $menuEntry($entry);
                      } ?>
                    <?php endforeach; ?>
                  </ul>
                </details>
              <?php endforeach; ?>
              <?php if ($panel['overview'] !== null): ?>
                <ul><?php $menuEntry($panel['overview']); ?></ul>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
          <div class="menu-section menu-phone-end">
            <button type="button" data-appearance-switch>Switch between light and dark mode</button>
          </div>
          <?= $menuEnd ?>
        </div>
      </details>
    </nav>
    <div class="header-actions">
      <button class="header-icon header-search" type="button" data-search-open aria-label="Search" aria-haspopup="dialog" aria-keyshortcuts="/ Control+K Meta+K" title="Search">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
        <span class="header-search-word">Search</span><span class="search-key" aria-hidden="true">/</span>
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
<?php
// On a page of a manual the search starts in that manual; elsewhere it covers the whole site.
$searchScope = ['operator' => 'Operator manual', 'developer' => 'Developer guide'][$page['guide'] ?? ''] ?? null;
?>
<dialog class="search-dialog" aria-label="Search" data-search-dialog>
  <section id="manual-search"<?= $searchScope === null ? '' : ' data-search-scope="' . $escape($page['guide']) . '"' ?>>
    <div class="search-head">
      <label class="visually-hidden" for="manual-search-input">Search Bånder</label>
      <input id="manual-search-input" type="search" placeholder="Find a feature, a task or a setting" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="go" aria-describedby="manual-search-status" aria-controls="manual-search-results" autofocus>
      <?php if ($searchScope !== null): ?>
        <div class="search-scope" role="group" aria-label="Search in">
          <button type="button" data-search-in="<?= $escape($page['guide']) ?>" aria-pressed="true"><?= $searchScope ?></button>
          <button type="button" data-search-in="" aria-pressed="false">Whole site</button>
        </div>
      <?php endif; ?>
      <button class="search-close" type="button" data-search-close>Close</button>
    </div>
    <div class="search-body" data-search-body>
      <p id="manual-search-status" role="status" aria-live="polite">Searches the <?= $searchScope === null ? 'whole site' : lcfirst($searchScope) ?>.</p>
      <ol id="manual-search-results" hidden></ol>
      <button class="search-step" type="button" data-search-more hidden>Show more</button>
      <button class="search-step" type="button" data-search-widen hidden>Search the whole site</button>
      <button class="search-step" type="button" data-search-retry hidden>Try again</button>
      <ul class="search-help" data-search-help hidden>
        <li><a href="/docs/operator-guide/getting-started/system-requirements/">What you need <?= $arrow() ?></a></li>
        <li><a href="/docs/operator-guide/">Operator manual <?= $arrow() ?></a></li>
        <li><a href="/features/">All features <?= $arrow() ?></a></li>
        <li><a href="<?= $escape($site['repositoryUrl']) ?>/issues">Report a problem <?= $arrow('out') ?></a></li>
      </ul>
    </div>
  </section>
</dialog>
