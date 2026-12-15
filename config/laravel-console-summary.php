<?php

return [

    // Hidden from the help screen, but still runnable.
    'hide' => ['list', 'tinker'],

    'binary' => 'blacklabs',

    // Help screen sections, in display order. Unlisted commands appear under "OTHER".
    'groups' => [
        'RELEASES' => [
            'create-release-branch',
            'remerge-release-branch',
            'deploy-to-production',
        ],
        'SITES (FORGE)' => [
            'show-site-branches',
            'update-site-branch-and-deploy',
        ],
        'LOCAL GIT' => [
            'checkout',
            'recent-diffs-for-file',
        ],
        'SETUP' => [
            'app:store-forge-api-token',
            'app:list-orgs',
            'app:store-forge-org-id',
            'self-update',
        ],
    ],

];
