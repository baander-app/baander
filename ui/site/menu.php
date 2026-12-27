<?php

declare(strict_types=1);

// The top menu's entries besides the feature pages, which bring their own names, and the footer's
// links. Resources opens with what a person needs before the first start; a description says in one
// line what the page holds. The first entry is also the header's button.
return [
    'resources' => [
        [
            'title' => 'Install',
            'url' => '/docs/operator-guide/getting-started/installation/#one-command-install',
            'description' => 'One command on a Linux computer with Docker.',
        ],
        [
            'title' => 'What you need',
            'url' => '/docs/operator-guide/getting-started/system-requirements/',
            'description' => 'The host, its memory and what converting video costs.',
        ],
        [
            'title' => 'Move from another server',
            'url' => '/docs/operator-guide/getting-started/migrating-to-baander/',
            'description' => 'Bring your files, and see what you set up again.',
        ],
        [
            'title' => 'Invited to a server',
            'url' => '/#invited',
            'description' => 'Somebody sent you a link, and you only want to join.',
        ],
        [
            'title' => 'Operator manual',
            'url' => '/docs/operator-guide/',
            'description' => 'Set up, configure and maintain your server.',
        ],
        [
            'title' => 'Developer guide',
            'url' => '/docs/developer-guide/',
            'description' => 'The architecture, the conventions and how to contribute.',
        ],
        [
            'title' => 'Audio Core',
            'url' => '/bac/',
            'description' => "Bånder's own AAC and FLAC codecs, with measurements.",
        ],
    ],
    'footer' => [
        ['title' => 'Install', 'url' => '/docs/operator-guide/getting-started/installation/#one-command-install'],
        ['title' => 'Requirements', 'url' => '/docs/operator-guide/getting-started/system-requirements/'],
        ['title' => 'Manual', 'url' => '/docs/operator-guide/'],
        ['title' => 'Features', 'url' => '/features/'],
        ['title' => 'Source', 'url' => 'https://github.com/baander-app/baander'],
        ['title' => 'Report a problem', 'url' => 'https://github.com/baander-app/baander/issues'],
        ['title' => 'Apache-2.0 license', 'url' => 'https://github.com/baander-app/baander/blob/master/LICENSE.md'],
    ],
];
