<?php

declare(strict_types=1);

return [
    'name' => 'Move between devices',
    'summary' => 'Start an album at your desk and hear the rest in the kitchen, from the same place in the same queue.',
    'menu' => 'Start at your desk, go on in the kitchen',
    'description' => 'Move what Bånder plays to another browser or app signed in to your account, control it from the first, and bring it back. Safari offers AirPlay too.',
    'headline' => 'Start in one room.<br>Keep listening in another.',
    'lead' => [
        'You start an album at your desk and want to hear the rest in the kitchen. Any browser tab signed in to your Bånder account can take over, and so can the <a href="/features/native-client/">desktop and TV app</a>: the song, the queue and the position move to it, and so does whether it was playing or paused.',
    ],
    'hero' => [
        'picture' => 'destinations-window',
        'alt' => 'Bånder with the playback destination menu open: this browser, the other signed-in browsers by name with one marked active, and an entry that returns playback to this browser.',
        'caption' => 'Destinations · Captured in Bånder with sample music',
    ],
    'tour' => [
        [
            'id' => 'move',
            'heading' => 'Send it to another browser.',
            'text' => [
                'The <a href="/features/player/">player</a> bar has a small screen icon beside the volume. It opens a menu of the places your account can play right now: this browser, and every other browser tab or app where you are signed in.',
                'Choose one. The music stops here and carries on there, from the same position in the same queue. Films move too.',
            ],
            'figure' => [
                'picture' => 'destinations-menu',
                'alt' => 'The playback destination menu before a move: this browser marked active, and the other signed-in browsers listed by name.',
                'caption' => 'Before the move',
            ],
        ],
        [
            'id' => 'control-and-return',
            'heading' => 'Keep the controls.<br>Bring it back.',
            'text' => [
                'After the move, the first browser still shows the song. Pause it there, and the other browser follows.',
                'When you are back at your desk, open the menu and choose <strong>Return playback to this browser</strong>.',
            ],
            'figure' => [
                'picture' => 'destinations-return',
                'alt' => 'The playback destination menu after a move: another browser marked active, the Return playback to this browser entry and a note about sound processing.',
                'caption' => 'After the move',
            ],
        ],
        [
            'id' => 'airplay',
            'heading' => 'In Safari, AirPlay too.',
            'text' => [
                "On an iPhone or a Mac, the same menu in Safari has an entry <strong>AirPlay…</strong> that opens the system's own list of receivers. The song or film goes on there from the same position.",
                "The receiver plays the sound as it comes from the file or the stream. Bånder's equalizer and this browser's volume do not reach it.",
            ],
        ],
    ],
    'guide' => [
        'needs' => 'two browsers signed in to the same Bånder account on a server with music in its library.',
        'steps' => [
            ['title' => 'Sign in twice', 'text' => 'Open Bånder in a second browser, sign in with the same account and leave it open.'],
            ['title' => 'Play a song', 'text' => 'In the first browser, start any track. If a <strong>Settings conflict</strong> dialog appears in either browser, choose one of its two answers to close it.'],
            ['title' => 'Open the destination menu', 'text' => 'In the player bar, press the screen icon beside the volume. The menu is headed <strong>Playback destination</strong>.'],
            ['title' => 'Pick the other browser', 'text' => 'It is listed by its browser and system, for example <em>Firefox on Linux</em>. The song carries on there.'],
            ['title' => 'Bring it back', 'text' => 'Open the menu again and choose <strong>Return playback to this browser</strong>.'],
        ],
    ],
    'planned' => [
        ['title' => 'Chromecast and DLNA are in development.', 'text' => 'The published images do not offer them. Chromecast needs a web build of your own with a registered receiver application. DLNA needs a companion program in your home network, built from source. Neither has been tried on a receiver yet.'],
    ],
    'limits' => [
        'A destination has to be open and signed in to your account. A browser that nobody has touched since the page loaded can refuse to start. Tap the page there once.',
        "Sound processing and volume belong to the player that plays. This browser's <a href=\"/features/equalizer/\">equalizer</a> does not apply to music playing somewhere else.",
        'When the browser that is playing crashes or loses its connection, the others wait about 30 seconds before the menu offers <strong>Play here anyway</strong>.',
        'AirPlay has not been tried on a physical receiver yet. The receiver must reach the media itself, over the same network, and the route ends when Safari suspends or closes the tab.',
    ],
    'manual' => [
        ['label' => 'Operator manual: playback destinations', 'href' => '/docs/operator-guide/media/playback-destinations/'],
        ['label' => 'Operator manual: Subsonic-compatible music apps', 'href' => '/docs/operator-guide/media/subsonic-api/'],
        ['label' => 'Developer guide: sessions and playback transfer', 'href' => '/docs/developer-guide/contexts/session/'],
    ],
];
