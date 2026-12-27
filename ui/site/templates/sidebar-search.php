<?php declare(strict_types=1);
// Opens the search that the header opens too, where a reader looks for it. The template sets $searchLabel.
?>
<button class="sidebar-search" type="button" data-search-open aria-haspopup="dialog">
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4.5 4.5"/></svg>
  <?= $escape($searchLabel) ?><span class="search-key" aria-hidden="true">/</span>
</button>
