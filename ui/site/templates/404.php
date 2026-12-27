<?php declare(strict_types=1);
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<main id="main" class="not-found">
  <h1>Page not found.</h1>
  <p>Nothing is published at this address. Search the site, or start again from one of these pages.</p>
  <div class="actions"><button class="button" type="button" data-search-open aria-haspopup="dialog">Search the site</button><a class="text-action" href="/">Go to the homepage <?= $arrow() ?></a><a class="text-action" href="/features/">See the features <?= $arrow() ?></a><a class="text-action" href="/docs/operator-guide/">Open the operator manual <?= $arrow() ?></a></div>
</main>
<?php include __DIR__ . '/footer.php'; ?>
