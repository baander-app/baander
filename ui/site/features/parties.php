<?php

declare(strict_types=1);

return [
    'name' => 'Watch parties and jams',
    'summary' => 'Watch a film or play music together, everybody on their own screen and all at the same place.',
    'menu' => 'Press play, and it plays for everybody',
    'description' => 'Watch a film or listen to music together in Bånder: everybody plays on their own device, in step with the others, and joins from an invitation.',
    'headline' => 'Press play<br>for everybody.',
    'lead' => [
        'The friends you would watch this film with live in three different towns. In a Bånder party, each of you plays it on your own screen. It starts, pauses and jumps for all of you together, and everybody can add what comes next from their own libraries.',
    ],
    'hero' => [
        'picture' => 'parties',
        'alt' => 'A watch party: the film on the left, and a panel on the right with the people who take part, the queue and the controls of the host.',
        'caption' => 'A watch party · Captured in Bånder with sample accounts · Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
    ],
    'tour' => [
        [
            'id' => 'in-step',
            'heading' => 'Nobody misses the start.',
            'text' => [
                'Before a film begins, the party shows who has loaded it, and the host presses <strong>Start</strong> once everybody is ready. If one connection stutters, the party can wait up to 30 seconds. The host switches that on with <strong>Wait for everyone</strong>.',
                'Do you want to see a scene again on your own? As long as only the host has the controls, your own pause or jump leaves the party running. <strong>Back to the party</strong> takes you to where the others are.',
            ],
        ],
        [
            'id' => 'jam',
            'heading' => 'For music, start a jam.',
            'text' => [
                'A jam has one queue for all of you. Everybody adds songs and albums from their own libraries, and the others hear them through the party.',
                'Afterwards you see what was played, and you can save the songs that are in your libraries as a playlist.',
            ],
            'figure' => [
                'picture' => 'parties-jam',
                'alt' => 'A jam beside the music library: the song that plays, who added it, the songs that follow and the people who listen.',
                'caption' => 'A jam',
            ],
        ],
        [
            'id' => 'rooms',
            'heading' => 'The same group again?',
            'text' => [
                'Give it a party room, with a name and a link that stays the same. Everybody you have invited to one of its parties joins the next one straight from there.',
                'A friend without an account can come as a guest. A super administrator creates the guest account and decides when it ends.',
            ],
            'figure' => [
                'picture' => 'parties-room',
                'alt' => "A party room's page: its name, its owner, the watch party that is on with the button to join it, and the parties that took place in it.",
                'caption' => 'A party room',
            ],
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server with films or music, and an account on it for everybody who takes part.',
        'steps' => [
            ['title' => 'Start the party', 'text' => 'Open the menu of a film or an episode and choose <strong>Start a watch party</strong>. For a song or an album it is <strong>Start a jam</strong>.'],
            ['title' => 'Invite people', 'text' => 'Find them by name in the party panel, or send them the link with <strong>Copy link</strong>. Somebody who has the link and no invitation asks to join, and you let them in.'],
            ['title' => 'Press Start', 'text' => 'The <strong>Ready check</strong> counts who has loaded the film. Choose <strong>Start</strong>, or <strong>Start anyway</strong> if you do not want to wait.'],
            ['title' => 'Share the controls', 'text' => 'Switch on <strong>Everyone controls playback</strong> if the others may pause and jump for all of you.'],
        ],
    ],
    'limits' => [
        'A party holds ten people. Each needs an account or a guest account on your server, and a way to reach it: a server that answers only in your home network keeps the party at home.',
        'Films that have to be converted are converted for each person, for four at a time unless you change the setting; a fifth gets no picture until a place is free. Without a graphics card, our reference computer keeps up with about two.',
        'A party has no chat and no voice. People talk in the app they already use.',
        'In our tests in Chromium and Firefox, against a development server, somebody who joined late was within half a second of the others after 0.5 to 3.9 seconds. Over the internet, in Safari and on the iPhone it has not been measured.',
    ],
    'manual' => [
        ['label' => 'Operator manual: watch parties and jams', 'href' => '/docs/operator-guide/media/watch-parties/'],
        ['label' => 'Operator manual: guest accounts', 'href' => '/docs/operator-guide/media/watch-parties/#guest-accounts'],
        ['label' => 'Operator manual: reaching the server away from home', 'href' => '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/'],
    ],
];
