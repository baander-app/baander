<?php

declare(strict_types=1);

return [
    'name' => 'Native client',
    'summary' => 'Run Bånder in its own Qt window or on a TV, with playback and browsing in one process.',
    'description' => "Bånder's native Qt client runs the desktop shell and TV mode in one C++ process, with libmpv playback and display-sized artwork.",
    'headline' => 'A native window.<br>Playback close by.',
    'lead' => [
        "The browser is not the only place Bånder runs. The native client opens its own desktop window or a full-screen TV shell, plays through libmpv in the same process, and keeps the queue, the equalizer and your live sessions as you move around.",
    ],
    'hero' => [
        'manual' => 'part-2-developer-guide/development/native-client.md',
        'contains' => 'ui/qt/build/src/app/baander --mode desktop',
    ],
    'tour' => [
        [
            'id' => 'shells',
            'heading' => 'One client.<br>Two shells.',
            'text' => [
                'The desktop window carries the same sidebar, context panel and player bar as the web app. The TV shell fills the screen for a remote. Both live in one Qt process, so switching between them leaves playback, the queue and your live sessions running.',
                'Start either shell for one launch with <code>--mode desktop</code> or <code>--mode tv</code>. The client also answers <code>--help</code> and <code>--version</code> before it opens a window.',
            ],
        ],
        [
            'id' => 'playback',
            'heading' => 'Playback stays native.',
            'text' => [
                'Music and video play through libmpv in the client process. The custom DSP chain reads the same saved equalizer, dynamics, stereo width, crossfeed and loudness settings as the web player, and the video engine negotiates delivery, sidecar subtitles and refresh-rate matching on its own.',
                'A video opens as a full-screen player with its controls over the frames. On the Linux TV box the controls sit above mpv&rsquo;s native output; on macOS, Windows and Linux without a layer-shell compositor a Qt surface draws the libmpv frames.',
            ],
        ],
        [
            'id' => 'responsive',
            'heading' => 'Less work per tick.',
            'text' => [
                'A player position arrives from mpv many times a second. The native client coalesces those notifications into one UI update every 100 milliseconds, while a direct position read still returns the current playback time immediately. Progress bars, time labels and lyric lines update together instead of for every mpv event.',
                'Covers are requested at the size they appear on screen, scaled before they enter the cache and kept in Qt&rsquo;s image cache. The visualizer runs its animation timer only while it is visible and drawing particles; hidden full-screen lyrics pause in the background, and response plots repaint only when their settings change.',
            ],
        ],
    ],
    'guide' => [
        'needs' => 'A checkout of the repository with Qt 6.12 development packages, CMake, Ninja and a C++20 compiler. The Linux TV box also uses a media prefix; the <a href="/docs/developer-guide/development/native-client/#build-and-start">native client page</a> has the commands and the <a href="/docs/operator-guide/tv-box/">TV box guide</a> covers the kiosk package. Bånder is pre-release; install it from pre-built Docker Compose images or build from source, and the <a href="/docs/operator-guide/getting-started/installation/">installation guide</a> has the steps.',
        'steps' => [
            ['title' => 'Build the client', 'text' => 'Configure <code>ui/qt</code> with CMake and Ninja, then build the <code>baander</code> target.'],
            ['title' => 'Choose a shell', 'text' => 'Run the client with <code>--mode desktop</code> for a resizable window, or <code>--mode tv</code> for the full-screen TV shell.'],
            ['title' => 'Play from the queue', 'text' => 'Open an album or a movie and start it. The queue, equalizer, lyrics and live sessions stay available while you browse.'],
            ['title' => 'Use the TV box', 'text' => 'On a TV box, install the <code>baander-tv</code> RPM and set <code>server_url</code> in <code>/var/lib/baander/.config/baander/<wbr>box.conf</code> before the first boot.'],
        ],
    ],
    'limits' => [
        'The native client is pre-release and installs by building from source. Its Linux TV box package is the RPM built by <code>ui/qt/packaging/build-rpm.sh</code>; macOS DMG and Windows ZIP builds are produced from the native build and media prefix.',
        'Video and music playback through libmpv need a native media prefix. The client still builds and runs its interface tests without one, but has no mpv playback.',
        'The visualizer does not receive live audio FFT or RMS data from the Qt music engine. It shows the configured equalizer response, playback state and explicit unavailable notices for live analysis modes.',
        'The native client has no live FFT spectrum, and its macOS and Windows packages remain unqualified until signed and tested on those systems.',
    ],
    'manual' => [
        ['label' => 'Developer guide: native client', 'href' => '/docs/developer-guide/development/native-client/'],
        ['label' => 'Operator guide: TV box', 'href' => '/docs/operator-guide/tv-box/'],
    ],
];
