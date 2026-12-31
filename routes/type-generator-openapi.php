<?php

/*
 * The type generator loads this file instead of its own routes. Its API page at /api/openapi
 * runs scripts from a public CDN on the app's address, so production does not have it.
 */
if (! app()->isProduction()) {
    require base_path('vendor/martinpham/laravel-type-generator/src/routes/routes.php');
}
