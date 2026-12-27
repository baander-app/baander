<?php declare(strict_types=1);
$sections = array_filter($page['headings'], static fn (array $heading): bool => $heading['level'] === 2);
$renderSectionNavigation = require __DIR__ . '/section-navigation.php';
// The page opens with its title; the list of its sections follows it.
[$opening, $body] = str_contains($page['html'], '</h1>') ? explode('</h1>', $page['html'], 2) : ['', $page['html']];
$opening .= $opening === '' ? '' : '</h1>';
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<div class="manual-layout<?= $sections === [] ? '' : ' manual-layout-sections' ?>">
  <aside class="chapter-sidebar" aria-label="Manual navigation">
    <button class="sidebar-search" type="button" data-search-open aria-haspopup="dialog">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
      Search the manuals
    </button>
    <details class="chapter-navigation" open><?= $closedOnPhones ?>
      <summary>Manual chapters</summary>
      <nav aria-label="Manual chapters">
        <?php foreach (['operator' => 'Operator manual', 'developer' => 'Developer guide'] as $guide => $label): ?>
          <div class="chapter-group">
            <p class="chapter-group-title"><?= $label ?></p>
            <ul>
              <?php foreach ($navigation[$guide] as $chapter): ?>
                <?php if (isset($chapter['children'])): ?>
                  <?php $inChapter = in_array($page['url'], [$chapter['url'], ...array_column($chapter['children'], 'url')], true); ?>
                  <li class="chapter-fold">
                    <details<?= $inChapter ? ' open' : '' ?>>
                      <summary><?= $escape($chapter['title']) ?></summary>
                      <ul>
                        <li><a href="<?= $escape($chapter['url']) ?>"<?= $chapter['url'] === $page['url'] ? ' aria-current="page"' : '' ?>>Overview</a></li>
                        <?php
                        $groups = [];
                        foreach ($chapter['children'] as $child) {
                            $label = $child['group'] ?? null;
                            if ($groups === [] || end($groups)['label'] !== $label) {
                                $groups[] = ['label' => $label, 'children' => []];
                            }
                            $groups[array_key_last($groups)]['children'][] = $child;
                        }
                        ?>
                        <?php foreach ($groups as $group): ?>
                          <?php if ($group['label'] === null): ?>
                            <?php foreach ($group['children'] as $child): ?>
                              <li><a href="<?= $escape($child['url']) ?>"<?= $child['url'] === $page['url'] ? ' aria-current="page"' : '' ?>><?= str_replace(':', ':<wbr>', $escape($child['title'])) ?></a></li>
                            <?php endforeach; ?>
                          <?php else: ?>
                            <li class="chapter-fold-group">
                              <span class="chapter-fold-label"><?= $escape($group['label']) ?></span>
                              <ul>
                                <?php foreach ($group['children'] as $child): ?>
                                  <li><a href="<?= $escape($child['url']) ?>"<?= $child['url'] === $page['url'] ? ' aria-current="page"' : '' ?>><?= str_replace(':', ':<wbr>', $escape($child['title'])) ?></a></li>
                                <?php endforeach; ?>
                              </ul>
                            </li>
                          <?php endif; ?>
                        <?php endforeach; ?>
                      </ul>
                    </details>
                  </li>
                <?php else: ?>
                  <li><a href="<?= $escape($chapter['url']) ?>"<?= $chapter['url'] === $page['url'] ? ' aria-current="page"' : '' ?>><?= $escape($chapter['title']) ?></a></li>
                <?php endif; ?>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </nav>
    </details>
  </aside>
  <?php $renderSectionNavigation($sections, $escape, desktop: true); ?>
  <main id="main" class="manual-main">
    <nav class="manual-breadcrumb" aria-label="Breadcrumb">
      <?php foreach ($page['meta']->breadcrumbs as $index => $crumb): ?>
        <?php if ($index > 0): ?><span aria-hidden="true">/</span><?php endif; ?>
        <a href="<?= $escape($crumb['url']) ?>"><?= $escape($crumb['name']) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php // Command pages and the developer guide name every feature too; the page that explains it to its users comes first. ?>
    <article class="manual-article" data-pagefind-body<?= preg_match('~^/docs/(?:operator-guide/commands|developer-guide)/~', $page['url']) === 1 ? ' data-pagefind-weight="0.5"' : '' ?>>
      <span class="visually-hidden" data-pagefind-meta="label"><?= match ($page['guide']) {
          'operator' => 'Operator guide',
          'developer' => 'Developer guide',
          default => 'Manual',
      } ?></span>
      <?= $opening ?>
      <?php if ($sections !== []): ?>
        <details class="section-navigation-disclosure" data-pagefind-ignore="all">
          <summary>On this page</summary>
          <?php $renderSectionNavigation($sections, $escape); ?>
        </details>
      <?php endif; ?>
      <?= $body ?>
    </article>
    <div class="manual-source"><a href="<?= $escape(preg_replace('~/tree/~', '/blob/', $site['revisionUrl']) . '/docs-book/' . $page['source']) ?>">Read this page's source <?= $arrow('out') ?></a></div>
  </main>
</div>
<?php include __DIR__ . '/footer.php'; ?>
