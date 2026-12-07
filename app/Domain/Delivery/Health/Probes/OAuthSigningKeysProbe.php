<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Health\Probes;

use App\Domain\Delivery\Health\HealthProbe;
use App\Domain\Delivery\Health\ProbeResult;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptKey;
use OpenSSLAsymmetricKey;
use Throwable;

/**
 * Whether the agent OAuth server can sign and verify access tokens with the key pair it is
 * configured with (docs/operations/agent-oauth.md).
 *
 * The server is on wherever both keys are configured, so a pair that is present but unusable
 * (unreadable, unparsable, or two halves that do not belong together) would turn the server on
 * and then fail every token exchange and every request. This checks exactly what Passport loads
 * (config/passport.php: the key variables, `\n` standing for a newline, else
 * `storage/oauth-*.key`), through the same CryptKey Passport builds, so a variable holding a
 * file path is read as Passport reads it. It proves the halves match by signing a probe value
 * with the private key and verifying it with the public one, as RS256 does, and fails a key
 * shorter than the token signer accepts.
 *
 * Off (no keys) is fine and reported as such. Nothing here prints key material: messages name
 * where a key comes from, never what it is.
 */
final class OAuthSigningKeysProbe implements HealthProbe
{
    /**
     * The smallest RSA key the token signer (lcobucci/jwt) accepts: below it every token
     * exchange fails, so this is a failure rather than a warning. Passport generates 4096.
     */
    private const MIN_BITS = 2048;

    public function name(): string
    {
        return 'oauth_signing_keys';
    }

    public function check(): ProbeResult
    {
        if (! (bool) config('bherila-auth.oauth_server.enabled', false)) {
            return ProbeResult::ok($this->name(), 'Agent OAuth is off: no signing keys are configured.');
        }

        [$private, $privateSource] = $this->material('private');
        [$public, $publicSource] = $this->material('public');

        if ($private === null) {
            return ProbeResult::fail($this->name(), "The OAuth private key ({$privateSource}) could not be loaded: it is missing or unreadable, is not a PEM key, or is a file whose permissions are wider than 600/660.");
        }

        if ($public === null) {
            return ProbeResult::fail($this->name(), "The OAuth public key ({$publicSource}) could not be loaded: it is missing or unreadable, is not a PEM key, or is a file whose permissions are wider than 600/660.");
        }

        $privateKey = @openssl_pkey_get_private($private);
        $publicKey = @openssl_pkey_get_public($public);

        if (! $privateKey instanceof OpenSSLAsymmetricKey) {
            return ProbeResult::fail($this->name(), "The OAuth private key ({$privateSource}) is not a usable private key.");
        }

        if (! $publicKey instanceof OpenSSLAsymmetricKey) {
            return ProbeResult::fail($this->name(), "The OAuth public key ({$publicSource}) is not a usable public key.");
        }

        $details = openssl_pkey_get_details($privateKey);

        if (! is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            return ProbeResult::fail($this->name(), 'The OAuth private key is not an RSA key; access tokens are signed with RS256.');
        }

        $probe = 'esign-oauth-readiness-'.bin2hex(random_bytes(8));

        if (! openssl_sign($probe, $signature, $privateKey, OPENSSL_ALGO_SHA256)
            || openssl_verify($probe, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            return ProbeResult::fail($this->name(), 'The OAuth public key does not belong to the private key: tokens signed now would not verify.');
        }

        $bits = (int) ($details['bits'] ?? 0);

        if ($bits < self::MIN_BITS) {
            return ProbeResult::fail($this->name(), "The OAuth key pair is RSA-{$bits}, which the token signer refuses; generate a new pair of at least ".self::MIN_BITS.' bits.');
        }

        return ProbeResult::ok($this->name(), "Agent OAuth is on: an RSA-{$bits} key pair ({$privateSource}) signs and verifies.");
    }

    /**
     * The key as Passport loads it (PassportServiceProvider::makeCryptKey), and where it came
     * from. Null when Passport could not load it either; the reason is not passed on, since it
     * can carry a path.
     *
     * @return array{0: string|null, 1: string}
     */
    private function material(string $type): array
    {
        $configured = str_replace('\\n', "\n", (string) (config("passport.{$type}_key") ?? ''));

        [$key, $source] = $configured !== ''
            ? [$configured, 'PASSPORT_'.strtoupper($type).'_KEY']
            : ['file://'.Passport::keyPath("oauth-{$type}.key"), 'storage/oauth-'.$type.'.key'];

        try {
            $contents = (new CryptKey($key, null, Passport::$validateKeyPermissions))->getKeyContents();
        } catch (Throwable) {
            return [null, $source];
        }

        return [$contents !== '' ? $contents : null, $source];
    }
}
