<?php declare(strict_types=1);
$features = $data['features'];
$openingEnd = 'opening-end';
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<main id="main" class="features-page" data-pagefind-body data-pagefind-filter="part:features">
  <span class="visually-hidden" data-pagefind-meta="label" data-pagefind-ignore>Features</span>
  <?php include __DIR__ . '/breadcrumb.php'; ?>

  <section class="hero" aria-labelledby="features-title">
    <div class="hero-copy">
      <h1 id="features-title" data-pagefind-meta="title:All features"><?= $features['opening']['headline'] ?></h1>
      <?php foreach ($features['opening']['lead'] as $paragraph): ?>
        <p class="hero-description"><?= $paragraph ?></p>
      <?php endforeach; ?>
    </div>
    <nav class="feature-jump" aria-label="Groups of features" data-pagefind-ignore="all">
      <ul>
        <?php foreach ($features['groups'] as $group): ?>
          <li><a href="#<?= $escape($group['id']) ?>"><?= $escape($group['title']) ?></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>
  </section>
  <span id="opening-end" hidden></span>

  <?php foreach ($features['groups'] as $position => $group): ?>
    <?php $title = $group['id'] . '-title'; ?>
    <section id="<?= $escape($group['id']) ?>" class="home-section feature-group" aria-labelledby="<?= $escape($title) ?>">
      <div class="section-intro">
        <h2 id="<?= $escape($title) ?>"><?= $escape($group['title']) ?></h2>
        <p><?= $group['lead'] ?></p>
      </div>
      <figure class="app-screenshot feature-screenshot">
        <?php
        // The first picture stands on the first screen of a large window.
        $screenshot = [
            'name' => $group['picture']['picture'],
            'alt' => $group['picture']['alt'],
            ...($position === 0 ? [] : ['loading' => 'lazy']),
        ];
        $first = array_first($group['pages']);
        ?>
        <?php if ($first !== null): ?><a href="<?= $escape($first['url']) ?>"><?php endif; ?>
        <?php include __DIR__ . '/screenshot.php'; ?>
        <?php if ($first !== null): ?></a><?php endif; ?>
        <figcaption><?= $escape($group['picture']['caption']) ?></figcaption>
      </figure>
      <?php if ($group['pages'] !== []): ?>
        <ul class="rows">
          <?php foreach ($group['pages'] as $card): ?>
            <li><a href="<?= $escape($card['url']) ?>"><h3><?= $escape($card['name']) ?></h3><p><?= $escape($card['summary']) ?></p><?= $arrow() ?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <?php if ($group['more'] !== []): ?>
        <ul class="feature-more<?= count($group['more']) === 2 ? ' feature-more-pair' : '' ?>">
          <?php foreach ($group['more'] as $entry): ?>
            <li>
              <h3><?= $escape($entry['name']) ?><?php if ($entry['planned']): ?> <span class="feature-planned">In development</span><?php endif; ?></h3>
              <p><?= $entry['text'] ?></p>
              <a class="text-action" href="<?= $escape($entry['manual']['href']) ?>"><?= $escape($entry['manual']['label']) ?> <?= $arrow() ?></a>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>

  <?php include __DIR__ . '/invitation.php'; ?>
</main>
<?php include __DIR__ . '/footer.php'; ?>
