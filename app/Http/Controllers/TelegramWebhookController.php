<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentGatewayException;
use App\Exceptions\WalletException;
use App\Jobs\ProvisionSubscription;
use App\Models\PaymentSettings;
use App\Models\Tariff;
use App\Models\TelegramLinkToken;
use App\Models\User;
use App\Services\NowPaymentsClient;
use App\Services\TelegramBotClient;
use App\Services\WalletCheckoutService;
use App\Services\WalletService;
use App\Services\YooKassaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TelegramWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        TelegramBotClient $bot,
        WalletCheckoutService $checkout,
        WalletService $wallet,
        YooKassaClient $yooKassa,
        NowPaymentsClient $nowPayments,
    ): JsonResponse {
        $secret = (string) config('services.telegram.webhook_secret');
        $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');
        abort_if($secret === '' || ! hash_equals($secret, $providedSecret), 403);

        $update = $request->all();
        $preCheckoutQuery = data_get($update, 'pre_checkout_query');
        if (is_array($preCheckoutQuery)) {
            $queryId = data_get($preCheckoutQuery, 'id');
            if (is_string($queryId) && $queryId !== '') {
                $bot->answerPreCheckoutQuery($queryId, false, 'Оплата Telegram Stars отключена. Используйте лицевой счёт.');
            }

            return response()->json(['ok' => true]);
        }

        $message = data_get($update, 'message');
        $callback = data_get($update, 'callback_query');
        $chatId = data_get($message, 'chat.id', data_get($callback, 'message.chat.id'));
        $telegramUserId = data_get($message, 'from.id', data_get($callback, 'from.id'));
        $text = trim((string) data_get($message, 'text', ''));

        if ((! is_string($chatId) && ! is_int($chatId)) || (! is_string($telegramUserId) && ! is_int($telegramUserId))) {
            return response()->json(['ok' => true]);
        }

        $chatId = (string) $chatId;
        $telegramUserId = (string) $telegramUserId;
        if (is_array(data_get($message, 'successful_payment'))) {
            $bot->sendMessage(
                $chatId,
                'Оплата Telegram Stars отключена. Если вы завершили ранее созданный счёт, обратитесь к администратору и не оплачивайте повторно.',
            );

            return response()->json(['ok' => true]);
        }
        if ($callback) {
            $bot->answerCallback((string) data_get($callback, 'id'), 'Запрос принят.');
            $text = (string) data_get($callback, 'data', '');
        }

        if (preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9]+)$/', $text, $matches)) {
            $linked = $this->linkAccount($telegramUserId, $matches[1]);
            $bot->sendMessage($chatId, $linked
                ? 'Аккаунт привязан. Баланс и покупки общие с сайтом. Команды: /balance, /topup, /plans.'
                : 'Ссылка недействительна или уже использована. Создайте новую в личном кабинете.');

            return response()->json(['ok' => true]);
        }

        $user = User::query()->where('telegram_user_id', $telegramUserId)->first();
        if (! $user) {
            $bot->sendMessage($chatId, 'Сначала создайте аккаунт на сайте и привяжите его через личный кабинет.');

            return response()->json(['ok' => true]);
        }
        if (! $user->is_active) {
            $bot->sendMessage($chatId, 'Учётная запись отключена. Обратитесь к администратору сайта.');

            return response()->json(['ok' => true]);
        }

        if ($chatId !== $telegramUserId
            && (str_starts_with($text, '/balance') || str_starts_with($text, '/adjust_balance')
                || str_starts_with($text, '/topup') || str_starts_with($text, '/plans')
                || str_starts_with($text, 'topup:') || str_starts_with($text, 'buy:'))) {
            $bot->sendMessage($chatId, 'Для работы со счётом откройте личный чат с ботом.');

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^\/balance(?:@\w+)?(?:\s+(\S+))?$/', $text, $matches)) {
            $target = $user;
            if (! empty($matches[1])) {
                if (! $user->is_admin) {
                    $bot->sendMessage($chatId, 'Просматривать баланс других пользователей могут только администраторы.');

                    return response()->json(['ok' => true]);
                }
                $target = User::query()->where('email', strtolower($matches[1]))->first();
                if (! $target) {
                    $bot->sendMessage($chatId, 'Пользователь с таким email не найден.');

                    return response()->json(['ok' => true]);
                }
            }
            $bot->sendMessage($chatId, 'Баланс '.$target->email.': '.number_format($target->balance_kopecks / 100, 2, ',', ' ').' ₽.');

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^\/adjust_balance(?:@\w+)?\s+(\S+)\s+([+-]?\d+(?:[.,]\d{1,2})?)\s+(.+)$/u', $text, $matches)) {
            if (! $user->is_admin) {
                $bot->sendMessage($chatId, 'Изменять баланс могут только администраторы.');

                return response()->json(['ok' => true]);
            }
            $target = User::query()->where('email', strtolower($matches[1]))->first();
            if (! $target) {
                $bot->sendMessage($chatId, 'Пользователь с таким email не найден.');

                return response()->json(['ok' => true]);
            }
            try {
                $transaction = $wallet->adjustFromRubles(
                    $target,
                    $user,
                    $matches[2],
                    $matches[3],
                    is_string(data_get($update, 'update_id')) || is_int(data_get($update, 'update_id'))
                        ? 'telegram-admin-adjustment:'.data_get($update, 'update_id')
                        : null,
                );
            } catch (WalletException $exception) {
                $bot->sendMessage($chatId, $exception->getMessage());

                return response()->json(['ok' => true]);
            }
            $bot->sendMessage(
                $chatId,
                'Баланс '.$target->email.' изменён на '.$transaction->amountLabel()
                    .'. Новый баланс: '.number_format($transaction->balance_after_kopecks / 100, 2, ',', ' ').' ₽.',
            );

            return response()->json(['ok' => true]);
        }

        $settings = PaymentSettings::current();
        if ($text === '/topup' || $text === '/topup@'.ltrim((string) config('services.telegram.bot_name'), '@')) {
            $keyboard = [];
            foreach ([100, 500, 1000] as $rubles) {
                $buttons = [];
                if ($settings->yookassa_enabled && $yooKassa->configured()) {
                    $buttons[] = ['text' => $rubles.' ₽ · ЮKassa', 'callback_data' => 'topup:yookassa:'.$rubles];
                }
                if ($settings->nowpayments_enabled && $settings->nowpayments_rub_verified && $nowPayments->configured()) {
                    $buttons[] = ['text' => $rubles.' ₽ · криптовалюта', 'callback_data' => 'topup:nowpayments:'.$rubles];
                }
                if ($buttons !== []) {
                    $keyboard[] = $buttons;
                }
            }
            $bot->sendMessage(
                $chatId,
                $keyboard === [] ? 'Пополнение временно недоступно.' : 'Баланс: '.number_format($user->balance_kopecks / 100, 2, ',', ' ').' ₽. Выберите сумму и способ пополнения:',
                $keyboard,
            );

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^topup:(yookassa|nowpayments):(\d+)$/', $text, $matches)) {
            $provider = $matches[1];
            $enabled = $provider === 'yookassa'
                ? $settings->yookassa_enabled && $yooKassa->configured()
                : $settings->nowpayments_enabled && $settings->nowpayments_rub_verified && $nowPayments->configured();
            if (! $enabled) {
                $bot->sendMessage($chatId, 'Этот способ пополнения сейчас недоступен. Отправьте /topup для нового списка.');

                return response()->json(['ok' => true]);
            }
            try {
                $order = $checkout->createTopUp(
                    $user,
                    (int) $matches[2] * 100,
                    $provider,
                    route('dashboard', absolute: true),
                    is_string(data_get($update, 'update_id')) || is_int(data_get($update, 'update_id'))
                        ? 'telegram-wallet-topup:'.$user->id.':'.data_get($update, 'update_id')
                        : null,
                );
            } catch (WalletException|PaymentGatewayException) {
                $bot->sendMessage($chatId, 'Не удалось создать счёт. Попробуйте позже.');

                return response()->json(['ok' => true]);
            }
            $bot->sendMessage($chatId, 'Для пополнения лицевого счёта перейдите по ссылке: '.$order->payment_url);

            return response()->json(['ok' => true]);
        }

        if (in_array($text, ['/start', '/plans', '/renew'], true)) {
            $tariffs = Tariff::query()->where('is_active', true)->orderBy('price_kopecks')->get();
            $keyboard = $tariffs->map(fn (Tariff $tariff): array => [[
                'text' => $tariff->name.' — '.$tariff->priceLabel(),
                'callback_data' => 'buy:'.$tariff->id,
            ]])->all();
            $bot->sendMessage(
                $chatId,
                'Единый баланс: '.number_format($user->balance_kopecks / 100, 2, ',', ' ')
                    .' ₽. Подписки оплачиваются только с него. Отправьте /topup для пополнения.',
                $keyboard,
            );

            return response()->json(['ok' => true]);
        }

        if (preg_match('/^buy:(\d+)$/', $text, $matches)) {
            $tariff = Tariff::query()->whereKey((int) $matches[1])->where('is_active', true)->first();
            if (! $tariff) {
                $bot->sendMessage($chatId, 'Этот тариф больше недоступен. Отправьте /plans для списка тарифов.');

                return response()->json(['ok' => true]);
            }
            $subscription = $user->subscription()->first();
            $replacement = $subscription?->isActive() && $subscription->tariff_id !== $tariff->id;
            try {
                $order = $checkout->purchaseSubscription(
                    $user,
                    $tariff,
                    (bool) $replacement,
                    is_string(data_get($update, 'update_id')) || is_int(data_get($update, 'update_id'))
                        ? 'telegram-wallet-purchase:'.$user->id.':'.data_get($update, 'update_id')
                        : null,
                );
            } catch (WalletException $exception) {
                $bot->sendMessage($chatId, $exception->getMessage().' Отправьте /topup, чтобы пополнить счёт.');

                return response()->json(['ok' => true]);
            }
            if ($order->wasRecentlyCreated) {
                ProvisionSubscription::dispatch($order->id);
            }
            $bot->sendMessage($chatId, 'Подписка оплачена с лицевого счёта и передана в обработку.');

            return response()->json(['ok' => true]);
        }

        if (str_starts_with($text, '/adjust_balance') && $user->is_admin) {
            $bot->sendMessage($chatId, 'Формат: /adjust_balance email@example.com сумма причина. Сумма может быть со знаком минус.');

            return response()->json(['ok' => true]);
        }

        $bot->sendMessage($chatId, 'Команды: /balance — баланс, /topup — пополнение, /plans — тарифы. Администратор: /balance email и /adjust_balance email сумма причина.');

        return response()->json(['ok' => true]);
    }

    private function linkAccount(string $telegramUserId, string $token): bool
    {
        return DB::transaction(function () use ($telegramUserId, $token): bool {
            $link = TelegramLinkToken::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if (! $link || $link->used_at || $link->expires_at->isPast()) {
                return false;
            }

            $user = User::query()->whereKey($link->user_id)->lockForUpdate()->first();

            if (! $user || ! $user->is_active || $user->telegram_user_id || User::query()->where('telegram_user_id', $telegramUserId)->exists()) {
                return false;
            }

            $user->update(['telegram_user_id' => $telegramUserId]);
            $link->update(['used_at' => now()]);

            return true;
        });
    }
}
