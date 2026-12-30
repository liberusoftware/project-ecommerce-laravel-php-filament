<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Gateway credentials are platform-wide, so only platform administrators reach them. */
class PaymentGatewayAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_super_admin_sees_the_installed_gateways(): void
    {
        Role::findOrCreate('super_admin', 'web');
        $this->actingAs(User::factory()->create()->assignRole('super_admin'));

        $this->get('/admin/payment-gateways')->assertOk()->assertSee('Stripe')->assertSee('Available');
        $this->get('/admin/payment-gateways/configure?gateway=stripe')->assertOk()->assertSee('Webhook signing secret');
    }

    public function test_other_users_are_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/payment-gateways')->assertForbidden();
        $this->get('/admin/payment-gateways/configure?gateway=stripe')->assertForbidden();
    }
}
