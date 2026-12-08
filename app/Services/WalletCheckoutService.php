<?php

namespace App\Services;

use App\Exceptions\PaymentGatewayException;
use App\Exceptions\WalletException;
use App\Models\Order;
use App\Models\PaymentSettings;
use App\Models\Tariff;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WalletCheckoutService
{
    public function __construct(
        private readonly YooKassaClient $yooKassa,
        private readonly NowPaymentsClient $nowPayments,
        private readonly WalletService $wallet,
        private readonly PaymentEventLogger $events,
    ) {}

    public function createTopUp(
        User $user,
        int $amountKopecks,
        string $provider,
        string $returnUrl,
        ?string $idempotencyKey = null,
    ): Order
    {
        if ($amountKopecks < 100 || $amountKopecks > 10_000_000) {
            throw new WalletException('Сумма пополнения должна быть от 1 до 100 000 рублей.');
        }

        if (! in_array($provider, ['yookassa', 'nowpayments'], true)) {
            throw new WalletException('Выбранный способ пополнения недоступен.');
        }
        $settings = PaymentSettings::current();
        if ($provider === 'yookassa' && (! $settings->yookassa_enabled || ! $this->yooKassa->configured())) {
            throw new WalletException('Пополнение через ЮKassa временно недоступно.');
        }
        if ($provider === 'nowpayments'
            && (! $settings->nowpayments_enabled || ! $settings->nowpayments_rub_verified || ! $this->nowPayments->configured())) {
            throw new WalletException('Пополнение через NOWPayments временно недоступно.');
        }

        $order = DB::transaction(function () use ($user, $amountKopecks, $provider, $idempotencyKey): Order {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($idempotencyKey !== null) {
                $existing = Order::query()->where('checkout_idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->user_id !== $user->id
                        || $existing->purpose !== 'wallet_topup'
                        || $existing->amount_kopecks !== $amountKopecks
                        || $existing->payment_method !== $provider) {
                        throw new WalletException('Идентификатор запроса уже использован для другого счёта.');
                    }
                    if (! filled($existing->payment_url)) {
                        throw new WalletException('Счёт уже создаётся или не был создан. Отправьте /topup и выберите сумму заново.');
                    }

                    return $existing;
                }
            }

            return Order::query()->create([
                'reference' => (string) Str::uuid(),
                'purpose' => 'wallet_topup',
                'checkout_idempotency_key' => $idempotencyKey,
                'user_id' => $user->id,
                'amount_kopecks' => $amountKopecks,
                'payment_method' => $provider,
                'payment_currency' => 'RUB',
                'payment_amount_units' => $amountKopecks,
                'status' => 'pending',
            ]);
        });
        if (filled($order->payment_url)) {
            return $order;
        }
        $this->events->record($provider, 'wallet_topup_created', 'Создан счёт для пополнения лицевого счёта.', $order);

        try {
            if ($provider === 'yookassa') {
                if (! $this->yooKassa->configured()) {
                    throw new PaymentGatewayException('ЮKassa не настроена.');
                }
                $payment = $this->yooKassa->createPayment($order, $returnUrl);
                $order->update(['payment_id' => $payment['id'], 'payment_url' => $payment['url']]);
            } else {
                $invoice = $this->nowPayments->createInvoice(
                    $order,
                    route('webhooks.nowpayments', absolute: true),
                    $returnUrl,
                    $returnUrl,
                );
                $order->update([
                    'nowpayments_invoice_id' => $invoice['id'],
                    'payment_url' => $invoice['url'],
                ]);
            }
        } catch (PaymentGatewayException $exception) {
            $order->update(['status' => 'payment_failed', 'error_message' => $exception->getMessage()]);
            $this->events->record(
                $provider,
                'wallet_topup_request_failed',
                'Не удалось создать счёт для пополнения.',
                $order,
                statusFrom: 'pending',
                statusTo: 'payment_failed',
            );
            throw $exception;
        }

        $this->events->record(
            $provider,
            'wallet_topup_invoice_created',
            'Платёжный счёт для пополнения создан.',
            $order,
            statusFrom: 'pending',
            statusTo: 'pending',
        );

        return $order->fresh();
    }

    public function purchaseSubscription(
        User $user,
        Tariff $tariff,
        bool $replacement = false,
        ?string $idempotencyKey = null,
    ): Order
    {
        return DB::transaction(function () use ($user, $tariff, $replacement, $idempotencyKey): Order {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($idempotencyKey !== null) {
                $existing = Order::query()->where('checkout_idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->user_id !== $lockedUser->id
                        || $existing->purpose !== 'subscription'
                        || $existing->tariff_id !== $tariff->id
                        || $existing->subscription_action !== ($replacement ? 'replacement' : 'renewal')) {
                        throw new WalletException('Идентификатор запроса уже использован для другой покупки.');
                    }

                    return $existing;
                }
            }
            if (! $lockedUser->is_active || ! $tariff->is_active) {
                throw new WalletException('Учётная запись или тариф больше недоступны.');
            }

            $subscription = $lockedUser->subscription()->lockForUpdate()->first();
            if ($subscription?->status === 'provisioning') {
                throw new WalletException('Дождитесь завершения текущей выдачи подписки.');
            }
            $hasActiveSubscription = $subscription?->isActive() ?? false;
            $differentTariff = $hasActiveSubscription && $subscription->tariff_id !== $tariff->id;
            if (($replacement && ! $differentTariff) || (! $replacement && $differentTariff)) {
                throw new WalletException('Выберите действие, соответствующее текущему тарифу.');
            }

            $order = Order::query()->create([
                'reference' => (string) Str::uuid(),
                'purpose' => 'subscription',
                'checkout_idempotency_key' => $idempotencyKey,
                'user_id' => $lockedUser->id,
                'tariff_id' => $tariff->id,
                'panel_id' => $lockedUser->assigned_panel_id,
                'amount_kopecks' => $tariff->price_kopecks,
                'payment_method' => 'wallet',
                'payment_currency' => 'RUB',
                'payment_amount_units' => $tariff->price_kopecks,
                'subscription_action' => $replacement ? 'replacement' : 'renewal',
                'status' => 'paid_unassigned',
                'paid_at' => now(),
            ]);

            $this->wallet->chargeForSubscription($order, $idempotencyKey);
            $this->events->record(
                'wallet',
                'wallet_subscription_paid',
                'Подписка оплачена с лицевого счёта.',
                $order,
                statusTo: 'paid_unassigned',
                idempotencyKey: 'wallet-subscription-paid-event:'.$order->id,
            );

            return $order;
        });
    }
}
