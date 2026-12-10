<?php

declare(strict_types=1);

namespace App\Domain\Integration\Native;

use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;

/**
 * The opaque `cursor` query parameter, and the only thing that may be inside it.
 *
 * A cursor names the last row of the previous page by its autoincrement key, and that key is
 * an internal identifier: it says how many rows the table has seen and in which order they
 * arrived, across every workspace. So the key is never shown. The cursor is the key sealed
 * with AES-256-GCM under a key derived from the application key, behind a version byte:
 *
 *     base64url( 0x02 || nonce[12] || ciphertext[8] || tag[16] )
 *
 * which is fifty URL-safe characters, well inside the 255 every list request accepts. The table
 * the list reads, and the direction, are bound into the authenticated data, so a cursor from one
 * list handed to another is refused rather than reinterpreted.
 *
 * The nonce is synthetic — an HMAC of the scope and the key under a second derived key — rather
 * than random, so the same position always gives the same cursor. That keeps a response
 * deterministic (an MCP tool's result is byte-for-byte the REST response it wraps), and the
 * only thing it reveals is that two pages ended on the same row of the same list, which the
 * caller can see from the rows anyway. A nonce repeats only for the same plaintext under the
 * same associated data, where it produces the same ciphertext and nothing more.
 * docs/security/review-2026-09.md finding A-8: the first version was `base64url("v1:" . id)`,
 * opaque by convention only.
 *
 * A cursor this API did not issue — including a `v1` one issued before this format, and one
 * sealed under an application key that is no longer current or listed in
 * `APP_PREVIOUS_KEYS` — is `422 invalid_cursor`, never a silent restart from the first page:
 * a caller persisting an event-feed position would otherwise replay the whole feed without
 * being told.
 *
 * Offsets are deliberately not offered. A page 40 that is computed by counting rows shifts
 * under a caller as soon as anything is inserted, which on an event feed is exactly when it
 * matters most; a keyset cursor cannot skip or repeat a row.
 *
 * The primitive is OpenSSL's AES-256-GCM, the same one Laravel's own encrypter offers; this
 * class chooses the key, the nonce and the framing and nothing else. Laravel's encrypter is
 * not used directly because its JSON envelope is three times the length and is not URL-safe.
 */
final class Cursor
{
    private const VERSION = "\x02";

    private const CIPHER = 'aes-256-gcm';

    private const NONCE_BYTES = 12;

    private const TAG_BYTES = 16;

    /** A 64-bit big-endian key. */
    private const PLAINTEXT_BYTES = 8;

    /** Domain separation: the derived key seals cursors and nothing else. */
    private const PURPOSE = 'esign.native.cursor.v2';

    /** A second derived key, for the synthetic nonce, so it shares nothing with the cipher key. */
    private const NONCE_PURPOSE = 'esign.native.cursor.v2.nonce';

    /**
     * @param  string  $scope  What the cursor is a position in — the table the list reads.
     */
    public static function encode(int $lastId, string $scope): string
    {
        $plaintext = pack('J', $lastId);
        $appKey = self::applicationKeys()[0];
        $nonce = substr(hash_hmac('sha256', self::aad($scope)."\0".$plaintext, self::derive(self::NONCE_PURPOSE, $appKey), true), 0, self::NONCE_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            self::derive(self::PURPOSE, $appKey),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            self::aad($scope),
            self::TAG_BYTES,
        );

        if ($ciphertext === false) {
            throw new \RuntimeException('A pagination cursor could not be sealed.');
        }

        return rtrim(strtr(base64_encode(self::VERSION.$nonce.$ciphertext.$tag), '+/', '-_'), '=');
    }

    /**
     * @param  string  $scope  The same scope the cursor was issued for.
     *
     * @throws ApiException When the value is not a cursor this API issued for this list.
     */
    public static function decode(string $cursor, string $scope): int
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw self::invalid();
        }

        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $expected = 1 + self::NONCE_BYTES + self::PLAINTEXT_BYTES + self::TAG_BYTES;

        if ($raw === false || strlen($raw) !== $expected || $raw[0] !== self::VERSION) {
            throw self::invalid();
        }

        $nonce = substr($raw, 1, self::NONCE_BYTES);
        $ciphertext = substr($raw, 1 + self::NONCE_BYTES, self::PLAINTEXT_BYTES);
        $tag = substr($raw, 1 + self::NONCE_BYTES + self::PLAINTEXT_BYTES);

        foreach (self::applicationKeys() as $appKey) {
            $key = self::derive(self::PURPOSE, $appKey);
            $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::aad($scope));

            if ($plain === false || strlen($plain) !== self::PLAINTEXT_BYTES) {
                continue;
            }

            $id = unpack('J', $plain)[1] ?? 0;

            if (! is_int($id) || $id < 1) {
                throw self::invalid();
            }

            return $id;
        }

        throw self::invalid();
    }

    /**
     * The current application key first, then any listed in `APP_PREVIOUS_KEYS` — so rotating
     * the application key the documented way does not break a cursor a caller persisted the
     * day before. Never used directly: see {@see derive()}.
     *
     * @return non-empty-list<string>
     */
    private static function applicationKeys(): array
    {
        $encrypter = Container::getInstance()->make(Encrypter::class);
        $keys = array_values(array_map(static fn (mixed $key): string => (string) $key, $encrypter->getAllKeys()));

        return $keys === [] ? [(string) $encrypter->getKey()] : $keys;
    }

    /** A key for one purpose alone, derived from an application key. */
    private static function derive(string $purpose, string $appKey): string
    {
        return hash_hmac('sha256', $purpose, $appKey, true);
    }

    private static function aad(string $scope): string
    {
        return self::PURPOSE."\0".$scope;
    }

    private static function invalid(): ApiException
    {
        return ApiException::of(
            ErrorCode::InvalidCursor,
            'The cursor is not one this API issued for this list. Pass back meta.next_cursor unchanged, or omit it for the first page.',
        );
    }
}
