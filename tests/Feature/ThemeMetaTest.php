<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Page shells that ship their own light and dark themes say so: browsers draw native
 * controls to match, and the Dark Reader extension stays off instead of recolouring the
 * dark theme on top of itself.
 */
class ThemeMetaTest extends TestCase
{
    public function test_every_themed_layout_declares_its_schemes_and_locks_dark_reader(): void
    {
        $layouts = glob(resource_path('views/layouts/*.blade.php')) ?: [];
        $this->assertNotEmpty($layouts);

        foreach ($layouts as $layout) {
            $html = (string) file_get_contents($layout);
            if (! str_contains($html, '<html')) {
                continue;
            }
            $this->assertStringContainsString('<meta name="color-scheme"', $html, basename($layout));
            $this->assertStringContainsString('<meta name="darkreader-lock">', $html, basename($layout));
        }
    }

    /**
     * The policy's `script-src 'self'` refuses inline scripts, so the pre-paint theme choice
     * must come from a same-origin file, and no layout may carry an inline script at all.
     */
    public function test_layouts_carry_no_inline_scripts_and_load_the_theme_before_paint(): void
    {
        foreach (glob(resource_path('views/layouts/*.blade.php')) ?: [] as $layout) {
            $html = (string) preg_replace(['/\{\{--.*?--\}\}/s', '/<!--.*?-->/s'], '', (string) file_get_contents($layout));
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html, basename($layout));
        }

        $this->assertFileExists(public_path('theme-init.js'));
        $version = substr((string) md5_file(public_path('theme-init.js')), 0, 12);
        $this->get('/login')->assertOk()->assertSee('/theme-init.js?v='.$version, false);
    }
}
