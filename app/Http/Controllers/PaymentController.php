<?php

namespace App\Http\Controllers;

use App\Exceptions\InternalTestPaymentException;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\WalletException;
use App\Jobs\ProvisionSubscription;
use App\Models\Order;
use App\Models\PaymentSettings;
use App\Models\Tariff;
use App\Services\InternalTestPaymentService;
use App\Services\NowPaymentsClient;
use App\Services\PaymentEventLogger;
use App\Services\WalletCheckoutService;
use App\Services\WalletService;
use App\Services\YooKassaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function createTestPayment(
        Request $request,
        Tariff $tariff,
        InternalTestPaymentService $testPayments,
    ): RedirectResponse {
        abort_unless(PaymentSettings::current()->internal_test_payments_enabled, 404);
        abort_unless($tariff->is_active, 404);

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
        ]);

        try {
            [$order, $created] = $testPayments->simulateForCustomer(
                $request->user(),
                $tariff,
                $validated['idempotency_key'],
            );
        } catch (InternalTestPaymentException $exception) {
            return back()->withErrors(['test_payment' => $exception->getMessage()]);
        }

        if ($created) {
            if ($order->wasRecentlyCreated) {
                ProvisionSubscription::dispatch($order->id);
            }
        }

        return back()->with('status', $created
            ? 'Тестовый заказ создан и передан в обычную очередь выдачи на назначенной панели.'
            : 'Этот тестовый запрос уже был обработан; повторная выдача не запускалась.');
    }

    public function create(Request $request, Tariff $tariff, WalletCheckoutService $checkout): RedirectResponse
    {
        return $this->createWalletPurchase($request, $tariff, $checkout);
    }

    public function createReplacement(Request $request, Tariff $tariff, WalletCheckoutService $checkout): RedirectResponse
    {
        return $this->createWalletPurchase($request, $tariff, $checkout, replacement: true);
    }

    public function createNowPayments(
        Request $request,
        Tariff $tariff,
        WalletCheckoutService $checkout,
    ): RedirectResponse {
        return $this->createWalletPurchase($request, $tariff, $checkout);
    }

    public function createNowPaymentsReplacement(
        Request $request,
        Tariff $tariff,
        WalletCheckoutService $checkout,
    ): RedirectResponse {
        return $this->createWalletPurchase($request, $tariff, $checkout, replacement: true);
    }

    private function createWalletPurchase(
        Request $request,
        Tariff $tariff,
        WalletCheckoutService $checkout,
        bool $replacement = false,
    ): RedirectResponse {
        abort_unless($tariff->is_active, 404);
        $validated = $request->validate([
            'idempotency_key' => ['nullable', 'uuid'],
        ]);

        try {
            $order = $checkout->purchaseSubscription(
                $request->user(),
                $tariff,
                $replacement,
                $validated['idempotency_key'] ?? null,
            );
        } catch (WalletException $exception) {
            return back()->withErrors(['wallet' => $exception->getMessage()]);
        }

        if ($order->wasRecentlyCreated) {
            ProvisionSubscription::dispatch($order->id);
        }

        return back()->with('status', 'Подписка оплачена с лицевого счёта и передана в обработку.');
    }

    public function createWalletTopUp(Request $request, WalletCheckoutService $checkout): RedirectResponse
    {
        $validated = $request->validate([
            'amount_rubles' => ['required', 'string', 'regex:/^\d{1,8}(?:[.,]\d{1,2})?$/'],
            'provider' => ['required', 'in:yookassa,nowpayments'],
        ]);

        $amount = str_replace(',', '.', $validated['amount_rubles']);
        [$rubles, $kopecks] = array_pad(explode('.', $amount, 2), 2, '');
        $amountKopecks = ((int) $rubles * 100) + (int) str_pad($kopecks, 2, '0');
        $settings = PaymentSettings::current();
        $provider = $validated['provider'];

        if ($provider === 'yookassa' && (! $settings->yookassa_enabled || ! app(YooKassaClient::class)->configured())) {
            return back()->withErrors(['wallet_topup' => 'Пополнение через ЮKassa временно недоступно.']);
        }
        if ($provider === 'nowpayments'
            && (! $settings->nowpayments_enabled || ! $settings->nowpayments_rub_verified || ! app(NowPaymentsClient::class)->configured())) {
            return back()->withErrors(['wallet_topup' => 'Пополнение через NOWPayments временно недоступно.']);
        }

        try {
            $order = $checkout->createTopUp(
                $request->user(),
                $amountKopecks,
                $provider,
                route('dashboard', absolute: true),
            );
        } catch (WalletException|PaymentGatewayException $exception) {
            return back()->withErrors(['wallet_topup' => $exception->getMessage()]);
        }

        return redirect()->away($order->payment_url);
    }

    public function webhook(
        Request $request,
        YooKassaClient $yooKassa,
        PaymentEventLogger $events,
        WalletService $wallet,
    ): JsonResponse
    {
        $paymentId = $request->input('object.id');

        if (! is_string($paymentId) || $paymentId === '') {
            return response()->json(['error' => 'Invalid notification'], 400);
        }

        $knownOrder = Order::query()->where('payment_id', $paymentId)->first();
        try {
            $payment = $yooKassa->getPayment($paymentId);
        } catch (PaymentGatewayException) {
            if ($knownOrder) {
                $events->record(
                    'yookassa',
                    'webhook_rejected',
                    'Не удалось подтвердить уведомление запросом к ЮKassa.',
                    $knownOrder,
                );
            }

            return response()->json(['error' => 'Payment verification unavailable'], 503);
        }

        $reference = data_get($payment, 'metadata.order_reference');
        $order = is_string($reference)
            ? Order::query()->where('reference', $reference)->first()
            : null;

        if (! $order || $order->payment_id !== data_get($payment, 'id')) {
            return response()->json(['error' => 'Unknown payment'], 404);
        }

        $amount = data_get($payment, 'amount.value');
        $expectedAmount = number_format($order->amount_kopecks / 100, 2, '.', '');

        if (data_get($payment, 'amount.currency') !== 'RUB' || $amount !== $expectedAmount) {
            $events->record(
                'yookassa',
                'webhook_rejected',
                'Проверенная сумма или валюта платежа не совпала с заказом.',
                $order,
                statusFrom: $order->status,
                statusTo: $order->status,
            );

            return response()->json(['error' => 'Payment amount mismatch'], 422);
        }

        if (data_get($payment, 'status') !== 'succeeded') {
            $events->record(
                'yookassa',
                'payment_status_received',
                'ЮKassa подтвердила статус, который ещё не означает успешную оплату.',
                $order,
                statusFrom: $order->status,
                statusTo: $order->status,
            );

            return response()->json(['received' => true]);
        }

        $shouldProvision = DB::transaction(function () use ($order, $events, $wallet): bool {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->paid_at) {
                return $lockedOrder->purpose !== 'wallet_topup'
                    && in_array($lockedOrder->status, ['paid_unassigned', 'provisioning_failed'], true);
            }

            $oldStatus = $lockedOrder->status;
            $newStatus = $lockedOrder->purpose === 'wallet_topup' ? 'wallet_credited' : 'paid_unassigned';
            $lockedOrder->update([
                'paid_at' => now(),
                'status' => $newStatus,
                'error_message' => null,
            ]);
            if ($lockedOrder->purpose === 'wallet_topup') {
                $wallet->creditTopUp($lockedOrder);
            }
            $events->record(
                'yookassa',
                $lockedOrder->purpose === 'wallet_topup' ? 'wallet_topup_credited' : 'webhook_verified',
                $lockedOrder->purpose === 'wallet_topup'
                    ? 'Пополнение лицевого счёта подтверждено ЮKassa.'
                    : 'Успешная оплата подтверждена запросом к ЮKassa.',
                $lockedOrder,
                statusFrom: $oldStatus,
                statusTo: $newStatus,
                idempotencyKey: 'yookassa-paid-order:'.$lockedOrder->id,
            );

            return $lockedOrder->purpose !== 'wallet_topup';
        });

        if ($shouldProvision) {
            ProvisionSubscription::dispatch($order->id);
        }

        return response()->json(['received' => true]);
    }

    public function nowPaymentsWebhook(
        Request $request,
        NowPaymentsClient $nowPayments,
        PaymentEventLogger $events,
        WalletService $wallet,
    ): JsonResponse {
        $rawBody = $request->getContent();
        $signature = $request->header('x-nowpayments-sig');
        $settings = PaymentSettings::current();

        if (strlen($rawBody) > 65536
            || ! is_string($signature)
            || ! preg_match('/^[a-f0-9]{128}$/i', $signature)
            || ! filled($settings->nowpayments_ipn_secret)) {
            return response()->json(['error' => 'Invalid notification'], 401);
        }

        $notification = json_decode($rawBody, true);
        if (! is_array($notification) || array_is_list($notification)) {
            return response()->json(['error' => 'Invalid notification'], 400);
        }

        ksort($notification);
        try {
            $canonicalBody = json_encode(
                $notification,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
        } catch (\JsonException) {
            return response()->json(['error' => 'Invalid notification'], 400);
        }

        $expectedSignature = hash_hmac('sha512', $canonicalBody, $settings->nowpayments_ipn_secret);
        if (! hash_equals($expectedSignature, strtolower($signature))) {
            return response()->json(['error' => 'Invalid notification'], 401);
        }

        $paymentId = $notification['payment_id'] ?? null;
        $reference = $notification['order_id'] ?? null;
        if ((! is_string($paymentId) && ! is_int($paymentId))
            || (string) $paymentId === ''
            || ! is_string($reference)
            || $reference === '') {
            return response()->json(['error' => 'Invalid notification'], 400);
        }

        $order = Order::query()->where('reference', $reference)->first();
        if (! $order || $order->payment_method !== 'nowpayments') {
            return response()->json(['error' => 'Unknown payment'], 404);
        }

        try {
            $payment = $nowPayments->getPayment((string) $paymentId);
        } catch (PaymentGatewayException) {
            $events->record(
                'nowpayments',
                'webhook_rejected',
                'Не удалось подтвердить уведомление запросом к NOWPayments.',
                $order,
            );

            return response()->json(['error' => 'Payment verification unavailable'], 503);
        }

        $invoiceId = (string) ($payment['invoice_id'] ?? '');
        $verifiedPaymentId = (string) ($payment['payment_id'] ?? '');
        $verifiedReference = $payment['order_id'] ?? null;
        $paidAmountKopecks = $this->decimalAmountToKopecks($payment['price_amount'] ?? null);
        if ($verifiedPaymentId !== (string) $paymentId
            || $invoiceId === ''
            || $invoiceId !== $order->nowpayments_invoice_id
            || $verifiedReference !== $order->reference
            || strtolower((string) ($payment['price_currency'] ?? '')) !== 'rub'
            || $paidAmountKopecks !== $order->amount_kopecks) {
            $events->record(
                'nowpayments',
                'webhook_rejected',
                'Проверенные реквизиты платежа не совпали с заказом.',
                $order,
                statusFrom: $order->status,
                statusTo: $order->status,
            );

            return response()->json(['error' => 'Payment details mismatch'], 422);
        }

        if (Order::query()
            ->where('payment_id', (string) $paymentId)
            ->where('id', '!=', $order->id)
            ->exists()) {
            return response()->json(['error' => 'Payment already associated with another order'], 422);
        }

        $providerStatus = $payment['payment_status'] ?? null;
        if (in_array($providerStatus, ['failed', 'expired'], true)) {
            $changedToFailed = DB::transaction(function () use ($order): bool {
                $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
                if ($lockedOrder->paid_at || $lockedOrder->status === 'payment_failed') {
                    return false;
                }

                $lockedOrder->update([
                    'status' => 'payment_failed',
                    'error_message' => 'Счёт NOWPayments истёк или платёж был отклонён.',
                ]);

                return true;
            });

            if ($changedToFailed) {
                $events->record(
                    'nowpayments',
                    'payment_terminal_received',
                    'NOWPayments подтвердил окончание неоплаченного счёта.',
                    $order,
                    statusFrom: $order->status,
                    statusTo: 'payment_failed',
                );
            }

            return response()->json(['received' => true]);
        }

        if ($providerStatus !== 'finished') {
            $events->record(
                'nowpayments',
                'payment_status_received',
                'NOWPayments подтвердил статус, который ещё не означает завершённую оплату.',
                $order,
                statusFrom: $order->status,
                statusTo: $order->status,
            );

            return response()->json(['received' => true]);
        }

        $paymentState = DB::transaction(function () use ($order, $paymentId, $events, $wallet): string {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->paid_at) {
                return $lockedOrder->payment_id === (string) $paymentId
                    ? ($lockedOrder->purpose === 'wallet_topup' ? 'already_credited' : 'already_paid')
                    : 'different_payment';
            }

            $oldStatus = $lockedOrder->status;
            $newStatus = $lockedOrder->purpose === 'wallet_topup' ? 'wallet_credited' : 'paid_unassigned';
            $lockedOrder->update([
                'payment_id' => (string) $paymentId,
                'paid_at' => now(),
                'status' => $newStatus,
                'error_message' => null,
            ]);
            if ($lockedOrder->purpose === 'wallet_topup') {
                $wallet->creditTopUp($lockedOrder);
            }
            $events->record(
                'nowpayments',
                $lockedOrder->purpose === 'wallet_topup' ? 'wallet_topup_credited' : 'webhook_verified',
                $lockedOrder->purpose === 'wallet_topup'
                    ? 'Пополнение лицевого счёта завершено и подтверждено NOWPayments.'
                    : 'Оплата завершена и подтверждена запросом к NOWPayments.',
                $lockedOrder,
                statusFrom: $oldStatus,
                statusTo: $newStatus,
                idempotencyKey: 'nowpayments-paid-order:'.$lockedOrder->id,
            );

            return $lockedOrder->purpose === 'wallet_topup' ? 'credited' : 'paid';
        });

        if ($paymentState === 'different_payment') {
            $events->record(
                'nowpayments',
                'webhook_rejected',
                'Заказ уже связан с другим платежом.',
                $order,
            );

            return response()->json(['error' => 'Order already paid by another payment'], 422);
        }

        if ($paymentState === 'paid') {
            ProvisionSubscription::dispatch($order->id);
        }

        return response()->json(['received' => true]);
    }

    private function decimalAmountToKopecks(mixed $amount): ?int
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || ! preg_match('/^\d+(?:\.\d+)?$/', (string) $amount)) {
            return null;
        }

        [$rubles, $kopecks] = array_pad(explode('.', (string) $amount, 2), 2, '');
        if (strlen($kopecks) > 2 && trim(substr($kopecks, 2), '0') !== '') {
            return null;
        }

        $minorUnits = ltrim($rubles, '0').str_pad(substr($kopecks, 0, 2), 2, '0');
        $minorUnits = ltrim($minorUnits, '0');

        if ($minorUnits === '' || strlen($minorUnits) > 18) {
            return $minorUnits === '' ? 0 : null;
        }

        return (int) $minorUnits;
    }
}
