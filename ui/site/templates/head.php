<?php declare(strict_types=1);
use Baander\DevWebsite\Metadata\SearchMetadata;

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// The arrow beside a link: right for a page of the site, down for a place on the page, out for another site.
$arrow = static fn (string $direction = 'right'): string => '<svg class="arrow" width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . match ($direction) {
    'right' => 'M2.5 8h11M9.5 4l4 4-4 4',
    'left' => 'M13.5 8h-11M6.5 4l-4 4 4 4',
    'down' => 'M8 2.5v11M4 9.5l4 4 4-4',
    'out' => 'M4.5 11.5l7-7M5.5 4.5h6v6',
} . '"/></svg>';
// A chapter list stands open beside the page. Where the page has no column for it, it stands above the
// title and starts closed. The script runs inside the disclosure, before anything of it is painted.
$foldedWhenNarrow = '<script>if (matchMedia("(max-width: 860px)").matches) document.currentScript.parentElement.open = false;</script>';
/** @var SearchMetadata $meta */
$meta = $page['meta'];
[$imageWidth, $imageHeight] = SearchMetadata::SOCIAL_IMAGE_SIZE;
$image = $site['origin'] . SearchMetadata::SOCIAL_IMAGE;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="color-scheme" content="dark light">
  <title><?= $escape($meta->title) ?></title>
  <meta name="description" content="<?= $escape($meta->description) ?>">
  <?php if ($meta->indexable): ?>
    <link rel="canonical" href="<?= $escape($meta->url) ?>">
  <?php else: ?>
    <meta name="robots" content="noindex">
  <?php endif; ?>
  <meta property="og:site_name" content="<?= $escape(SearchMetadata::SITE_NAME) ?>">
  <meta property="og:type" content="<?= $escape($meta->type) ?>">
  <meta property="og:title" content="<?= $escape($meta->title) ?>">
  <meta property="og:description" content="<?= $escape($meta->description) ?>">
  <meta property="og:url" content="<?= $escape($meta->url) ?>">
  <meta property="og:locale" content="en_US">
  <meta property="og:image" content="<?= $escape($image) ?>">
  <meta property="og:image:width" content="<?= $imageWidth ?>">
  <meta property="og:image:height" content="<?= $imageHeight ?>">
  <meta property="og:image:alt" content="Bånder's music library beside the headline: Your collection. Ready to play.">
  <meta name="twitter:card" content="summary_large_image">
  <?php if ($meta->structuredData !== null): ?>
    <script type="application/ld+json"><?= $meta->structuredData ?></script>
  <?php endif; ?>
  <link rel="icon" type="image/svg+xml" href="/assets/site/favicon.svg">
  <!-- Hold the first paint until the whole header has parsed: its menu markup is long, and a paint
       part-way through it would show the header controls before the last of them arrives. -->
  <link rel="expect" href="#header-end" blocking="render">
  <?php if (isset($openingEnd)): ?>
    <!-- A page whose opening view centres, balances or baseline-aligns its text holds the first paint
         until that view has parsed too: a paint part-way through it lays the lines out from the text
         received so far and moves them when the rest arrives. -->
    <link rel="expect" href="#<?= $escape($openingEnd) ?>" blocking="render">
  <?php endif; ?>
  <link rel="stylesheet" href="/assets/site/theme.css">
  <link rel="stylesheet" href="/assets/site/site.css">
  <?php if (isset($page['stylesheet'])): ?>
    <link rel="stylesheet" href="/assets/site/<?= $escape($page['stylesheet']) ?>">
  <?php endif; ?>
  <?php if (preg_match('~^/(?:docs|design-system)/~', $page['url']) === 1): ?>
    <script src="/assets/site/manual-navigation.js" defer></script>
  <?php endif; ?>
  <?php if (str_starts_with($page['url'], '/docs/')): ?>
    <script src="/assets/site/diagram-explore.js" defer></script>
  <?php endif; ?>
  <script src="/assets/site/appearance.js"></script>
  <script src="/assets/site/site-menu.js"></script>
  <?php if (!empty($sections)): ?>
    <script src="/assets/site/section-navigation.js" defer></script>
  <?php endif; ?>
  <?php if (isset($page['script'])): ?>
    <script src="/assets/site/<?= $escape($page['script']) ?>" defer></script>
  <?php endif; ?>
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>
