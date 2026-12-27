<?php declare(strict_types=1);
$reference = $data['reference'];
$presets = $reference['presets'];
$sections = $page['sections'];
if ($presets !== null) {
    $sections[] = ['id' => 'example-presets', 'title' => 'Example presets compared'];
}
$renderSectionNavigation = require __DIR__ . '/section-navigation.php';
include __DIR__ . '/head.php';
include __DIR__ . '/header.php';
?>
<main id="main" class="reference-page<?= $sections === [] ? '' : ' section-page' ?>">
  <?php $renderSectionNavigation($sections, $escape, desktop: true); ?>
  <div class="section-page-content">
  <?php include __DIR__ . '/breadcrumb.php'; ?>
  <article class="manual-article" data-pagefind-body data-pagefind-filter="part:reference">
    <span class="visually-hidden" data-pagefind-meta="label" data-pagefind-ignore><?= $escape($reference['label']) ?></span>
    <?= $page['heading'] ?>
    <p class="reference-opening"><?= $reference['opening'] ?></p>
    <?php $renderSectionNavigation($sections, $escape); ?>
    <?= $page['html'] ?>
    <?php if ($presets !== null): ?>
      <h2 id="example-presets">Example presets compared</h2>
      <p>The fourteen example presets in <code>deploy/preset/</code> set these values under <code>size</code>. A dash marks a setting the preset's capability does not use.</p>
      <div class="preset-table" role="region" tabindex="0" aria-label="Size settings of the example presets">
        <table>
          <thead>
            <tr>
              <th scope="col">Setting</th>
              <?php foreach ($presets['columns'] as $column): ?>
                <th scope="col"><?= $escape($column) ?></th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($presets['rows'] as $row): ?>
              <tr>
                <th scope="row"><code><?= $escape($row['setting']) ?></code></th>
                <?php foreach ($row['values'] as $value): ?>
                  <?php if ($value === null): ?>
                    <td><span aria-hidden="true">—</span><span class="visually-hidden">not used</span></td>
                  <?php else: ?>
                    <td><?= $value ?></td>
                  <?php endif; ?>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </article>
  </div>
</main>
<?php include __DIR__ . '/footer.php'; ?>
