<?php

namespace Tests\Feature;

use App\Models\User;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Un pago cancelado o fallido debe regresar al checkout actual, no a la
 * pantalla vieja /user/payment.
 */
class PaymentReturnsToCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Las migraciones del proyecto son exclusivas de MySQL; aqui solo se
        // necesita que esta tabla exista (vacia) para el pago con tarjeta.
        Schema::create('stripe_settings', fn (Blueprint $table) => $table->id());

        $user = User::factory()->make(['role' => 'user', 'status' => 'active', 'email_verified_at' => now()]);
        $user->id = 1;
        $this->actingAs($user);
    }

    public function test_cancelar_en_paypal_regresa_al_checkout(): void
    {
        $this->get(route('user.paypal.cancel'))
            ->assertRedirect(route('user.checkout'));
    }

    public function test_un_pago_con_tarjeta_fallido_regresa_al_checkout_con_el_carrito(): void
    {
        Cart::add(['id' => 1, 'name' => 'Producto', 'qty' => 1, 'price' => 100, 'weight' => 0, 'options' => []]);

        // Sin stripe_token el controlador falla antes de llamar a Stripe.
        $this->withSession(['address' => ['id' => 1], 'shipping_method' => ['id' => 1, 'cost' => 0]])
            ->post(route('user.stripe.payment'))
            ->assertRedirect(route('user.checkout'));

        $this->assertSame(1, Cart::content()->count());
    }
}
