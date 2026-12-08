<?php

namespace App\Services;

use App\Exceptions\WalletException;
use App\Models\Order;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

class WalletService
{
    public function adjustFromRubles(
        User $user,
        User $actor,
        string $amount,
        string $reason,
        ?string $idempotencyKey = null,
    ): WalletTransaction {
        $amount = str_replace(',', '.', trim($amount));
        if (! preg_match('/^([+-]?)(\d{1,12})(?:\.(\d{1,2}))?$/', $amount, $matches)) {
            throw new WalletException('Укажите сумму в рублях, например 250,00 или -50.');
        }

        $kopecks = ((int) $matches[2] * 100) + (int) str_pad($matches[3] ?? '', 2, '0');
        if ($kopecks === 0) {
            throw new WalletException('Сумма изменения должна быть больше нуля.');
        }
        if (($matches[1] ?? '') === '-') {
            $kopecks *= -1;
        }

        return $this->changeBalance(
            $user,
            $kopecks,
            'admin_adjustment',
            $actor,
            trim($reason),
            null,
            $idempotencyKey,
        );
    }

    public function creditTopUp(Order $order): WalletTransaction
    {
        if ($order->purpose !== 'wallet_topup' || $order->amount_kopecks < 1) {
            throw new WalletException('Некорректный заказ на пополнение баланса.');
        }

        return $this->changeBalance(
            $order->user,
            $order->amount_kopecks,
            'top_up',
            null,
            'Пополнение через '.$order->paymentMethodLabel().'.',
            $order,
            'wallet-top-up-order:'.$order->id,
        );
    }

    public function chargeForSubscription(Order $order, ?string $idempotencyKey = null): WalletTransaction
    {
        return $this->changeBalance(
            $order->user,
            -$order->amount_kopecks,
            'subscription_purchase',
            null,
            $order->subscriptionActionLabel().': '.$order->tariff?->name,
            $order,
            $idempotencyKey ?? 'wallet-subscription-order:'.$order->id,
        );
    }

    private function changeBalance(
        User $user,
        int $amountKopecks,
        string $type,
        ?User $actor,
        string $reason,
        ?Order $order,
        ?string $idempotencyKey,
    ): WalletTransaction {
        if ($amountKopecks === 0
            || ($type === 'admin_adjustment' && $reason === '')
            || mb_strlen($reason) > 255) {
            throw new WalletException('Для изменения баланса укажите ненулевую сумму и причину.');
        }

        return DB::transaction(function () use ($user, $amountKopecks, $type, $actor, $reason, $order, $idempotencyKey): WalletTransaction {
            if ($idempotencyKey !== null) {
                $existing = WalletTransaction::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->user_id !== $user->id
                        || $existing->type !== $type
                        || $existing->amount_kopecks !== $amountKopecks
                        || $existing->order_id !== $order?->id
                        || $existing->actor_id !== $actor?->id
                        || $existing->reason !== $reason) {
                        throw new WalletException('Идентификатор операции уже использован для другого изменения.');
                    }

                    return $existing;
                }
            }

            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($amountKopecks > 0 && $lockedUser->balance_kopecks > PHP_INT_MAX - $amountKopecks) {
                throw new WalletException('Баланс превышает допустимый предел.');
            }
            $newBalance = $lockedUser->balance_kopecks + $amountKopecks;
            if ($newBalance < 0) {
                throw new WalletException('На лицевом счёте недостаточно средств.');
            }

            $lockedUser->update(['balance_kopecks' => $newBalance]);

            return WalletTransaction::query()->create([
                'user_id' => $lockedUser->id,
                'actor_id' => $actor?->id,
                'order_id' => $order?->id,
                'type' => $type,
                'amount_kopecks' => $amountKopecks,
                'balance_after_kopecks' => $newBalance,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey,
            ]);
        });
    }
}
