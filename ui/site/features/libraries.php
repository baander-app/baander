<?php

declare(strict_types=1);

return [
    'name' => 'Libraries and scanning',
    'summary' => 'Give a folder of music or films a name, scan it, and background workers build the catalog.',
    'menu' => 'A folder goes in, a catalog comes out',
    'description' => "Bånder's libraries: name a directory and scan it, and workers read the tags and build the catalog. MusicBrainz and lyrics lookups are off by default.",
    'headline' => 'From a folder<br>to a catalog.',
    'lead' => [
        'You have copied an album onto the server and want to see it in the catalog. A library gives a directory a name, a scan finds the files in it, and background workers read their tags and add the albums and tracks. Films and TV series get libraries of their own, and Bånder reads their titles from the names of files and folders.',
    ],
    'hero' => [
        'picture' => 'libraries',
        'alt' => "A library's page in the administration: its name, path and scan status above counts of songs, albums, artists and genres.",
        'caption' => 'A library · Captured in Bånder with sample music',
    ],
    'tour' => [
        [
            'id' => 'register',
            'heading' => 'Give a directory a name.',
            'text' => [
                'Choose <strong>Add Library</strong> and enter a name, the path of the directory and its type. The path is the one the server sees inside its containers, and the form checks it while you type.',
                'The files must already be in the server\'s media volume; the <a href="/docs/operator-guide/getting-started/installation/#6-add-media-and-scan-a-library">installation guide</a> shows how to copy them there. That copy needs the size of your collection once more in disk space. Registering a library copies and changes nothing.',
            ],
            'figure' => [
                'picture' => 'libraries-add',
                'alt' => 'The Add Library form with fields for a name, a path, a type and an optional slug.',
                'caption' => 'Adding a library',
            ],
        ],
        [
            'id' => 'scan',
            'heading' => 'A scan finds the files.<br>Workers build the catalog.',
            'text' => [
                'Start a scan and its first stage, discovery, walks the directory, picks out the files it recognizes by extension and queues each directory that changed. Workers then read the tags in the background and create the albums and tracks.',
                "So a scan marked <strong>Completed</strong> has only finished finding files, and the catalog may still be filling. The counts on the library's own page show what has arrived.",
            ],
            'figure' => [
                'picture' => 'libraries-scan',
                'alt' => 'A library in the list of libraries, marked Completed, with the time of its last scan and buttons to scan it, open its details, edit it or delete it.',
                'caption' => 'After a scan',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'covers',
            'heading' => 'Covers come from the files.',
            'text' => [
                "Tagged music often carries its cover art inside the file. When a scan brings in an album that has no cover, a worker reads the image embedded in its audio files and stores it as the album's cover.",
            ],
            'figure' => [
                'picture' => 'library-albums',
                'alt' => 'The albums page as a grid of covers, each with a title and an artist beneath it.',
                'caption' => 'Albums',
            ],
        ],
        [
            'id' => 'enrichment',
            'heading' => 'More detail, if you switch it on.',
            'text' => [
                'A scan reads your local files and their tags. You can import and play a collection without configuring any outside service.',
                'Two server settings, both off by default, go further: automatic MusicBrainz matching for the albums a scan adds or changes, and automatic lyrics fetching from LRCLIB for new tracks. A super administrator switches them on under <strong>Settings</strong>, and Bånder then sends requests about your music to those services. If you set a key for TMDB or TheTVDB, it also sends the titles of new films and series there.',
            ],
            'figure' => [
                'picture' => 'libraries-enrichment',
                'alt' => 'The Content group of the server settings: switches for lyrics fetching, MusicBrainz matching and recommendations, all off.',
                'caption' => 'Settings, off by default',
            ],
            'layout' => 'wide',
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server with its worker deployment running, an administrator account, and a directory of music that the app and worker containers can read at the same path.',
        'steps' => [
            ['title' => 'Open the library administration', 'text' => 'Choose <strong>Admin</strong> at the bottom of the sidebar, then <strong>Library</strong> in the admin sidebar.'],
            ['title' => 'Add the library', 'text' => 'Choose <strong>Add Library</strong>. Enter a <strong>Name</strong> and the <strong>Path</strong> of the directory inside the container, leave <strong>Type</strong> on Music and choose <strong>Create</strong>.'],
            ['title' => 'Scan it', 'text' => "On the library's card choose <strong>Scan</strong>, then <strong>Start Scan</strong>."],
            ['title' => 'Watch the catalog fill', 'text' => 'Choose <strong>Detail</strong>. <strong>Statistics</strong> counts the songs, albums and artists that have reached the catalog.'],
        ],
    ],
    'limits' => [
        'Bånder does not watch your folders. New files reach the catalog after a scan that you start, once the background workers have read what it found.',
        'Podcasts and audiobooks are not scanned yet. The form lists both types and says so.',
        'A scan picks files by extension. Finding a file does not guarantee that a browser can play the codec inside it.',
        'A scan does not clear away the entries of deleted files. A song stays in the list, marked unavailable; a film or a series is hidden until its file returns.',
    ],
    'manual' => [
        ['label' => 'Operator manual: library management', 'href' => '/docs/operator-guide/media/library-management/'],
        ['label' => 'Operator manual: video matching', 'href' => '/docs/operator-guide/media/video-matching/'],
        ['label' => 'Operator manual: external APIs', 'href' => '/docs/operator-guide/media/external-apis/'],
        ['label' => 'Command reference: app:library:scan', 'href' => '/docs/operator-guide/commands/app-library-scan/'],
    ],
];
