<?php

declare(strict_types=1);

return [
    'name' => 'Movies',
    'summary' => 'Your films by poster and title, picked up where you stopped, with subtitles and the quality you choose.',
    'menu' => 'Your films, picked up where you stopped',
    'description' => "Bånder's film library: find a film by genre, year or whether you have seen it, go on where you stopped, and choose quality, sound and subtitles.",
    'headline' => 'Your films,<br>ready for tonight.',
    'lead' => [
        'It is Friday evening, and nobody can agree on what to watch. Bånder lays out your films by poster and title. Look through them together, choose one, and it plays in the browser, from the start or from where you stopped.',
    ],
    'hero' => [
        'picture' => 'movies',
        'alt' => 'The home page of the movies: Big Buck Bunny featured with a wide picture and its story, and a row of films to go on with below it.',
        'caption' => 'The movies · Captured in Bånder with sample films · Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
    ],
    'tour' => [
        [
            'id' => 'find',
            'heading' => 'Something you have not seen.',
            'text' => [
                '<strong>All Movies</strong> narrows the shelf down by title, genre and year, or to the films you have not watched yet. Sort them by title, by year, by rating or by what came in last.',
                'The film you fell asleep to is on the home page of the movies, under <strong>Continue Watching</strong>. It goes on from the same place, on another device too.',
            ],
            'figure' => [
                'picture' => 'movies-browse',
                'alt' => 'The All Movies page: a grid of film posters with titles and years, and fields for a title, a genre, a year and the watched state above it.',
                'caption' => 'All Movies · Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'details',
            'heading' => 'Open a film.',
            'text' => [
                'Its page has the poster, the story, the length and the people in it. Choose a name and you see what else of theirs you own.',
                'Do you have the same film twice, or its trailers and deleted scenes? The page offers each version, and the extras stand in a row of their own.',
            ],
            'figure' => [
                'picture' => 'movies-details',
                'alt' => "The page of the film The Orchard Machine: its poster and title over a wide picture, a Play button, how much of it was watched, the story and the credits.",
                'caption' => "A film's page",
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'player',
            'heading' => 'Choose how it plays.',
            'text' => [
                'Point at the timeline to see roughly where you are, or jump from chapter to chapter. <strong>Settings</strong> has the quality, the audio track and the subtitles, from the file itself or from a subtitle file beside it.',
                'Bånder asks your browser what it can play. It sends the file as it is when that works, and otherwise a copy in another container or a converted stream.',
            ],
            'figure' => [
                'picture' => 'movies-player',
                'alt' => 'The video player: a film with its timeline, the time left and the buttons for playback, volume, chapters, settings and full screen.',
                'caption' => 'The player · Big Buck Bunny: Blender Foundation | www.blender.org, CC BY 3.0',
            ],
            'layout' => 'wide',
        ],
        [
            'id' => 'titles',
            'heading' => 'Titles come from your files.',
            'text' => [
                'A scan reads a film\'s title and year from the name of its file or folder, such as <code>Movie (1995).mkv</code>. The poster, the story and the cast come from files beside the film, or from TMDB if you put a key of your own into the server\'s configuration. With a key, Bånder looks up every new film there by itself.',
                'An administrator reviews the films that Bånder could not match with certainty, and chooses the right one.',
            ],
        ],
    ],
    'guide' => [
        'needs' => 'a Bånder server, an administrator account and films in the media volume of the server.',
        'steps' => [
            ['title' => 'Add your films', 'text' => 'Copy them into the media volume as the installation guide shows. Under <strong>Admin</strong>, <strong>Library</strong>, choose <strong>Add Library</strong>, set the <strong>Type</strong> to Movie, and scan the new library.'],
            ['title' => 'Switch to the movies', 'text' => 'Choose <strong>Movies</strong> among the icons at the top of the sidebar, then <strong>All Movies</strong>.'],
            ['title' => 'Play one', 'text' => 'Open a film and choose <strong>Play</strong>.'],
            ['title' => 'Change what you see and hear', 'text' => 'In the player, open <strong>Settings</strong> for the quality, the audio track and the subtitles.'],
        ],
    ],
    'limits' => [
        'A film plays as it is when your browser knows its format. Other films need a server that converts video; without it, the page says why a film does not play.',
        'Converting takes power. Our reference computer, an AMD Ryzen 7 5800X3D, keeps about two 1080p conversions going on its processor alone. A graphics card carries more.',
        'Without a TMDB key and without files beside the film, you see the title from the file name and no poster.',
        'TV series play too, from libraries of their own. That part is newer and less complete than the films.',
    ],
    'manual' => [
        ['label' => 'Operator manual: how a film is delivered', 'href' => '/docs/operator-guide/media/transcoding/'],
        ['label' => 'Operator manual: naming and matching films and series', 'href' => '/docs/operator-guide/media/video-matching/'],
        ['label' => 'Operator manual: hardware acceleration', 'href' => '/docs/operator-guide/media/hardware-acceleration/'],
    ],
];
