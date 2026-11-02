<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Running Application Slug
    |--------------------------------------------------------------------------
    |
    | Names this deployment, matching `applications.slug` in the control-plane
    | registry. Used by the billing subscription gate so that one application's
    | subscription/invoice can never block another application's tenant.
    |
    */
    'application_slug' => env('BILLING_APP_SLUG', 'sidbm'),
];
