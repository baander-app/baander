<?php declare(strict_types=1);
/** A borrowed section with the look of this page's tables. A cell that holds only a component name is a value, so search leaves it out. */
$withIconTables = static function (string $id) use ($borrowed): string {
    $document = \Dom\HTMLDocument::createFromString('<!doctype html><meta charset="utf-8"><body>' . $borrowed($id), LIBXML_NOERROR);
    foreach ($document->querySelectorAll('table') as $table) {
        $table->parentElement?->classList->add('ds-iconography-table');
        foreach ($table->querySelectorAll('thead th') as $cell) {
            $cell->setAttribute('scope', 'col');
        }
        foreach ($table->querySelectorAll('td') as $cell) {
            if ($cell->childElementCount === 1 && $cell->firstElementChild?->localName === 'code' && trim($cell->textContent) === trim($cell->firstElementChild->textContent)) {
                $cell->setAttribute('data-pagefind-ignore', '');
            }
        }
    }

    return $document->body?->innerHTML ?? '';
};
?>
<div class="ds-iconography">
  <?php foreach (array_keys($section['borrowed']) as $id): ?>
    <?= $withIconTables($id) ?>
  <?php endforeach; ?>
</div>
