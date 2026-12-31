<?php

declare(strict_types=1);

return [
    'description' => 'What Bånder does with your music, films, magazines and books: playing, disc menus, watch parties, an app for desktop and TV, and running the server.',
    'opening' => [
        'headline' => 'Play what you own.',
        'lead' => [
            'Bånder plays your music and films in the browser, on a computer or a phone. Listen by yourself, or start a party that everyone follows on their own device. All of it runs on a computer you control.',
        ],
    ],
    'groups' => [
        [
            'id' => 'listening',
            'title' => 'Listening',
            'lead' => 'Find an album by its cover, play it, and make it sound right on your headphones and speakers.',
            'picture' => [
                'picture' => 'library',
                'alt' => "Bånder's home page for music: a row of recently played songs, a row of albums and the player along the bottom.",
                'caption' => 'The music library, here with invented sample albums.',
            ],
            'pages' => ['library', 'player', 'equalizer', 'playlists'],
            'more' => [
                [
                    'name' => 'Internet radio',
                    'text' => 'Choose a country and star the stations you return to. The sound comes straight from the station, so the equalizer does not apply to it.',
                    'manual' => ['label' => 'How radio works', 'href' => '/docs/operator-guide/media/internet-radio/'],
                ],
                [
                    'name' => 'Lyrics',
                    'text' => 'A lyrics file beside a song shows in the player and follows the music when its lines are timed. Automatic fetching from LRCLIB is off until you switch it on.',
                    'manual' => ['label' => 'Add lyrics files', 'href' => '/docs/operator-guide/media/library-management/#lyrics-files'],
                ],
                [
                    'name' => 'Discover',
                    'text' => 'Rows of songs from your library that go with others, worked out on your own server. It is off by default, and its comparison by sound is not finished.',
                    'manual' => ['label' => 'How Discover works', 'href' => '/docs/operator-guide/media/discover/'],
                ],
                [
                    'name' => 'Audio formats',
                    'text' => 'A scan finds MP3, FLAC, Ogg, Opus, WAV, AAC, M4A, WMA and AIFF. Converting what a browser cannot play is off until you switch it on.',
                    'manual' => ['label' => 'All formats', 'href' => '/docs/operator-guide/media/library-management/#audio-formats'],
                ],
            ],
        ],
        [
            'id' => 'watching',
            'title' => 'Watching and reading',
            'lead' => 'Play your films, your series and your disc backups, with the menus the discs came with. Read your magazines, comics and books.',
            'picture' => [
                'picture' => 'movies',
                'alt' => 'The film library in Bånder: Big Buck Bunny featured with a wide picture, and a row of films to go on with below it.',
                'caption' => 'The film library, here with invented sample films. Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
            ],
            'pages' => ['movies', 'disc-menus', 'reading', 'books'],
            'more' => [
                [
                    'name' => 'TV series',
                    'text' => 'A scan sorts episodes into series and seasons by their file names, and you go on where you stopped. TV is newer here than films, and Skip Intro can miss short intros.',
                    'manual' => ['label' => 'How to name the files', 'href' => '/docs/operator-guide/media/video-matching/#arrange-the-files'],
                ],
                [
                    'name' => 'Subtitles and quality',
                    'text' => 'Choose a subtitle track from the file or from beside it, with the size and timing you need. Lower qualities for a slow connection need a server that converts video.',
                    'manual' => ['label' => 'How films reach your screen', 'href' => '/docs/operator-guide/media/transcoding/'],
                ],
            ],
        ],
        [
            'id' => 'together',
            'title' => 'Together',
            'lead' => 'Give the people you live with their own accounts, and watch or listen at the same time.',
            'picture' => [
                'picture' => 'parties',
                'alt' => 'A watch party in Bånder: a film, and beside it the people who take part and what plays next.',
                'caption' => 'A watch party. Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
            ],
            'pages' => ['parties'],
            'more' => [
                [
                    'name' => 'Accounts and library access',
                    'text' => 'Everyone signs in to an account of their own, and you choose which libraries it sees. Administrators see every library.',
                    'manual' => ['label' => 'Manage accounts', 'href' => '/docs/operator-guide/administration/user-management/'],
                ],
                [
                    'name' => 'Shared playlists',
                    'text' => 'Share a playlist with other accounts on your server and let them change it too. Each person sees the songs from libraries they may open.',
                    'manual' => ['label' => 'Who can share', 'href' => '/docs/operator-guide/administration/sessions-and-access/#who-can-change-the-catalog-and-who-can-share-a-playlist'],
                ],
                [
                    'name' => 'Guests',
                    'text' => 'A friend gets a link that works once, within 24 hours, and then joins your parties. A guest can start no party and download nothing.',
                    'manual' => ['label' => 'Invite a guest', 'href' => '/docs/operator-guide/media/watch-parties/#guest-accounts'],
                ],
                [
                    'name' => 'Notifications',
                    'text' => 'They appear in the app, and by email or webhook once you set those up. The web app cannot receive browser push yet.',
                    'manual' => ['label' => 'Set up notifications', 'href' => '/docs/operator-guide/administration/notifications/'],
                ],
            ],
        ],
        [
            'id' => 'devices',
            'title' => 'On your devices',
            'lead' => "Use the browser, Bånder's own app, or a music app that speaks the Subsonic-compatible API.",
            'picture' => [
                'picture' => 'desktop-app',
                'alt' => "Bånder's desktop app: a window with the sidebar, the music library and the player along the bottom.",
                'caption' => 'The desktop app on Linux. It has no download yet; you build it from source.',
            ],
            'pages' => ['native-client', 'destinations'],
            'more' => [
                [
                    'name' => "Your phone's browser",
                    'text' => 'The web app runs on a phone too. Your server needs an address the phone can reach, and the web app signs people in there only over HTTPS.',
                    'manual' => ['label' => 'Connect a phone or TV', 'href' => '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/'],
                ],
                [
                    'name' => 'Music apps',
                    'text' => 'Sign a Subsonic-compatible player in with a key you make for it. Three web players have been tried so far, and no phone app yet.',
                    'manual' => ['label' => 'Sign a music app in', 'href' => '/docs/operator-guide/media/subsonic-api/#sign-a-client-in-with-an-app-key'],
                ],
                [
                    'name' => 'Offline downloads',
                    'text' => 'The desktop app takes a film or an episode along, as the original file or a smaller one. The web app has no downloads, and there are none for songs.',
                    'manual' => ['label' => 'What you can download', 'href' => '/docs/operator-guide/media/offline-downloads/'],
                ],
                [
                    'name' => 'Android app',
                    'text' => 'An app for Android phones, tablets and TVs is in development and has no release yet. Apps for iPhone and Apple TV are planned.',
                    'planned' => true,
                    'manual' => ['label' => 'How you will get it', 'href' => '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/#the-android-app'],
                ],
            ],
        ],
        [
            'id' => 'running',
            'title' => 'Running it',
            'lead' => 'Choose the folders, see what the server is doing, and decide who gets in.',
            'picture' => [
                'picture' => 'administration',
                'alt' => 'The administration of Bånder: background jobs counted by status above a list with the name, state and duration of each.',
                'caption' => 'Background jobs in the administration.',
            ],
            'pages' => ['libraries', 'administration', 'console'],
            'more' => [
                [
                    'name' => 'Metadata matching',
                    'text' => 'Music matches against MusicBrainz once you switch it on. With a key of yours, Bånder looks up every new film at TMDB and every new series at TMDB or TheTVDB.',
                    'manual' => ['label' => 'Set up the sources', 'href' => '/docs/operator-guide/media/external-apis/'],
                ],
                [
                    'name' => 'Moving from another server',
                    'text' => 'Bånder only reads your folders, so your files stay as they are and the old server can keep running while you compare. Accounts, play history and playlists do not come along.',
                    'manual' => ['label' => 'Plan the move', 'href' => '/docs/operator-guide/getting-started/migrating-to-baander/'],
                ],
                [
                    'name' => 'Hardware encoding',
                    'text' => 'An AMD graphics card can convert video for you. Intel and NVIDIA are built in but not tried on their hardware yet, and an encoder that fails its test converts nothing.',
                    'manual' => ['label' => 'Choose an encoder', 'href' => '/docs/operator-guide/media/hardware-acceleration/'],
                ],
                [
                    'name' => 'Passkeys and two-factor sign-in',
                    'text' => 'Sign in with a passkey or a password, and add a code from an authenticator app. Passkeys need HTTPS and work only at the address they were made for.',
                    'manual' => ['label' => 'Set up sign-in', 'href' => '/docs/operator-guide/configuration/account-security/'],
                ],
            ],
        ],
    ],
    'outside' => ['developers'],
];
