<?php

use BWH\Auth\OAuth\Server\AgentOAuthServer;

/*
|--------------------------------------------------------------------------
| The agent authorization server's machine endpoints (issue #242)
|--------------------------------------------------------------------------
|
| Discovery and dynamic client registration, from bherila/auth-laravel's agent preset:
|
|   GET  /.well-known/oauth-authorization-server              RFC 8414 metadata
|   GET  /.well-known/oauth-protected-resource/api/v1         RFC 9728, the REST API
|   GET  /.well-known/oauth-protected-resource/api/v1/mcp     RFC 9728, the MCP endpoint
|   POST /oauth/register                                      RFC 7591, public clients only,
|                                                             throttled to 10 an hour per address
|
| Outside the `web` group (no session, no CSRF: machines call these). The authorization and
| token endpoints themselves are Passport's own routes, with the preset's middleware from
| config/passport.php. Every one of them is a 404 while OAUTH_SERVER_ENABLED is off.
|
| docs/api/mcp-v1.md "Connecting with OAuth" walks a client through them.
|
*/

AgentOAuthServer::routes();
