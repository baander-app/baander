<?php

declare(strict_types=1);

return [
    'name' => 'Disc menus',
    'summary' => "Play a DVD backup the way the disc meant: its warnings, its intro and its own menus.",
    'menu' => 'A DVD plays with its own menu',
    'description' => "Bånder plays the menus of DVD backups in the browser: the disc's warnings, intro and menus, with its buttons chosen by keyboard or mouse.",
    'headline' => 'Your discs.<br>Their own menus.',
    'lead' => [
        "A DVD opens with its warnings, an intro and a menu with its own music, and you pick the film, a scene or an extra from there. Bånder plays that navigation from your disc backup in the browser, and you move through the disc's buttons with the arrow keys or the mouse.",
    ],
    'hero' => [
        'picture' => 'disc-menus',
        'alt' => "The main menu of a Harry Potter and the Sorcerer's Stone DVD playing in Bånder's disc menu, with Play Movie highlighted.",
        'caption' => "A disc's main menu · Captured in Bånder from a DVD backup in the project owner's collection",
    ],
    'tour' => [
        [
            'id' => 'open',
            'heading' => 'Open the disc, not just the film.',
            'text' => [
                "Beside <strong>Play</strong>, a movie from a disc backup has a <strong>Disc menu</strong> button. It plays what the disc plays: each warning, transition and menu screen, in the disc's order.",
                'While an intro plays, <strong>Skip to menu</strong> takes you to the menu.',
            ],
            'figure' => [
                'picture' => 'disc-menus-movie',
                'alt' => "The top of a movie's page in Bånder: the poster, the title Harry Potter and the Sorcerer's Stone, and the buttons Play and Disc menu.",
                'caption' => "The movie page",
            ],
        ],
        [
            'id' => 'navigate',
            'heading' => "Press the disc's own buttons.",
            'text' => [
                "The arrow keys move the disc's highlight from button to button, and <kbd>Enter</kbd> or the space bar presses the highlighted one. With a mouse, point at a button and click it.",
                'On a touch screen, arrow and select buttons appear under the picture.',
            ],
            'figure' => [
                'picture' => 'disc-menus-highlight',
                'alt' => 'The special features menu of the same DVD, with the highlight moved by the arrow keys to Theatrical Trailer.',
                'caption' => "Moving the highlight",
            ],
        ],
        [
            'id' => 'scenes',
            'heading' => 'Go where the disc goes.',
            'text' => [
                "A button opens the menu the disc links it to, such as the next page of chapters. A button that starts the film, a chapter or an extra plays it in Bånder's player.",
            ],
            'figure' => [
                'picture' => 'disc-menus-scenes',
                'alt' => "The DVD's scene selection with its first six chapters and the highlight on the next group, 7-12.",
                'caption' => "Scene selection",
            ],
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server that encodes video, with a DVD backup in a movie library.',
        'steps' => [
            ['title' => 'Open the movie', 'text' => "Find the disc's movie under <strong>All Movies</strong> and open its page."],
            ['title' => 'Open the disc menu', 'text' => 'Press <strong>Disc menu</strong>. Press <strong>Skip to menu</strong> if you do not want to wait for the intro.'],
            ['title' => 'Choose a button', 'text' => 'Move the highlight with the arrow keys or the mouse, and press <kbd>Enter</kbd> or click.'],
            ['title' => 'Close it', 'text' => 'Press <kbd>Esc</kbd> or the close button at the top left.'],
        ],
    ],
    'limits' => [
        'Disc menus need a server that encodes video. On a server that does not, the movie page shows the disc version as unplayable and says why.',
        'The media worker needs Linux 6.2 or later with Landlock among its active security modules.',
        'Blu-ray menus have run only on test discs made for the project; no real Blu-ray disc has been tested yet.',
        'A film on a disc offers only the disc\'s own picture subtitles. Text subtitles on a disc and subtitle files beside the backup are not used.',
    ],
    'manual' => [
        ['label' => 'Operator manual: disc menus', 'href' => '/docs/operator-guide/media/transcoding/#disc-menus'],
    ],
];
