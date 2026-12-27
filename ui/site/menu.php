<?php

declare(strict_types=1);

// The top menu besides the feature pages, which bring their own names and lines, and the footer.
// A description is the entry's line: what a person gets behind it, short enough for one line in the
// panel. An address has the same name in the menu and in the footer.
//
// 'phone' says what the phone menu does with an entry: the header's button stands for 'button' there,
// and 'apart' stands open to view between the features and the folds of Get started.
return [
    'picture' => [
        'name' => 'library-albums',
        'alt' => 'Albums in Bånder: covers in a grid, with the genres above them. The albums are invented samples.',
    ],
    'features' => 'Also TV series, radio, lyrics, music apps',
    'started' => [
        [
            'id' => 'set-up',
            'title' => 'Set up',
            'entries' => [
                [
                    'title' => 'Install',
                    'url' => '/docs/operator-guide/getting-started/installation/#one-command-install',
                    'description' => 'One command on a Linux computer with Docker',
                    'phone' => 'button',
                ],
                [
                    'title' => 'What you need',
                    'url' => '/docs/operator-guide/getting-started/system-requirements/',
                    'description' => 'A Linux computer, memory and disk space',
                ],
                [
                    'title' => 'Try it beside your server',
                    'url' => '/docs/operator-guide/getting-started/migrating-to-baander/',
                    'description' => 'The old one keeps running while you compare',
                ],
                [
                    'title' => 'Connect a phone or TV',
                    'url' => '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/',
                    'description' => 'Give your server an address they can reach',
                ],
                [
                    'title' => 'Invited to a server',
                    'url' => '/#invited',
                    'description' => 'Open the link, then sign in or be a guest',
                    'phone' => 'apart',
                ],
            ],
        ],
        [
            'id' => 'manuals',
            'title' => 'Manuals and code',
            'entries' => [
                [
                    'title' => 'Operator manual',
                    'url' => '/docs/operator-guide/',
                    'description' => 'Set up, configure and maintain your server',
                ],
                [
                    'title' => 'Developer guide',
                    'url' => '/docs/developer-guide/',
                    'description' => 'How the code is built, tested and changed',
                ],
                [
                    'title' => 'Contribute',
                    'url' => '/docs/developer-guide/contributing/contributing/',
                    'description' => 'From a branch to a pull request',
                ],
                [
                    'title' => 'Audio Core',
                    'url' => '/bac/',
                    'description' => "Bånder's own AAC and FLAC codecs, measured",
                ],
                [
                    'title' => 'Source code',
                    'url' => 'https://github.com/baander-app/baander',
                    'description' => 'Read it and change it, under Apache-2.0',
                ],
            ],
        ],
    ],
    'footer' => [
        [
            'id' => 'set-up',
            'title' => 'Set up',
            'links' => [
                ['title' => 'Install', 'url' => '/docs/operator-guide/getting-started/installation/#one-command-install'],
                ['title' => 'What you need', 'url' => '/docs/operator-guide/getting-started/system-requirements/'],
                ['title' => 'Try it beside your server', 'url' => '/docs/operator-guide/getting-started/migrating-to-baander/'],
                ['title' => 'Connect a phone or TV', 'url' => '/docs/operator-guide/getting-started/connecting-a-phone-or-tv/'],
                ['title' => 'Invited to a server', 'url' => '/#invited'],
            ],
        ],
        [
            'id' => 'manuals',
            'title' => 'Features and manuals',
            'links' => [
                ['title' => 'All features', 'url' => '/features/'],
                ['title' => 'Operator manual', 'url' => '/docs/operator-guide/'],
                ['title' => 'Developer guide', 'url' => '/docs/developer-guide/'],
                ['title' => 'Audio Core', 'url' => '/bac/'],
                ['title' => 'Design system', 'url' => '/design-system/'],
            ],
        ],
        [
            'id' => 'project',
            'title' => 'Project',
            'links' => [
                ['title' => 'Contribute', 'url' => '/docs/developer-guide/contributing/contributing/'],
                ['title' => 'Source code', 'url' => 'https://github.com/baander-app/baander'],
                ['title' => 'Report a problem', 'url' => 'https://github.com/baander-app/baander/issues'],
                ['title' => 'Apache-2.0 license', 'url' => 'https://github.com/baander-app/baander/blob/master/LICENSE.md'],
                ['title' => 'Third-party licenses', 'url' => '/licensing/'],
            ],
        ],
    ],
];
