<?php declare(strict_types=1);
// The way from the homepage to this page, which it ends on. A template sets $crumb where the page's
// name in the menu is shorter than its title, and $within for a place between the last page above
// and this one.
$steps = [...$page['meta']->breadcrumbs, ...($within ?? [])];
?>
<nav class="manual-breadcrumb" aria-label="Breadcrumb" data-pagefind-ignore="all">
  <ol>
    <?php foreach ($steps as $above): ?>
      <li><a href="<?= $escape($above['url']) ?>"><?= $escape($above['name']) ?></a></li>
    <?php endforeach; ?>
    <li><span aria-current="page"><?= $escape($crumb ?? $page['title']) ?></span></li>
  </ol>
</nav>
