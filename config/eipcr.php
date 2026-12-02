<?php

return [
    // E-IPCR serves MMSU's teaching personnel only. Existing non-teaching accounts and IPCRs are kept
    // (viewable, finishable), but no new non-teaching accounts, templates or IPCRs can be created.
    'teaching_only' => (bool) env('EIPCR_TEACHING_ONLY', true),

    // Shown on the login page only when APP_ENV=local. Password for all: "password".
    'sample_accounts' => [
        'sofia.mendoza@mmsu.test',
        'luis.navarro@mmsu.test',
        'daniel.ramos@mmsu.test',
        'elena.flores@mmsu.test',
        'andrea.cruz@mmsu.test',
        'mika.santos@mmsu.test',
        'alex.rivera@mmsu.test',
    ],
];
