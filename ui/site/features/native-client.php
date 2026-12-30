<?php

declare(strict_types=1);

return [
    'name' => 'Desktop and TV app',
    'summary' => 'Bånder in a window of its own on your desk, and full screen on the TV with a remote.',
    'menu' => 'For Linux, built from its source code',
    'description' => "Bånder's app for the desktop and the TV: music, films and series in a window of its own, downloads to watch offline, and a TV mode for a remote.",
    'headline' => 'A window on your desk.<br>The TV in the evening.',
    'lead' => [
        "By day you want music while you work, and in the evening a film on the big screen. Bånder's own app does both. It has a window for the desktop, and a full-screen mode for the TV that you steer with a remote.",
    ],
    'hero' => [
        'picture' => 'desktop-app',
        'alt' => "Bånder's desktop app: a window with the sidebar, the music library and the player bar along the bottom.",
        'caption' => 'The desktop window · Captured in the Bånder app with sample music',
    ],
    'tour' => [
        [
            'id' => 'desktop',
            'heading' => 'All of your library,<br>outside the browser.',
            'text' => [
                'The desktop window has the pages you know from the web app: music, films, series, playlists, watch parties, radio, settings and, for administrators, the administration. A film opens inside the window and can fill the screen.',
                'The play key of your keyboard works, and on a desktop with a tray, the music goes on after you close the window. The equalizer uses the same <a href="/features/equalizer/">profiles</a> as the web app.',
            ],
            'figure' => [
                'picture' => 'desktop-app-film',
                'alt' => 'A film playing inside the window of the desktop app, with the timeline and the playback controls below the picture.',
                'caption' => 'A film in the window · Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'downloads',
            'heading' => 'Take a film with you.',
            'text' => [
                "Choose <strong>Download…</strong> in the menu of a film or an episode, and the app keeps it as a file on your computer. It plays without a connection to your server, and the app offers sizes and qualities that your computer can play.",
                'Where you stopped is saved, and goes to your account when you are back online.',
            ],
        ],
        [
            'id' => 'tv',
            'heading' => 'On the TV,<br>with a remote.',
            'text' => [
                'The TV mode fills the screen with large tiles and text you can read from the sofa. A TV remote, a gamepad or the arrow keys move through them. Every row shows covers, and what you started stands first. Radio, podcasts and audiobooks are there too.',
                "Everybody at home has their own entry. You sign in once, by approving a code from your phone, and after that the TV asks who is listening. You can lock your entry with a PIN. Watch a film together, and it counts as seen for each of you.",
            ],
            'figure' => [
                'picture' => 'tv-mode',
                'alt' => 'The movies in the TV mode: a row of films to go on with, each with a bar that shows how far it was watched, the first of them, Big Buck Bunny, framed for the remote, and a row of the newest films below it.',
                'caption' => 'The movies in the TV mode · Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
            ],
            'layout' => 'wide',
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server and a computer with Linux. The app has no download yet. Today you build it from its source code, which asks for some experience with building software.',
        'steps' => [
            ['title' => 'Build the app', 'text' => 'The <a href="/docs/developer-guide/development/native-client/#build-and-start">manual</a> has the commands.'],
            ['title' => 'Name your server', 'text' => 'Enter its address when the app starts for the first time. A server that announces itself in your home network is listed there, if you have switched that on.'],
            ['title' => 'Sign in and play', 'text' => 'Use the account you have in the web app. Your libraries and playlists are there.'],
            ['title' => 'Switch to the TV mode', 'text' => 'Choose <strong>Switch to TV Mode</strong> in the menu of the title bar, or press <kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>M</kbd>. Approve the code it shows from your phone or the web app.'],
        ],
    ],
    'planned' => [
        ['title' => 'Android is in development.', 'text' => 'An app of its own for Android phones, tablets and TVs plays music, radio, films and series, on phones and tablets audiobooks and podcasts too. It has no release yet.'],
    ],
    'limits' => [
        'You cannot download the app yet. Until its first release, it has to be built from source, on Linux. The packages for macOS and Windows have not been built or tried.',
        "The TV's own remote needs a USB HDMI-CEC adapter on the computer. The TV mode has no parties, downloads, magazines or administration.",
        'The TV mode has not been checked on a real TV box yet: neither HDR and surround sound nor the remote or a gamepad.',
        'The desktop window cannot use a passkey, so an account without a password signs in in the web app. The TV mode works with such an account.',
    ],
    'manual' => [
        ['label' => 'Developer guide: native client', 'href' => '/docs/developer-guide/development/native-client/'],
        ['label' => 'Operator manual: offline downloads', 'href' => '/docs/operator-guide/media/offline-downloads/'],
        ['label' => 'Operator manual: TV box', 'href' => '/docs/operator-guide/tv-box/'],
    ],
];
