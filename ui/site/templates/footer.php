<?php declare(strict_types=1); ?>
<footer class="site-footer">
  <div class="footer-main">
    <div class="footer-intro">
      <a class="footer-brand" href="/"><img src="/assets/site/logo.svg" width="32" height="32" alt="">Bånder</a>
      <p>A media server you host.</p>
    </div>
    <nav aria-label="Footer navigation">
      <ul>
        <?php foreach ($site['menu']['footer'] as $link): ?>
          <li><a href="<?= $escape($link['url']) ?>"><?= $escape($link['title']) ?><?= str_starts_with($link['url'], '/') ? '' : ' ' . $arrow('out') ?></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <p class="footer-maker"><a href="https://www.juul.xyz/">Made by Martin Juul</a></p>
  </div>
</footer>
</body>
</html>
