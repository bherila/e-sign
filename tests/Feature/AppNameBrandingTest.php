<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The name a page shows is the deployment's `APP_NAME`, handed to the React islands as an
 * attribute, never a label compiled into the bundle.
 *
 * Staging acceptance B3: the navigation said "Application" and the home page
 * "BWH eSign — Scaffold only", both hard-coded, while the tab title already followed
 * `APP_NAME`. One build serves every installation, so the name has to come from the server.
 */
class AppNameBrandingTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Example & Sons eSign';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.name' => self::NAME]);
    }

    public function test_the_home_page_hands_the_deployment_name_to_both_islands(): void
    {
        $response = $this->get('/')->assertOk();

        $escaped = e(self::NAME);
        $response->assertSee('id="home" data-app-name="'.$escaped.'"', false);
        $response->assertSee('<title>'.$escaped.'</title>', false);
        $this->assertSame(2, substr_count((string) $response->getContent(), 'data-app-name="'.$escaped.'"'));
    }

    public function test_every_page_on_the_application_layout_names_the_deployment_in_the_navigation(): void
    {
        $this->get('/login')->assertOk()->assertSee('data-app-name="'.e(self::NAME).'"', false);

        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertSee('data-app-name="'.e(self::NAME).'"', false);
    }

    public function test_no_page_shell_or_island_carries_a_hard_coded_product_name(): void
    {
        // The name used to live in the bundle; a regression would put it back there.
        foreach (['js/components/navbar.tsx', 'js/components/HomeHero.tsx', 'js/home.tsx'] as $file) {
            $source = (string) file_get_contents(resource_path($file));

            $this->assertStringNotContainsString('>Application<', $source, $file);
            $this->assertStringNotContainsString('BWH eSign', $source, $file);
            $this->assertStringNotContainsStringIgnoringCase('scaffold', $source, $file);
        }
    }
}
