<?php

declare(strict_types=1);

return [
    'name' => 'Playlists',
    'summary' => 'Collect songs into playlists and share them with other people on your server.',
    'menu' => 'Choose the songs, then share the list',
    'description' => "Bånder's playlists: choose the songs yourself, play a playlist from its own page, share it with other accounts on your server and let them change it too.",
    'headline' => 'Choose the songs.<br>Share the list.',
    'lead' => [
        'Some songs belong together, whatever albums they came from. Put them in a playlist, play it from its own page, and share it with other people on your server. Switch on collaboration and they can change the songs too.',
    ],
    'hero' => [
        'picture' => 'playlists-window',
        'alt' => "A playlist's page: its name and description, the number of songs and their total time, Play all and Share buttons, and the songs in order.",
        'caption' => 'A playlist · Captured in Bånder with sample music',
    ],
    'tour' => [
        [
            'id' => 'add-songs',
            'heading' => 'Add songs as you find them.',
            'text' => [
                "On an <a href=\"/features/library/\">album's page</a>, right-click a song and point to <strong>Add to Playlist</strong>. Your playlists are listed there, so one more click adds the song.",
                '<strong>Choose Playlist…</strong> lets you search your playlists or name a new one. An album goes in the same way, with all its songs.',
                "On the playlist's own page, drag a song by its handle to another place, or take it out with the × on its row.",
            ],
            'figure' => [
                'picture' => 'playlists-add',
                'alt' => 'The Add to Playlist dialog: a search field, the list of playlists and a field for naming a new one.',
                'caption' => 'Add to Playlist',
            ],
        ],
        [
            'id' => 'share',
            'heading' => 'Share it with someone.',
            'text' => [
                'A new playlist is in your list alone; an administrator can open it too. On its page, <strong>Share</strong> opens a dialog where you paste the public id of another account on the server and choose <strong>Add</strong>. That person now has the playlist in their own list and can play it.',
                'To let them add, move and remove songs, switch on <strong>Let collaborators edit</strong>.',
            ],
            'figure' => [
                'picture' => 'playlists-share',
                'alt' => 'The Share playlist dialog: a Let collaborators edit switch, the list of collaborators, a field for a public id and your own public id with a Copy button.',
                'caption' => 'Share playlist',
            ],
        ],
        [
            'id' => 'shared-with-you',
            'heading' => 'On the other side.',
            'text' => [
                'The person you shared with finds the playlist under <strong>Playlists</strong>, marked <strong>Shared with you</strong>, and plays it from the same kind of page. <strong>Leave playlist</strong> takes it off their list.',
            ],
            'figure' => [
                'picture' => 'playlists-shared',
                'alt' => "Another account's Playlists page, where one playlist carries a Shared with you label.",
                'caption' => 'Shared with you',
            ],
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder account on a server with music in its library, and a second account there to share with.',
        'steps' => [
            ['title' => 'Create a playlist', 'text' => 'Choose <strong>Playlists</strong> in the sidebar and press the <strong>+</strong> beside the heading. Type a name and choose <strong>Create</strong>.'],
            ['title' => 'Add songs', 'text' => 'Open an album, right-click a song, point to <strong>Add to Playlist</strong> and choose your playlist.'],
            ['title' => 'Put it in order', 'text' => 'Open the playlist from <strong>Playlists</strong> and drag a song by its handle, or press the × on its row to take it out.'],
            ['title' => 'Play it', 'text' => 'Choose <strong>Play all</strong>.'],
            ['title' => 'Share it', 'text' => "Choose <strong>Share</strong>, paste the other person's public id and choose <strong>Add</strong>. They find their id under <strong>Your public id</strong> when they open <strong>Share</strong> on a playlist of their own."],
        ],
    ],
    'limits' => [
        'The create form has a <strong>Smart playlist</strong> switch. Bånder stores the rules entered there and does not evaluate them, so the rules select no music.',
        'You share a playlist with specific accounts on the same server, one public id at a time.',
        'A collaborator can add only songs that their own library access lets them see, and in a shared playlist, each person sees the songs their libraries include.',
    ],
    'manual' => [
        ['label' => 'Operator manual: who can share a playlist', 'href' => '/docs/operator-guide/administration/sessions-and-access/#who-can-change-the-catalog-and-who-can-share-a-playlist'],
    ],
];
