<?php declare(strict_types=1);
// One figure of a feature page: $figure is an application picture or a block borrowed from the
// manual, $hero says whether it opens the page, and $wide whether it takes the page's full width.
?>
<?php if (isset($figure['picture'])): ?>
  <?php
  $screenshot = [
      'name' => $figure['picture'],
      'alt' => $figure['alt'],
      'place' => $hero || ($wide ?? true) ? 'full' : 'side',
      ...($hero ? [] : ['loading' => 'lazy']),
  ];
  // The figure carries the size on the page of the view it shows, so the stylesheet never shows it
  // larger. Beside text, a wide picture shows its phone crop on every page, as screenshot.php says.
  $views = $site['screenshots'][$figure['picture']];
  $pictureWidth = $views['full']['dark']['width'];
  if ($screenshot['place'] === 'side' && $pictureWidth > 600 && $views['phone'] !== null) {
      $pictureWidth = $views['phone']['dark']['width'];
  }
  ?>
  <figure class="app-screenshot <?= $hero ? 'hero-screenshot' : 'feature-screenshot' ?>" style="--picture-width: <?= $pictureWidth ?>px">
    <?php include __DIR__ . '/screenshot.php'; ?>
    <figcaption><?= $escape($figure['caption']) ?></figcaption>
  </figure>
<?php else: ?>
  <div class="feature-manual-block manual-article"><?= $figure['html'] ?></div>
<?php endif; ?>
