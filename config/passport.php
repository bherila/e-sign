<?php

use App\Http\Middleware\OAuth\PrepareAgentAuthorization;
use BWH\Auth\OAuth\Server\AgentOAuthServer;

/*
 * Passport, as the agent authorization server (issue #242). The authorization-server profile
 * itself (PKCE, dynamic registration, resource audiences, discovery) is
 * `bherila-auth.oauth_server`; this file holds what Passport reads directly.
 */
return [

    // The consent screen is for a person signed in to the web console.
    'guard' => 'web',

    // On every /oauth/* route Passport registers: the profile's kill switch, PKCE and resource
    // binding, then e-sign's own step for the consent screen and its approval — who may
    // connect an agent at all, and the workspace the person picks
    // (App\Http\Middleware\OAuth\PrepareAgentAuthorization).
    'middleware' => AgentOAuthServer::passportMiddleware([PrepareAgentAuthorization::class]),

    // The RSA key pair access tokens are signed with. PEM text in the environment (a literal
    // "\n" stands for a newline, so each fits on one line of an env file), or, when these are
    // empty, storage/oauth-private.key and storage/oauth-public.key as written by
    // `php artisan passport:keys`. Never committed; see docs/deploy-docker.md and
    // docs/deploy-cpanel.md for where each deployment keeps them.
    'private_key' => env('PASSPORT_PRIVATE_KEY'),

    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    'connection' => env('PASSPORT_CONNECTION'),

];
