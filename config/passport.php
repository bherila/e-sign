<?php

/*
 * Passport, as the agent authorization server (issue #242). The authorization-server profile
 * itself (PKCE, dynamic registration, resource audiences, discovery) is
 * `bherila-auth.oauth_server`; this file holds what Passport reads directly.
 */
return [

    // The consent screen is for a person signed in to the web console.
    'guard' => 'web',

    // Passport registers no routes of its own here: routes/oauth.php declares the authorization
    // and token routes with the agent preset's middleware and e-sign's consent step.
    'middleware' => [],

    // The RSA key pair access tokens are signed with. PEM text in the environment (a literal
    // "\n" stands for a newline, so each fits on one line of an env file), or, when these are
    // empty, storage/oauth-private.key and storage/oauth-public.key as written by
    // `php artisan passport:keys`. Never committed; docs/operations/agent-oauth.md says where
    // each deployment keeps them.
    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'connection' => env('PASSPORT_CONNECTION'),

];
