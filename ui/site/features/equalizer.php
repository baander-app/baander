<?php

declare(strict_types=1);

return [
    'name' => 'Equalizer',
    'summary' => 'Shape the sound for your headphones and your speakers, and keep a profile for each.',
    'description' => "Bånder's equalizer: presets, ten bands or parametric control, compression, stereo width and crossfeed, A/B comparison and a profile for each device.",
    'headline' => 'Find your sound.',
    'lead' => [
        "Headphones and speakers sound different, so Bånder lets you keep a sound for each. Start from a preset or shape it yourself, compare two versions, and save the one you like as an account profile. Select it on another signed-in device, or assign it to an output so Bånder can restore it when you come back.",
    ],
    'hero' => [
        'picture' => 'equalizer-window',
        'alt' => "Bånder's equalizer page: the input analyzer showing a spectrum, the presets and the device profiles, with the player bar along the bottom.",
        'caption' => 'The equalizer · Captured in Bånder with sample music',
    ],
    'tour' => [
        [
            'id' => 'bands',
            'heading' => 'A starting point.<br>Then your own adjustments.',
            'text' => [
                'Choose a preset and move the ten bands until it sounds right. Then capture your settings as A, change something, capture B, and switch between the two to compare.',
            ],
            'figure' => [
                'picture' => 'equalizer-compare',
                'alt' => 'The ten frequency bands with a preset adjusted, above the A/B Compare card with both slots filled.',
                'caption' => 'Bands and A/B · Captured in Bånder with sample music',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'parametric',
            'heading' => 'See the shape of your EQ.',
            'text' => [
                "Switch to the parametric view to work with the bands on a response curve. Drag a point to change its frequency and gain, and read the selected band's frequency, gain and Q beside it.",
                'The curve draws all the bands together, so a boost in one place and a cut in another show in one view.',
            ],
            'figure' => [
                'picture' => 'equalizer-curve',
                'alt' => 'The parametric equalizer: a response curve with a point for each band and a readout of the selected band.',
                'caption' => 'Parametric EQ · Captured in Bånder with sample music',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'processing',
            'heading' => 'More than frequency bands.',
            'text' => [
                "Set the compressor's threshold, ratio, knee, attack and release. Change the stereo width, or switch on crossfeed for headphone listening.",
                'A loudness contour and master gain set the level, with optional normalization to a loudness target.',
            ],
            'figure' => [
                'picture' => 'equalizer-dynamics',
                'alt' => 'The Processing card: a compressor with five sliders, stereo width, crossfeed, loudness and master gain with normalization.',
                'caption' => 'Processing · Captured in Bånder with sample music',
            ],
        ],
        [
            'id' => 'profiles',
            'heading' => 'Keep what works.',
            'text' => [
                'When it sounds right, create a named profile: one for your headphones, another for your speakers. The new profile captures your settings and is available on your other signed-in devices.',
                'Assign a profile to an output in Output profiles. If the browser cannot identify your headphones, give the output a name and select it manually. Named outputs keep the browser’s default audio route.',
                'Export a complete Bånder profile to share it, or import a supported parametric correction. Correction text carries preamp and filters; use the Bånder format to keep the other processing settings too.',
            ],
            'figure' => [
                'picture' => 'equalizer-device-profiles',
                'alt' => 'The Device Profiles card listing two named profiles.',
                'caption' => 'Device profiles · Captured in Bånder with sample music',
            ],
        ],
    ],
    'guide' => [
        'needs' => 'A Bånder instance with music in its library. Bånder is pre-release; install it from pre-built Docker Compose images or build from source, and the <a href="/docs/operator-guide/getting-started/installation/">installation guide</a> has the steps.',
        'steps' => [
            ['title' => 'Play a song', 'text' => 'Start any track, so there is sound to shape.'],
            ['title' => 'Open the equalizer', 'text' => 'Choose the <strong>Playback destination</strong> button in the player bar, then <strong>Equalizer</strong>. It is also in <strong>Settings</strong>.'],
            ['title' => 'Start from a preset', 'text' => 'Pick one under <strong>Presets</strong>, then move the bands until it sounds right.'],
            ['title' => 'Create a profile', 'text' => 'Under <strong>EQ Profiles</strong>, choose <strong>+ New</strong> and name the profile. Creating it saves the current settings. Use <strong>Save</strong> after later edits.'],
            ['title' => 'Assign an output', 'text' => 'Under <strong>Output profiles</strong>, choose an audio output from the browser picker or its available outputs, or name one manually, select its profile and choose <strong>Assign profile</strong>.'],
        ],
    ],
    'limits' => [
        'The equalizer runs in the browser playing the music. Select or assign the account profile on each playback device. Saved profile edits reach active sessions using that profile.',
        'Recognized output selection depends on browser support and permission. A manually named output changes the correction on the default audio route; it does not switch physical hardware.',
        'Text correction import supports peaking filters and low and high shelves with center frequency, gain and Q. Unsupported commands are reported before import.',
        'The input analyzer shows the signal before EQ and gain. It does not measure what your headphones or speakers put out.',
    ],
    'manual' => [
        ['label' => 'Developer guide: user preferences', 'href' => '/docs/developer-guide/contexts/user-preference/'],
    ],
];
