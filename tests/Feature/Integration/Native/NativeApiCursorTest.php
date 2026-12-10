<?php

declare(strict_types=1);

namespace Tests\Feature\Integration\Native;

use App\Domain\Preparation\Templates\Models\Template;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\NativeApiScenario;
use Tests\TestCase;

/**
 * docs/security/review-2026-09.md finding A-8: `next_cursor` was `base64url("v1:" . id)`, which
 * anybody could decode into the internal autoincrement key of the last row on the page. It is
 * now sealed, so it says nothing, and it is checked, so only a cursor this API issued for the
 * same list is accepted. Every list — REST, the web lists, and the MCP tools, which are the REST
 * responses — reads its pages through `Page::keyset`, so one list stands for all of them.
 */
class NativeApiCursorTest extends TestCase
{
    use RefreshDatabase;

    private NativeApiScenario $scenario;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scenario = NativeApiScenario::create();
        $this->headers = NativeApiScenario::headers($this->scenario->credential());

        for ($i = 1; $i <= 3; $i++) {
            $this->scenario->publishedTemplateVersion(name: 'Template '.$i);
        }
    }

    public function test_a_cursor_does_not_carry_the_internal_id_of_the_last_row(): void
    {
        $first = $this->firstPage();
        $cursor = (string) $first->json('meta.next_cursor');
        $lastId = (int) Template::query()->where('public_id', $first->json('data.1.id'))->value('id');

        $decoded = (string) base64_decode(strtr($cursor, '-_', '+/'), true);

        $this->assertStringNotContainsString('v1:', $decoded);
        $this->assertStringNotContainsString('v1:'.$lastId, $decoded);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $cursor, 'URL-safe, so it can be passed back unchanged.');
        $this->assertLessThanOrEqual(255, strlen($cursor), 'Every list request accepts a cursor of up to 255 characters.');

        // The same position gives the same cursor, so a response stays deterministic (an MCP
        // tool's result is the REST response it wraps, byte for byte).
        $this->assertSame($cursor, (string) $this->firstPage()->json('meta.next_cursor'));
        $this->nextPage($cursor)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_cursor_issued_before_the_change_is_refused_rather_than_honoured(): void
    {
        $first = $this->firstPage();
        $lastId = (int) Template::query()->where('public_id', $first->json('data.1.id'))->value('id');

        // Exactly what the previous release put in `meta.next_cursor` for this page.
        $legacy = rtrim(strtr(base64_encode('v1:'.$lastId), '+/', '-_'), '=');

        $this->nextPage($legacy)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_cursor');
    }

    public function test_a_tampered_cursor_is_refused(): void
    {
        $cursor = (string) $this->firstPage()->json('meta.next_cursor');
        $raw = (string) base64_decode(strtr($cursor, '-_', '+/'), true);
        $raw[20] = chr(ord($raw[20]) ^ 0x01);
        $tampered = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        $this->nextPage($tampered)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_cursor');
    }

    public function test_a_cursor_from_one_list_is_refused_by_another(): void
    {
        $cursor = (string) $this->firstPage()->json('meta.next_cursor');

        $this->getJson('/api/v1/webhooks/endpoints?cursor='.$cursor, $this->headers)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_cursor');
    }

    public function test_a_cursor_survives_a_documented_application_key_rotation(): void
    {
        $cursor = (string) $this->firstPage()->json('meta.next_cursor');
        $expected = $this->nextPage($cursor)->assertOk()->json('data');

        // APP_KEY rotated, the old key kept in APP_PREVIOUS_KEYS: a persisted cursor still reads.
        $previous = (string) config('app.key');
        $this->rotateApplicationKey([$previous]);

        $this->assertSame($expected, $this->nextPage($cursor)->assertOk()->json('data'));

        // Without the old key, it is a cursor this API cannot vouch for.
        $this->rotateApplicationKey([]);

        $this->nextPage($cursor)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_cursor');
    }

    private function firstPage(): TestResponse
    {
        $first = $this->getJson('/api/v1/templates?limit=2', $this->headers)->assertOk();
        $this->assertNotNull($first->json('meta.next_cursor'));

        return $first;
    }

    private function nextPage(string $cursor): TestResponse
    {
        return $this->getJson('/api/v1/templates?limit=2&cursor='.$cursor, $this->headers);
    }

    /**
     * @param  list<string>  $previousKeys
     */
    private function rotateApplicationKey(array $previousKeys): void
    {
        $cipher = (string) config('app.cipher');
        $encrypter = (new Encrypter(Encrypter::generateKey($cipher), $cipher))
            ->previousKeys(array_map(
                static fn (string $key): string => str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key,
                $previousKeys,
            ));

        $this->app->instance('encrypter', $encrypter);
    }
}
