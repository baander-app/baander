<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query\MusicBrainzMatch;

/** What in the files or the album's title names a candidate, apart from how well it fits. */
enum MatchEvidence: string
{
    /** The files hold the candidate's MusicBrainz ID. */
    case FileId = 'file_id';

    /** The files hold the release's barcode. */
    case FileBarcode = 'file_barcode';

    /** The files hold a catalogue number of the release. */
    case FileCatalogNumber = 'file_catalog_number';

    /** The list in square brackets at the end of the album's title holds a catalogue number of the release. */
    case TitleCatalogNumber = 'title_catalog_number';
}
