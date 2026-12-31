<?php

declare(strict_types=1);

return [
    'name' => 'Books',
    'summary' => 'Read your EPUB books in the design of their publisher, and go on at the same words on another device.',
    'menu' => 'Read EPUB books in their own design',
    'description' => 'Read EPUB books in Bånder in the design of their publisher: larger text, bookmarks, highlights with notes, search, and your place on each device.',
    'headline' => 'Your place,<br>to the word.',
    'lead' => [
        'You read a novel at home and go on with it on the train, on a smaller screen and with larger text. No page is the same there. Bånder remembers the words where you stopped, and opens the book at them.',
        'Give it a folder of EPUB books, and read them in the browser or in the <a href="/features/native-client/">desktop app</a>. The Android app for phones and tablets shows them too, but has no release yet.',
    ],
    'hero' => [
        'picture' => 'books-window',
        'alt' => 'An open book in Bånder: a story by Arthur Conan Doyle begins on the left of two pages, with a bookmark in the corner.',
        'caption' => 'The Adventures of Sherlock Holmes, in the edition of Standard Ebooks',
    ],
    'tour' => [
        [
            'id' => 'shelf',
            'heading' => 'By author, by series.',
            'text' => [
                'The title, the authors and the series come from the book itself. When the title or the author is missing there, Bånder looks at the file name.',
                'Two copies of one book become one entry. You can move and rename the files: after the next scan, your place and your marks are still there.',
                'What you have begun stands under <strong>Continue Reading</strong>, with the share that you have read.',
            ],
            'figure' => [
                'picture' => 'books-shelf',
                'alt' => 'The page Books in Bånder: a row of books that are being read, each with its cover and the share that is read, and a row of authors below.',
                'caption' => 'Free books from Project Gutenberg and Standard Ebooks',
            ],
        ],
        [
            'id' => 'text',
            'heading' => 'As large as you like.',
            'text' => [
                'Fonts, pictures and colors are those of the publisher. You choose the size of the text, the margins and the space between the lines, and read page by page or scroll.',
                'For the evening, the paper can be warm, dimmed or inverted. <strong>Simple text</strong> leaves out the fonts and colors of the book and keeps its pictures.',
                'No program in a book ever runs, and nothing loads from the internet.',
            ],
            'figure' => [
                'picture' => 'books-view',
                'alt' => 'The View menu over an open book, with choices for the text size, the margins, the lines and the paper. The text is large, and the paper has a warm tint.',
                'caption' => 'Flatland on warm paper, with the text at 150 percent',
            ],
        ],
        [
            'id' => 'marks',
            'heading' => 'Mark it. Find it again.',
            'text' => [
                'Bookmark a place with one press, or select a sentence and highlight it in one of four colors. Both can have a note. They stay at their words when the text gets larger, and nobody else sees them.',
                'Search one book, or all your books at once. Accents make no difference, so a search for cafe also finds café.',
            ],
            'figure' => [
                'picture' => 'books-marks',
                'alt' => 'The bookmarks and highlights of a book, each with its chapter and its note, beside a story in which two passages are highlighted.',
                'caption' => 'Bookmarks and highlights in The Adventures of Sherlock Holmes',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'direction',
            'heading' => 'From the right.<br>From the top.',
            'text' => [
                'Books in Arabic or Hebrew turn from right to left, and so do the arrow keys, swipes and the slider.',
                'A Japanese novel can run from top to bottom, with the small reading aids beside the characters. The search finds Japanese words too, which have no spaces between them.',
            ],
            'figure' => [
                'picture' => 'books-vertical',
                'alt' => 'A Japanese novel in Bånder: the lines run from top to bottom, and the first one stands at the right.',
                'caption' => "Kusamakura by Natsume Soseki. Edition: EPUB 3 samples of the IDPF, CC\u{a0}BY-SA\u{a0}3.0",
            ],
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server, an administrator account, and a folder of EPUB books that the server can open.',
        'steps' => [
            ['title' => 'Add a library', 'text' => 'In the administration, choose <strong>Libraries</strong> and create one of the type <strong>Books</strong> for your folder.'],
            ['title' => 'Scan it', 'text' => 'Start a scan. It finds the EPUB files in your folder and its subfolders.'],
            ['title' => 'Give people access', 'text' => 'Choose which accounts see the library. They find it in the apps under <strong>Reading</strong>.'],
            ['title' => 'Read', 'text' => 'Open a book. Turn pages with the arrow keys, the space bar, a swipe or the buttons at the sides.'],
            ['title' => 'Correct a detail', 'text' => 'Set the title, the authors or the series in Bånder. The file stays as it is.'],
        ],
    ],
    'limits' => [
        'Books with copy protection do not open, and Bånder does not remove the protection.',
        'Books need a folder of their own. PDF files and comics belong in a library of <a href="/features/reading/">magazines and comics</a>.',
        'Where the publisher has laid out each page, as in some picture books, the text keeps its size.',
        'The TV mode of the desktop app has no reader, and neither has the Android app on a TV.',
        'Nobody has tried the reader yet on a real phone, in Safari on a Mac, or in the desktop app on macOS and Windows.',
        'A server whose kernel cannot confine the program that opens books does not open them.',
    ],
    'manual' => [
        ['label' => 'Operator manual: books', 'href' => '/docs/operator-guide/media/books/'],
    ],
];
