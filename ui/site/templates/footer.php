<?php declare(strict_types=1); ?>
<footer class="site-footer">
  <div class="footer-main">
    <div class="footer-intro">
      <a class="footer-brand" href="/"><img src="/assets/site/logo.svg" width="32" height="32" alt="">Bånder</a>
      <p>A media server you host.</p>
    </div>
    <nav aria-label="Footer navigation">
      <?php foreach ($site['menu']['footer'] as $group): ?>
        <?php $label = 'footer-' . $group['id']; ?>
        <div>
          <h2 class="footer-group-title" id="<?= $escape($label) ?>"><?= $escape($group['title']) ?></h2>
          <ul aria-labelledby="<?= $escape($label) ?>">
            <?php foreach ($group['links'] as $link): ?>
              <li><a href="<?= $escape($link['url']) ?>"><?= $escape($link['title']) ?><?= str_starts_with($link['url'], '/') ? '' : ' ' . $arrow('out') ?></a></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endforeach; ?>
    </nav>
    <p class="footer-maker"><a href="https://www.juul.xyz/">Made by Martin Juul <?= $arrow('out') ?></a></p>
  </div>
</footer>
</body>
</html>
