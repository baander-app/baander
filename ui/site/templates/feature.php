<?php declare(strict_types=1);
$feature = $data['feature'];
$openingEnd = 'opening-end';
// The search joins the lines of a heading, so a line break keeps a space before it.
$lines = static fn (string $heading): string => str_replace('<br>', ' <br>', $heading);
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<main id="main" class="feature-page" data-pagefind-body data-pagefind-filter="part:<?= $data['group'] === null ? 'developer' : 'features' ?>">
  <span class="visually-hidden" data-pagefind-meta="label" data-pagefind-ignore><?= $data['group'] === null ? 'Developer guide' : 'Features' ?></span>
  <?php
  $crumb = $feature['name'];
  $within = $data['group'] === null ? [] : [['name' => $data['group']['title'], 'url' => $data['overview']['url'] . '#' . $data['group']['id']]];
  include __DIR__ . '/breadcrumb.php';
  ?>

  <section class="hero" aria-labelledby="feature-title">
    <div class="hero-copy">
      <?php // The headline does not say the name that the menu gave, so it stands above. ?>
      <?php if ($data['group'] !== null): ?>
        <p class="feature-name"><?= $escape($feature['name']) ?></p>
      <?php endif; ?>
      <h1 id="feature-title" data-pagefind-meta="title:<?= $escape($feature['name']) ?>"><?= $lines($feature['headline']) ?></h1>
      <?php foreach ($feature['lead'] as $paragraph): ?>
        <p class="hero-description"><?= $paragraph ?></p>
      <?php endforeach; ?>
      <?php // Many visitors arrive here from a search and have not seen the homepage. ?>
      <p class="feature-about" data-pagefind-ignore="all">Bånder is a free media server you run on your own computer.</p>
    </div>
    <?php
    $figure = $feature['hero'];
    $hero = true;
    include __DIR__ . '/feature-figure.php';
    ?>
  </section>
  <span id="opening-end" hidden></span>

  <?php
  // Sections with a figure beside the text take turns: text left first, then text right.
  $hero = false;
  $textRight = true;
  ?>
  <?php foreach ($feature['tour'] as $section): ?>
    <?php
    $figure = $section['figure'];
    $wide = $figure !== null && $section['layout'] === 'wide';
    $beside = $figure !== null && !$wide;
    $textRight = $beside ? !$textRight : $textRight;
    $layout = match (true) {
        $wide => 'wide-feature',
        $beside && $textRight => 'experience-feature experience-feature-reversed',
        $beside => 'experience-feature',
        default => 'feature-text',
    };
    $title = $section['id'] . '-title';
    ?>
    <section id="<?= $escape($section['id']) ?>" class="home-section <?= $layout ?>" aria-labelledby="<?= $escape($title) ?>">
      <?php if ($wide): ?>
        <div class="section-intro wide-feature-intro">
          <div>
            <h2 id="<?= $escape($title) ?>"><?= $lines($section['heading']) ?></h2>
          </div>
          <div>
            <?php foreach ($section['text'] as $paragraph): ?>
              <p><?= $paragraph ?></p>
            <?php endforeach; ?>
          </div>
        </div>
      <?php else: ?>
        <div class="section-intro">
          <h2 id="<?= $escape($title) ?>"><?= $lines($section['heading']) ?></h2>
          <?php foreach ($section['text'] as $paragraph): ?>
            <p><?= $paragraph ?></p>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if ($figure !== null) {
          include __DIR__ . '/feature-figure.php';
      } ?>
    </section>
  <?php endforeach; ?>

  <section class="home-section feature-steps" aria-labelledby="how-it-works-title">
    <div class="section-intro">
      <h2 id="how-it-works-title"><?= $escape($feature['guide']['heading']) ?></h2>
      <p>You need <?= $feature['guide']['needs'] ?></p>
    </div>
    <ol class="process-list">
      <?php foreach ($feature['guide']['steps'] as $position => $step): ?>
        <li><span class="step-number" aria-hidden="true" data-pagefind-ignore><?= $position + 1 ?></span><div><h3><?= $escape($step['title']) ?></h3><p><?= $step['text'] ?></p></div></li>
      <?php endforeach; ?>
    </ol>
  </section>

  <div class="home-section feature-facts">
    <section aria-labelledby="good-to-know-title">
      <h2 id="good-to-know-title">Good to know</h2>
      <?php foreach ($feature['planned'] as $note): ?>
        <aside class="feature-note" aria-label="<?= $escape($note['title']) ?>">
          <p><strong><?= $escape($note['title']) ?></strong> <?= $note['text'] ?></p>
        </aside>
      <?php endforeach; ?>
      <ul class="process-list">
        <?php foreach ($feature['limits'] as $limit): ?>
          <li><p><?= $limit ?></p></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php if ($feature['manual'] !== []): ?>
      <section aria-labelledby="in-the-manual-title">
        <h2 id="in-the-manual-title">In the manual</h2>
        <ul class="process-list">
          <?php foreach ($feature['manual'] as $link): ?>
            <li><a class="text-action" href="<?= $escape($link['href']) ?>"><?= $escape($link['label']) ?> <?= $arrow() ?></a></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>
  </div>

  <?php include __DIR__ . '/invitation.php'; ?>

  <nav class="feature-pager" aria-label="Feature pages" data-pagefind-ignore="all">
    <?php if ($data['previous'] !== null): ?>
      <a class="text-action" rel="prev" href="<?= $escape($data['previous']['url']) ?>"><?= $arrow('left') ?><span><span class="visually-hidden">Previous: </span><?= $escape($data['previous']['name']) ?></span></a>
    <?php endif; ?>
    <a class="text-action feature-pager-overview" href="<?= $escape($data['overview']['url']) ?>"><?= $escape($data['overview']['name']) ?></a>
    <?php if ($data['next'] !== null): ?>
      <a class="text-action" rel="next" href="<?= $escape($data['next']['url']) ?>"><span><span class="visually-hidden">Next: </span><?= $escape($data['next']['name']) ?></span><?= $arrow() ?></a>
    <?php endif; ?>
  </nav>
</main>
<?php include __DIR__ . '/footer.php'; ?>
