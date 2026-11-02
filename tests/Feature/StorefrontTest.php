<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * BRIEF-f17-w4a: halaman etalase tidak lagi membaca entitas PLAN (dihapus).
 * Harga selalu "Hubungi kami" dan prop `plan` (jika ada) tidak lagi dikirim.
 */
final class StorefrontTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_storefront_home_page_is_publicly_accessible(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertInertia(
            fn (Assert $page) => $page
                ->component('Storefront/Index')
                ->missing('plan'),
        );
    }

    public function test_authenticated_user_is_redirected_to_dashboard(): void
    {
        $user = new User([
            'name' => 'Pengelola UPK',
            'email' => 'pengelola@example.test',
        ]);

        $response = $this->actingAs($user)->get('/');

        $response->assertRedirect(route('dashboard'));
    }
}
