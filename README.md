# SiteVPS

Сайт и Telegram-бот для VPN-подписок через 3x-ui. Один рублёвый лицевой счёт доступен на сайте и в Telegram.

## Возможности

- Тарифы, подписки и автоматическая выдача доступа через 3x-ui.
- Пополнение баланса через ЮKassa и NOWPayments; подписки оплачиваются с баланса.
- Личный кабинет, Telegram-бот и админ-панель.

## Требования

- PHP 8.3+, Composer 2, SQLite.
- Для установки на сервер: Ubuntu 24.04 LTS, домен и открытые порты 80/443.

## Локальный запуск

```sh
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan app:make-admin admin@example.com
php artisan serve
```

Для обработки очереди запустите отдельно:

```sh
php artisan queue:work database --tries=1
```

## Установка на сервер

Перед запуском направьте домен на сервер. Установщик выполняется от `root`; проверьте скрипт перед запуском:

```sh
curl -fsSL https://raw.githubusercontent.com/AlexK1984/sitevps/alexk1984-vpn-subscriptions-site/scripts/bootstrap.sh | sudo bash
```

Для обновления используйте [scripts/update.sh](scripts/update.sh), а не установщик:

```sh
curl -fsSL https://raw.githubusercontent.com/AlexK1984/sitevps/alexk1984-vpn-subscriptions-site/scripts/update.sh | sudo bash
```

Updater не создаёт резервную копию. Автоматического отката нет.

## Настройка

В `/admin` создайте тарифы и настройте 3x-ui, платёжные сервисы и Telegram. Пользователь пополняет баланс, затем оплачивает с него подписку. Команды бота: `/balance`, `/topup`, `/plans`; администратор может проверить баланс по email и выполнить `/adjust_balance email сумма причина`.

## Безопасность

Не добавляйте секреты и `.env` в Git. Храните `APP_KEY` и резервные копии базы отдельно: ключ нужен для чтения сохранённых учётных данных интеграций.
