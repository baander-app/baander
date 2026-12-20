<?php

declare(strict_types=1);

return [
    'name' => 'Disc menus',
    'summary' => "Play a DVD backup the way the disc meant: its warnings, its intro and its own menus.",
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
                'alt' => "The page of a movie from a DVD backup in Bånder, with Play and Disc menu buttons above the disc's other titles, listed as extras.",
                'caption' => "The movie page · Captured in Bånder from a DVD backup in the project owner's collection",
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
                'alt' => "The scene selection menu of the same DVD, with the highlight moved by the arrow keys to the chapter group 31–35.",
                'caption' => "Moving the highlight · Captured in Bånder from a DVD backup in the project owner's collection",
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
                'alt' => "The DVD's scene selection page for chapters 31 to 35, with the main menu button highlighted.",
                'caption' => "Scene selection · Captured in Bånder from a DVD backup in the project owner's collection",
            ],
        ],
    ],
    'guide' => [
        'needs' => 'A Bånder instance whose server encodes video, with a DVD backup in a movie library. Bånder is pre-release; install it from pre-built Docker Compose images or build from source, and the <a href="/docs/operator-guide/getting-started/installation/">installation guide</a> has the steps.',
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
        'The worker encodes each menu screen before it shows it, so a menu takes a moment to appear the first time. A menu opened again comes from the cache.',
        'An open disc menu counts as one of your video sessions, and a menu left without input for ten minutes closes.',
        'Blu-ray menus have run only on test discs made for the project; no real Blu-ray disc has been tested yet.',
        "Part of the December 2026 security review of disc playback is still open. Its remaining fixes, among them limits on the code a Blu-ray disc's BD-J menus run, wait on decisions.",
        'Disc titles list only the disc\'s own picture subtitles. Text subtitle streams on a disc and subtitle files beside a disc backup are not offered.',
    ],
    'manual' => [
        ['label' => 'Operator guide: disc menus', 'href' => '/docs/operator-guide/media/transcoding/#disc-menus'],
    ],
];
