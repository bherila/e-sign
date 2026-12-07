<?php

declare(strict_types=1);

namespace App\Domain\Identity\OAuth;

use RuntimeException;

/**
 * Opaque, stable references for log lines: the same person, or the same access token, always
 * gives the same value, and the value says nothing about who or what it is to anyone without the
 * application key.
 *
 *     person_ref  prs_<20 hex>   HMAC-SHA256 of the user's internal id
 *     token_ref   tok_<20 hex>   HMAC-SHA256 of the access token's id (its `jti`, Passport's row key)
 *
 * Keyed rather than a plain hash because the inputs are small integers and row keys an attacker
 * holding a log could enumerate. The key is derived from `APP_KEY` under its own label, so it is
 * never the application key itself; rotating `APP_KEY` changes every reference from then on.
 * An operator who needs to know whether a line is a given person computes the reference for that
 * person (`php artisan tinker`, `App\Domain\Identity\OAuth\LogPseudonym::person(42)`) and compares;
 * the reverse is not possible.
 *
 * The token reference is of the token's id, never of the token: the bearer token is a signed
 * JWT and appears in no log, hashed or not.
 */
final class LogPseudonym
{
    private const LABEL = 'esign.log-pseudonym.v1';

    /** Hex characters kept: 80 bits, ample for telling apart the people and tokens of a log. */
    private const LENGTH = 20;

    public static function person(int|string $userId): string
    {
        return 'prs_'.self::keyed('person', (string) $userId);
    }

    public static function token(string $tokenId): string
    {
        return 'tok_'.self::keyed('access-token', $tokenId);
    }

    private static function keyed(string $kind, string $value): string
    {
        return substr(hash_hmac('sha256', $kind."\n".$value, self::key()), 0, self::LENGTH);
    }

    private static function key(): string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            throw new RuntimeException('APP_KEY is not set, so log references cannot be derived.');
        }

        if (str_starts_with($appKey, 'base64:')) {
            $appKey = (string) base64_decode(substr($appKey, 7), true);
        }

        return hash_hmac('sha256', self::LABEL, $appKey, true);
    }
}
