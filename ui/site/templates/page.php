<?php declare(strict_types=1);
$sections = $page['sections'];
$renderSectionNavigation = require __DIR__ . '/section-navigation.php';
// The page opens with its title; the list of its sections follows it.
[$opening, $body] = str_contains($page['html'], '</h1>') ? explode('</h1>', $page['html'], 2) : ['', $page['html']];
$opening .= $opening === '' ? '' : '</h1>';
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';

// The sidebar holds the manual the page is in, and the way to the other one. The page above both holds
// the way to each.
$guides = array_map(static fn (array $chapters): array => $chapters[0], $navigation);
$chapters = $page['guide'] === null ? [['url' => $page['url']], ...array_values($guides)] : $navigation[$page['guide']];
$others = $page['guide'] === null ? [] : array_diff_key($guides, [$page['guide'] => true]);
$holds = static fn (array $entry): bool => $entry['url'] === $page['url']
    || array_any($entry['children'] ?? [], static fn (array $child): bool => $child['url'] === $page['url']
        || in_array($page['url'], array_column($child['children'] ?? [], 'url'), true));
$place = array_find(array_slice($chapters, 1), $holds);
// A command may break after each colon, so its last part stays whole in a narrow column.
$link = static fn (array $entry, ?string $name = null): string => '<a href="' . $escape($entry['url']) . '"'
    . ($entry['url'] === $page['url'] ? ' aria-current="page"' : '') . '>' . str_replace(':', ':<wbr>', $escape($name ?? $entry['title'])) . '</a>';
$list = static function (array $entries) use ($link, &$list): void { ?>
  <ul>
    <?php foreach ($entries as $entry): ?>
      <li><?= $link($entry) ?><?php if (isset($entry['children'])) {
          $list($entry['children']);
      } ?></li>
    <?php endforeach; ?>
  </ul>
<?php };
/** The pages of a chapter in runs that share a section heading of its index. */
$groups = static function (array $children): array {
    $groups = [];
    foreach ($children as $child) {
        $label = $child['group'] ?? null;
        if ($groups === [] || end($groups)['label'] !== $label) {
            $groups[] = ['label' => $label, 'children' => []];
        }
        $groups[array_key_last($groups)]['children'][] = $child;
    }
    return $groups;
};
// A chapter this long shows the pages of one group at a time.
$foldsGroups = static fn (array $chapter): bool => count($chapter['children']) > 40;
?>
<div class="manual-layout<?= $sections === [] ? '' : ' manual-layout-sections' ?>">
  <aside class="chapter-sidebar" aria-label="Manual navigation">
    <?php
    $searchLabel = $page['guide'] === null ? 'Search the site' : 'Search manual';
    include __DIR__ . '/sidebar-search.php';
    ?>
    <details class="chapter-navigation" open><?= $foldedWhenNarrow ?>
      <summary class="disclosure"><span><?= $escape($page['guide'] === null ? 'Manuals' : $chapters[0]['title']) ?></span><?php if ($place !== null): ?><span class="chapter-navigation-place"><?= $escape($place['title']) ?></span><?php endif; ?></summary>
      <nav aria-label="Manual chapters">
        <ul class="chapter-list">
          <?php foreach ($chapters as $position => $chapter): ?>
            <?php if (!isset($chapter['children'])): ?>
              <li><?= $link($chapter, $position === 0 ? 'Overview' : null) ?></li>
            <?php else: ?>
              <li class="chapter-fold">
                <details<?= $chapter === $place ? ' open' : '' ?>>
                  <summary class="disclosure"><?= $escape($chapter['title']) ?></summary>
                  <ul>
                    <li><?= $link($chapter, 'Overview') ?></li>
                    <?php foreach ($groups($chapter['children']) as $group): ?>
                      <?php if ($group['label'] === null): ?>
                        <?php foreach ($group['children'] as $child): ?>
                          <li><?= $link($child) ?><?php if (isset($child['children'])) {
                              $list($child['children']);
                          } ?></li>
                        <?php endforeach; ?>
                      <?php elseif ($foldsGroups($chapter)): ?>
                        <li class="chapter-fold-group">
                          <details<?= array_any($group['children'], $holds) ? ' open' : '' ?>>
                            <summary class="disclosure"><?= $escape($group['label']) ?></summary>
                            <?php $list($group['children']); ?>
                          </details>
                        </li>
                      <?php else: ?>
                        <li class="chapter-fold-group">
                          <span class="chapter-fold-label"><?= $escape($group['label']) ?></span>
                          <?php $list($group['children']); ?>
                        </li>
                      <?php endif; ?>
                    <?php endforeach; ?>
                  </ul>
                </details>
              </li>
            <?php endif; ?>
          <?php endforeach; ?>
        </ul>
        <?php if ($others !== []): ?>
          <ul class="chapter-list chapter-others">
            <?php foreach ($others as $other): ?>
              <li><a href="<?= $escape($other['url']) ?>"><?= $escape($other['title']) ?> <?= $arrow() ?></a></li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </nav>
    </details>
  </aside>
  <?php $renderSectionNavigation($sections, $escape, desktop: true); ?>
  <main id="main" class="manual-main">
    <?php include __DIR__ . '/breadcrumb.php'; ?>
    <?php // The search ranks by part and can keep to one manual; src/search.ts names the parts. ?>
    <article class="manual-article" data-pagefind-body data-pagefind-filter="part:<?= str_starts_with($page['url'], '/docs/operator-guide/commands/') ? 'commands' : $page['guide'] ?? 'manual' ?>">
      <span class="visually-hidden" data-pagefind-meta="label" data-pagefind-ignore><?= match ($page['guide']) {
          'operator' => 'Operator manual',
          'developer' => 'Developer guide',
          default => 'Manual',
      } ?></span>
      <?= $opening ?>
      <?php $renderSectionNavigation($sections, $escape); ?>
      <?= $body ?>
    </article>
    <div class="manual-source"><a href="<?= $escape(preg_replace('~/tree/~', '/blob/', $site['revisionUrl']) . '/docs-book/' . $page['source']) ?>">Read this page's source <?= $arrow('out') ?></a></div>
    <?php if ($page['previous'] !== null || $page['next'] !== null): ?>
      <nav class="manual-pager" aria-label="Previous and next page">
        <?php if ($page['previous'] !== null): ?>
          <a class="text-action" rel="prev" href="<?= $escape($page['previous']['url']) ?>"><?= $arrow('left') ?><span><span class="visually-hidden">Previous: </span><?= $escape($page['previous']['title']) ?></span></a>
        <?php endif; ?>
        <?php if ($page['next'] !== null): ?>
          <a class="text-action" rel="next" href="<?= $escape($page['next']['url']) ?>"><span><span class="visually-hidden">Next: </span><?= $escape($page['next']['title']) ?></span><?= $arrow() ?></a>
        <?php endif; ?>
      </nav>
    <?php endif; ?>
  </main>
</div>
<?php include __DIR__ . '/footer.php'; ?>
