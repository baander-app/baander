<?php

declare(strict_types=1);

return [
    'name' => 'Magazines and comics',
    'summary' => 'Read your magazines, newspapers and comics page by page, and go on where you stopped on another device.',
    'menu' => 'Read magazines and comics on any screen',
    'description' => "Read PDF magazines and CBZ or CBR comics in Bånder: issues in order, search inside magazines, bookmarks with notes, and your page on every device.",
    'headline' => 'The whole pile.<br>In order.',
    'lead' => [
        'Magazines pile up, on the table and in a folder. Point Bånder at the folder, and it sorts the PDF files and comics into titles and issues. Open one in the browser, stop halfway, and read on from the same page on another device.',
    ],
    'hero' => [
        'picture' => 'reading-window',
        'alt' => 'An open magazine in Bånder: two pages side by side, with the panel beside them that shows small pictures of all pages.',
        'caption' => 'The reader with the overview of all pages',
    ],
    'tour' => [
        [
            'id' => 'issues',
            'heading' => 'Titles, then issues.',
            'text' => [
                'The title and the issue come from the file name: a date, a month, a week or a number, in Danish, English, German, Norwegian or Swedish. Two files of one issue become one entry, and the better copy opens.',
                'Comics in CBZ, CBR, CB7 and CBT files stand beside them, with series, number and the name of the story.',
                'What you have begun stands under <strong>Continue Reading</strong>. The last page marks an issue as read, and you can mark it yourself.',
            ],
            'figure' => [
                'picture' => 'reading-titles',
                'alt' => 'All magazines in Bånder: each title with the cover of its newest issue, the date or number, and how many issues are unread.',
                'caption' => 'All titles, each with its newest issue',
            ],
        ],
        [
            'id' => 'find-your-page',
            'heading' => 'Find the page again.',
            'text' => [
                'Bookmark a page with one press and write a note to it if you like. Your bookmarks are listed beside the pages, and on a page of their own for all issues together.',
                'The overview shows every page small. Open one, look something up, and <strong>Back to page 12</strong> returns you to your place.',
            ],
            'figure' => [
                'picture' => 'reading-bookmarks',
                'alt' => 'The panel of the reader with a list of five bookmarks, three of them with a note.',
                'caption' => 'Bookmarks in an issue',
            ],
        ],
        [
            'id' => 'search',
            'heading' => 'Search what is printed.',
            'text' => [
                'Type a word on the page <strong>Reading</strong>, and Bånder looks for it on the pages of every issue. Each result shows its line, and a press opens the page.',
                'Scanned pages are included: Bånder reads the words off the picture, in Danish, English, German, Norwegian and Swedish. It works in the background, one page after another.',
            ],
            'figure' => [
                'picture' => 'reading-search',
                'alt' => 'Search results in Bånder: pages from several issues, each with a line of text in which the searched word is bold.',
                'caption' => 'A search over all issues',
            ],
        ],
        [
            'id' => 'view',
            'heading' => 'Paper to suit the light.',
            'text' => [
                'Show one page or two, fit the page or its width, and zoom in up to four times that size. For the evening, the paper can be warm, dimmed or inverted. Each device keeps its own choice.',
                'Manga turns from right to left, and so do the arrow keys, swipes and the overview. Some files say so themselves, and for the others you set it once for the series.',
            ],
            'figure' => [
                'picture' => 'reading-paper',
                'alt' => 'The View menu of the reader with choices for the pages, the fit and the paper, over a page with a warm tint.',
                'caption' => 'The View menu',
            ],
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server, an administrator account, and a folder of PDF files or comics that the server can open.',
        'steps' => [
            ['title' => 'Add a library', 'text' => 'In the administration, choose <strong>Libraries</strong> and create one of the type <strong>Magazines, newspapers and comics</strong> for your folder.'],
            ['title' => 'Scan it', 'text' => 'Start a scan. The issues appear one batch after another, because each file is opened for its cover, and a PDF for its text.'],
            ['title' => 'Give people access', 'text' => 'Choose which accounts see the library. They find it in the apps under <strong>Reading</strong>.'],
            ['title' => 'Read', 'text' => 'Open a title and an issue. Turn pages with the arrow keys, the space bar, a swipe or the buttons at the sides.'],
            ['title' => 'Correct a name', 'text' => 'When a file name says too little, set the date or the number of its issue in Bånder. The file keeps its name.'],
        ],
    ],
    'limits' => [
        'EPUB books open in the web app alone. The desktop app and the Android app do not show them yet.',
        'The words in comics are not searched.',
        'On the scanned pages of a magazine about one word in ten is missed, and words that stand on their side are not read.',
        'The TV mode of the desktop app has no reader, and neither has the Android app on a TV.',
        'A server whose kernel cannot confine the programs that open PDF files and comics does not open them.',
    ],
    'manual' => [
        ['label' => 'Operator manual: reading', 'href' => '/docs/operator-guide/media/reading/'],
    ],
];
