<?php declare(strict_types=1); ?>
<section class="invitation" aria-labelledby="invitation-title" data-pagefind-ignore="all">
  <div>
    <h2 id="invitation-title">Run it on your own computer.</h2>
    <p><?php if (!($requirementsAreAbove ?? false)): ?>You need Linux, Docker with Compose, and a folder with your music or films. Other devices reach the server over HTTPS. <?php endif; ?>Bånder is free, open source and pre-release.</p>
  </div>
  <div class="invitation-actions">
    <a class="button" href="<?= $escape($site['menu']['install']) ?>">Install Bånder <?= $arrow() ?></a>
    <a class="text-action" href="/docs/operator-guide/getting-started/system-requirements/">What you need <?= $arrow() ?></a>
  </div>
</section>
