<?php

namespace Tests\Feature;

use App\Jobs\ProvisionSubscription;
use App\Models\Order;
use App\Models\PaymentSettings;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class WalletAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_yookassa_top_up_credits_the_same_wallet_only_once(): void
    {
        Queue::fake();
        config([
            'services.yookassa.shop_id' => 'shop-test',
            'services.yookassa.secret_key' => 'secret-test',
        ]);
        PaymentSettings::current()->update(['yookassa_enabled' => true]);
        $user = User::factory()->create();
        $order = Order::query()->create([
            'reference' => (string) Str::uuid(),
            'purpose' => 'wallet_topup',
            'user_id' => $user->id,
            'amount_kopecks' => 50000,
            'payment_method' => 'yookassa',
            'payment_currency' => 'RUB',
            'payment_amount_units' => 50000,
            'payment_id' => 'topup-payment',
            'status' => 'pending',
        ]);
        Http::fake([
            'https://api.yookassa.ru/v3/payments/topup-payment' => Http::response([
                'id' => 'topup-payment',
                'status' => 'succeeded',
                'amount' => ['value' => '500.00', 'currency' => 'RUB'],
                'metadata' => ['order_reference' => $order->reference],
            ]),
        ]);

        $payload = ['object' => ['id' => 'topup-payment']];
        $this->postJson('/webhooks/yookassa', $payload)->assertOk();
        $this->postJson('/webhooks/yookassa', $payload)->assertOk();

        $this->assertSame(50000, $user->fresh()->balance_kopecks);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'wallet_credited']);
        Queue::assertNothingPushed();
    }

    public function test_subscription_purchase_debits_wallet_and_rejects_insufficient_funds(): void
    {
        Queue::fake();
        $user = User::factory()->create(['balance_kopecks' => 2000]);
        $tariff = $this->createTariff();
        $idempotencyKey = (string) Str::uuid();

        $this->actingAs($user)->post(route('checkout', $tariff), ['idempotency_key' => $idempotencyKey])
            ->assertRedirect()
            ->assertSessionHas('status');
        $this->actingAs($user)->post(route('checkout', $tariff), ['idempotency_key' => $idempotencyKey])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(701, $user->fresh()->balance_kopecks);
        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'purpose' => 'subscription',
            'payment_method' => 'wallet',
            'amount_kopecks' => 1299,
            'status' => 'paid_unassigned',
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $user->id,
            'type' => 'subscription_purchase',
            'amount_kopecks' => -1299,
            'balance_after_kopecks' => 701,
        ]);
        Queue::assertPushed(ProvisionSubscription::class, 1);

        $this->actingAs($user)->post(route('checkout', $tariff), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('wallet');
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(701, $user->fresh()->balance_kopecks);
    }

    public function test_admin_wallet_adjustment_requires_a_reason_and_records_actor(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user = User::factory()->create(['balance_kopecks' => 100000]);

        $this->actingAs($admin)->post(route('admin.users.wallet', $user), [
            'amount_rubles' => '-250,50',
            'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->assertSame(100000, $user->fresh()->balance_kopecks);

        $this->actingAs($admin)->post(route('admin.users.wallet', $user), [
            'amount_rubles' => '-250,50',
            'reason' => 'Возврат по обращению клиента',
            'idempotency_key' => $idempotencyKey = (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHas('status');
        $this->actingAs($admin)->post(route('admin.users.wallet', $user), [
            'amount_rubles' => '-250,50',
            'reason' => 'Возврат по обращению клиента',
            'idempotency_key' => $idempotencyKey,
        ])->assertRedirect()->assertSessionHas('status');

        $this->assertSame(74950, $user->fresh()->balance_kopecks);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseCount('admin_audit_logs', 1);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $user->id,
            'actor_id' => $admin->id,
            'type' => 'admin_adjustment',
            'amount_kopecks' => -25050,
            'reason' => 'Возврат по обращению клиента',
        ]);
        $this->assertDatabaseHas('admin_audit_logs', [
            'actor_id' => $admin->id,
            'subject_user_id' => $user->id,
            'action' => 'wallet_balance_adjusted',
        ]);

        $this->actingAs($admin)->get(route('admin.users.edit', $user))
            ->assertOk()
            ->assertSee('Лицевой счёт')
            ->assertSee('Возврат по обращению клиента')
            ->assertSee('749,50 ₽');
        $this->actingAs($user->fresh())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('749,50 ₽')
            ->assertSee('Возврат по обращению клиента');
    }

    public function test_telegram_purchase_uses_the_linked_users_shared_balance(): void
    {
        Queue::fake();
        config([
            'services.telegram.bot_token' => 'bot-token',
            'services.telegram.webhook_secret' => 'webhook-secret',
        ]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create([
            'telegram_user_id' => '654',
            'balance_kopecks' => 2000,
        ]);
        $tariff = $this->createTariff();

        $update = [
            'update_id' => 123,
            'callback_query' => [
                'id' => 'callback-1',
                'from' => ['id' => 654],
                'message' => ['chat' => ['id' => 654]],
                'data' => 'buy:'.$tariff->id,
            ],
        ];
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret'];
        $this->postJson('/webhooks/telegram', $update, $headers)->assertOk();
        $this->postJson('/webhooks/telegram', $update, $headers)->assertOk();

        $this->assertSame(701, $user->fresh()->balance_kopecks);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('wallet_transactions', 1);
        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'payment_method' => 'wallet',
            'status' => 'paid_unassigned',
        ]);
        Queue::assertPushed(ProvisionSubscription::class, 1);
    }

    public function test_telegram_admin_can_adjust_a_users_wallet_with_a_logged_reason(): void
    {
        config([
            'services.telegram.bot_token' => 'bot-token',
            'services.telegram.webhook_secret' => 'webhook-secret',
        ]);
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $admin = User::factory()->create([
            'telegram_user_id' => '999',
            'is_admin' => true,
        ]);
        $user = User::factory()->create(['email' => 'customer@example.test']);

        $this->postJson('/webhooks/telegram', [
            'update_id' => 456,
            'message' => [
                'chat' => ['id' => 999],
                'from' => ['id' => 999],
                'text' => '/adjust_balance customer@example.test 250.50 Восстановление оплаты',
            ],
        ], ['X-Telegram-Bot-Api-Secret-Token' => 'webhook-secret'])->assertOk();

        $this->assertSame(25050, $user->fresh()->balance_kopecks);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $user->id,
            'actor_id' => $admin->id,
            'type' => 'admin_adjustment',
            'amount_kopecks' => 25050,
            'reason' => 'Восстановление оплаты',
        ]);
    }

    private function createTariff(): Tariff
    {
        return Tariff::query()->create([
            'name' => 'Monthly',
            'slug' => 'monthly',
            'price_kopecks' => 1299,
            'duration_days' => 30,
            'traffic_gb' => 100,
            'connection_limit' => 3,
            'is_active' => true,
        ]);
    }
}
