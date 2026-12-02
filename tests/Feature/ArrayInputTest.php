<?php

namespace Tests\Feature;

use App\Support\Features\FeatureManager;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Bug hunt 2026-12-02: a value sent as a list (?q[]=x) crashed these pages with
 * "Array to string conversion" (server error 500). Now it is treated like an empty value.
 */
class ArrayInputTest extends AdminTestCase
{
    private const LIST = ['x' => ['y']];

    protected function setUp(): void
    {
        parent::setUp();
        $features = app(FeatureManager::class);
        foreach (['api', 'api.write', 'login.google', 'safety.scam_numbers', 'shops'] as $key) {
            $features->set($key, true);
        }
    }

    public function test_public_pages_and_api_do_not_crash_on_list_values(): void
    {
        $urls = [
            '/so/search?q[]=x',
            '/search?'.http_build_query(['category' => self::LIST, 'city' => self::LIST]),
            '/check-number?'.http_build_query(['phone' => self::LIST]),
            '/api/v1/ads?'.http_build_query(['lang' => self::LIST]),
            '/api/v1/categories?'.http_build_query(['lang' => self::LIST]),
            '/auth/google?'.http_build_query(['lang' => self::LIST]),
            '/auth/confirm-email/1/abc?'.http_build_query(['lang' => self::LIST]),
            '/auth/reset-password/abc?'.http_build_query(['lang' => self::LIST, 'email' => self::LIST]),
        ];
        foreach ($urls as $url) {
            $status = $this->get($url)->getStatusCode();
            $this->assertLessThan(500, $status, $url);
        }
        $this->post('/auth/reset-password', ['lang' => self::LIST, 'email' => self::LIST])->assertStatus(302);
    }

    public function test_admin_lists_do_not_crash_on_list_values(): void
    {
        $this->asStaff();
        foreach (['/admin/api/shops?q[]=x', '/admin/api/scam-numbers?search[]=x', '/admin/api/blocked-phones?search[]=x'] as $url) {
            $this->getJson($url)->assertOk();
        }
    }

    public function test_scalar_input(): void
    {
        $this->assertSame('abc', scalar_input('abc'));
        $this->assertSame('5', scalar_input(5));
        $this->assertSame('', scalar_input(['x']));
        $this->assertSame('en', scalar_input(null, 'en'));
        $this->assertSame('en', scalar_input(['x'], 'en'));
    }
}
