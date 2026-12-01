# Призма Крипто. Аудит интеграции с PrismCore

Основание — ТЗ 2.0 от 01.12.2026, раздел 25 определяет интеграцию. Аудит проведён по локальным исходникам и общедоступным страницам. Планируемые идентификаторы, маршруты и таблицы ниже обозначают проектные решения.

Фактические настройки, контракт и проверки серверного блока 2А ведутся в [отчёте об учёте подписаний](accounting.md). В реализации зарезервированные единицы вычисляются по состоянию слотов под блокировкой пользователя. Для этого колонка в общем счётчике не потребовалась.

## 0. Что проверено

- Рабочее приложение в `smeta-expert-server` — SPA на Vue 3, TypeScript, Vite, Vue Router, Pinia и Vuetify. Backend в `server/` — Laravel 12, Sanctum 4 и MariaDB. В локальном Compose работали `app`, `db` (MariaDB 10.6), `web` и `worker`. Изменения в рабочей копии существовали до аудита; локальный `main` отставал на три коммита от имеющегося `origin/main`.
- Запрос метаданных через `Schema::getColumnListing` в контейнере с `APP_ENV=local` подтвердил таблицы планов, подписок, прав, событий, счётчиков, административного аудита, файлов, ссылок и байтовых резервов. В `usage_counters` есть `quantity` и границы периода, отдельного поля резерва нет. В `billing_subscriptions` нет колонки продукта. Запрос не читал строки пользователей и не записывал данные.
- Локальный `C:/xampp/htdocs/prismcore-landing` — отдельный Next.js 16 / React 19. Публичный [сайт PrismCore](https://prismcore.ru/) ведёт с кнопок входа на рабочий домен. Публичные [Призма Индексы](https://indices.prismcore.ru/) отдают индексируемый каталог; локальный код этого сайта находится в Laravel. Публичный веб-запрос к `crypto.prismcore.ru` в ходе аудита результата не дал.
- Исходники и конфигурация SDK сверены с первичными источниками ([активация](https://docs.cryptopro.ru/cades/plugin/plugin-activation), [FileAPI](https://docs.cryptopro.ru/cades/plugin/plugin-samples/plugin-samples-fileapi), [SignCades](https://docs.cryptopro.ru/cades/reference/cadescom/cadescom_interface/icpsigneddata2signcades), [VerifyCades](https://docs.cryptopro.ru/cades/reference/cadescom/cadescom_interface/icpsigneddata2verifycades), [кодирование и размер](https://docs.cryptopro.ru/cades/plugin/content-encoding)). Актуальный официальный загрузчик JS на момент проверки — 2.4.5, поддерживает Manifest V3 и передаёт объекты через установленное расширение и нативный компонент.
- Публичные HEAD к корню `app.prismcore.ru` и `indices.prismcore.ru` вернули `200` без `Content-Security-Policy` и `X-Robots-Tag`. DNS-резолвер рабочей станции вернул «DNS-имя не существует» для `crypto.prismcore.ru`. Эти наблюдения относятся к указанным публичным запросам. Production SSH, БД, S1, фактические настройки сессионных cookie, остальные заголовки CDN/Nginx, staging, расписание задач и восстановление копий не подтверждены. PoC от них независим.

## 1. Карта расширений

| Участок | Фактический путь | Решение по §25 |
|---|---|---|
| Маршруты и shell | `client/src/router/index.ts:53,398,533`, `client/src/layouts/AppShell.vue:438,681`, `client/src/plugins/{vuetify,theme,appTheme}.ts` | **Переиспользовать** общий shell, lazy routes, токены и sidebar. Добавить `app/crypto` с собственной локальной навигацией, общий app ID и безопасный вход на разрешённый маршрут. |
| Реестр | `client/src/modules/price-indices/{application,types}.ts`, `client/src/layouts/shell/AppMenu.vue:133,158`, `client/src/stores/billingCapabilities.ts`; отдельные capability у «Индексов» | **Расширить** существующий реестр, сохранив порядок, разрешения и ключи выбора «Смет», «Индексов», «Эксперта», «Парсера», админ-панели и ресурсов. Универсальный backend-реестр не найден. Crypto может публиковать capability из существующей авторизованной конфигурации платформы. |
| Вход, выход, регистрация, восстановление | `server/routes/api.php:85–136,173,622`, `server/bootstrap/app.php:26–46`, `server/app/Http/Controllers/Api/AuthController.php:110,153–185,237–243`, `server/app/Http/Middleware/EnforceSingleSession.php`, `client/src/{stores,api}/auth.ts` | **Переиспользовать** ID пользователя, Sanctum, CSRF, блокировку, восстановление и смену идентификатора сессии. Для Crypto проверить наличие рабочей web-сессии явно: текущий middleware допускает собственный путь для bearer-токенов. Без самостоятельных cookies, токенов, аккаунтов или SSO. |
| Возврат после входа и потеря сессии | `router/index.ts:398–492`, `LoginView.vue:463`, `AuthPinLogin.vue:139`, `client/src/api/axios.ts:142–198`, `client/src/composables/useUnsavedGuard.ts`, `AppShell.vue:681` | **Расширить** общую обработку для Crypto. На входе хранить только известный относительный маршрут по точному списку и протянуть через login, PIN и onboarding. Сейчас проверка на `/` недостаточна для контракта §25, а onboarding теряет цель. Общий interceptor на `401/419` может размонтировать рабочий экран. Нужен lifecycle guard, чтобы текущий нативный вызов мог завершиться со скачиванием результата. Явный выход должен спрашивать до очистки сессии. |
| Пользователи, роли, кабинет | `server/app/Models/User.php:82–108`, `AuthController.php:254–271`, `AccountSettingsDialog.vue`, `UserBillingView.vue`, `AccountStorageSection.vue` | **Переиспользовать** текущие пользовательские роли, кабинет и биллинг. Добавить в общий аккаунт план, UTC-границы с показом даты, used/reserved/remaining, состояние синхронизации. `/settings` связан с настройками расчёта смет. Организационный tenant и универсальный продуктовый RBAC в проверенных путях не найдены; P0 с субъектом `user`. |
| Подписки и платежи | `server/database/migrations/2026_04_27_000001_create_billing_foundation_tables.php`, `BillingPlan`, `BillingSubscription`, `FeatureEntitlement`, `server/app/Services/Billing/{BillingContextResolver,UserCheckoutService,SubscriptionActivationService}.php`, `BillingWebhookController.php` | **Переиспользовать** права из действующего плана и формат `feature_entitlements`. Подписка существует на уровне аккаунта: `SubscriptionActivationService.php:35–70` обновляет или заменяет активную подписку пользователя, и `AdminBillingUserSubscriptionsController.php:42–64,308–319` делает то же при ручном назначении. Отдельный тариф Crypto через эти маршруты изменил бы другие права аккаунта. Для P0 выдавать независимое временное право Crypto в `feature_entitlements`; для продажи отдельного плана понадобится продуктовый контекст в существующем checkout, активации и resolver. Права проверять по началу и концу периода. Цены не согласованы. |
| Доступ и лимиты | `server/config/billing.php`, `server/app/Services/Billing/{BillingGateService,FeatureGateService,QuotaService,UsageTracker}.php` | **Расширить** общие модели через отдельную строгую ветку метрики  Crypto. Текущий gate поддерживает режимы наблюдения и fail-open; `QuotaService` — заглушка; `UsageTracker` выполняет best-effort запись без блокировки счётчика; у `usage_events.idempotency_key` обычный индекс. Унаследованные режимы и обработка остальных метрик сохраняются. |
| Администрирование | `server/routes/api.php:665,731–760`, `server/app/Http/Controllers/Api/Admin/{AdminBillingPlansController,AdminBillingUserSubscriptionsController}.php`, `billing_subscription_events`, `server/app/Models/AdminAuditLog.php`, `AdminLayout.vue`, `AdminBillingView.vue` | **Расширить** существующую панель и **переиспользовать** `admin_audit_logs` для причин и before/after, по образцу `AdminLLMProfileController.php:69`. У редактирования плана нет version check. Для политики Crypto добавить разграниченные серверные Gate-права и проверку ожидаемой версии. Существующий вход в сервисную консоль ограничен `User::canAccessServiceConsole()` с ID `1`. Административные права Crypto должны быть явно определены. |
| S1 и удаление | `server/config/filesystems.php:73`, `server/app/Services/Storage/{AccountFileStorage,StorageUsageService,ObjectStorage,StorageQuotaService}.php`, `AccountStorageController.php`, `2026_09_28_000001_create_account_storage_tables.php`, `server/routes/console.php:3–4` | **Не требуется для P0. Расширить в P2** существующий поток reserve → private S1 → DB finalize + ссылки → компенсация, учёт общих байтов, авторизованное чтение и удаление. Сейчас потребители и reconciliation рассчитаны на `expert`/`smeta`; общий диск поддерживает коллекции внутри текущего префикса. Нужны Crypto namespace и продуктовый предел, единая запись объекта, изоляция владельца, сроки и проверка восстановления. Не использовать legacy-диск как замену S1 для нового архива. |
| Публичный сайт и справка | `server/routes/web.php:21–69`, `server/config/price_indices.php`, `server/resources/views/price-indices/public/`, `client/vite.config.public-price-indices.ts`, `docs/package.json` | **Переиспользовать подход** статeless Laravel/Blade на выделенном host. **Создать** отдельные доменные routes, Blade, robots/sitemap/canonical, справку, CTA на `app.prismcore.ru/app/crypto/{sign,verify}` и источник опубликованных условий из политики. Индексы служат ориентиром по структуре и доступности. Публичный Crypto изначально выключен. |
| Развёртывание | `docker/{app,spa}/nginx.conf`, `docker/host-nginx/app.prismcore.ru.conf.example`, `docker-compose.yml`, `deploy-app:116–146`, `backup-db.sh` | **Переиспользовать** SPA history fallback, Laravel proxy, health-check, DB backup и миграционный шаг. Подтвердить выполнение Laravel scheduler в staging и production. В checkout нет видимого `.github/workflows` и не подтверждён backup для S1. Шаблон vhost и smoke/rollback понадобятся перед запуском. |

## 2. Доступ и учёт

```mermaid
flowchart LR
  Public[crypto.prismcore.ru] -->|Известный маршрут| Router[Рабочий SPA]
  Router --> Session{Действующая сессия}
  Session -->|Вход необходим| Login[Общий вход PrismCore]
  Login -->|Проверенный маршрут| Router
  Session --> API[Доступ и лимит Crypto]
  API -->|Разрешение и слот| UI[Явное действие в Crypto]
  UI --> Plugin[КриптоПро на устройстве]
  Plugin -->|CMS в памяти| Download[Локальное скачивание]
  UI -->|ID слота и нормализованный исход| API
```

Предлагаемые API под общим `/api/crypto`: `GET /entitlements`, `POST /operations/reserve`, `POST /operations/{id}/start`, `POST /operations/{id}/settle`, `POST /operations/{id}/cancel`. Инициирование проверяет активную рабочую сессию, роль, продукт, kill switch, параметры запроса, rate limit и остаток. При смене сессии новый вызов CSP прекращается. Скачать фактически полученный результат можно в текущей вкладке; при явном выходе чувствительное состояние очищается. После сетевого сбоя повторяется только settlement с теми же ID. Успех в статистике означает, что клиент сообщил о получении результата плагина.

Базовая политика — бесплатный вход без платежей, 20 документов за календарный месяц `Europe/Moscow` как стартовая настройка, бесплатная проверка, платное право по действующему назначению. `null` означает безлимит, `0` запрещает начало. Приоритеты: блокировка → разрешение функции и роль → активное исключение → действующее назначение → бесплатное правило. Формат ответа, граница периода и версия политики фиксируются тестами. Запросы передают случайные ID, количество, тип и короткие коды исхода. Файлы, подписи, хэши, имена и сведения сертификатов остаются локально.

Атомарность строится вокруг уникальной строки `usage_counters` за текущий период. Порядок блокировок единый: счётчик периода → резерв → слот. Reserve и start повторно проверяют свежую политику. Период операции закрепляется в резерве; старый уже начатый слот учитывается в старом периоде. При понижении лимита новые резервы не выдаются до появления остатка. Резерв свободного слота истекает через настраиваемый срок; начатый слот без исхода временно становится `unknown` с отдельным сроком удержания. Опоздавшие результаты после освобождения фиксируются как поздние сведения без автоматического списания и без переноса в новый период. Конкретный срок хранения и политика сверки подлежат подтверждению перед запуском. Резерв и settlement идемпотентны; конфликт ключа с иными параметрами возвращает ошибку, а не новый резерв.

```mermaid
erDiagram
  USERS ||--o{ BILLING_SUBSCRIPTIONS : has
  BILLING_PLANS ||--o{ BILLING_SUBSCRIPTIONS : defines
  USERS ||--o{ FEATURE_ENTITLEMENTS : owner
  USERS ||--o{ USAGE_COUNTERS : owner
  USAGE_COUNTERS ||--o{ CRYPTO_RESERVATIONS : holds
  CRYPTO_RESERVATIONS ||--|{ CRYPTO_SLOTS : contains
  CRYPTO_SLOTS o|--o| USAGE_EVENTS : settles
  CRYPTO_POLICY_VERSIONS ||--o{ CRYPTO_RESERVATIONS : version
  USERS ||--o{ ADMIN_AUDIT_LOGS : actor
  CRYPTO_POLICY_VERSIONS ||--o| ADMIN_AUDIT_LOGS : change
```

### План добавочных миграций после PoC

1. Проверить существующие колонки, ограничения и биллинг-данные на тестовой копии. Зарезервировать код `crypto.sign.documents`. Для строгой ветки добавить `reserved_quantity` с нулевым default в `usage_counters`; `quantity` остаётся использованным. Сохранить единственный общий счётчик. `usage_events` наполнять в транзакции Crypto и защитить от повтора через уникальную связь со слотом, без изменения уникальности исторических ключей других метрик.
2. Добавить резервы и слоты с FK, уникальным `(user_id, idempotency_key)`, индексом срока/состояния и неизменной ссылкой на UTC-период и версию политики. ID и причины ошибок строго валидировать; метаданные документов отсутствуют в схеме. Для изменения версии политики записывать в существующий `admin_audit_logs` актор, время, причину и before/after в одной транзакции. Персональные исключения опирать на `feature_entitlements`, сохраняя актуальные интервалы и проверяя детерминированность правил.
3. Миграции и выключенная конфигурация первыми, затем backend, затем видимость в SPA для ограниченной тестовой группы. У scheduler и HTTP должны быть один алгоритм и порядок блокировок. На rollback сначала остановить выдачу новых операций и завершить сверку, затем откатить код. После появления history предпочесть архивирование и forward-fix откату с удалением данных. Тестировать migrate/rollback на одноразовой БД.
4. P2 отдельными миграциями добавляет бизнес-ссылки на `storage_files`, product namespace и retention. Версии документов «Эксперта»/«Смет» связывать только после авторизованного выбора неизменной версии. Архив использует байтовый резерв S1, отдельный от резерва операций подписи.

## 3. ADR. Общий origin и граница квоты

Решение — рабочий `/app/crypto` на `app.prismcore.ru`, публичный host без рабочей сессии и SDK. Рабочие cookies должны оставаться host-only. Текущая конфигурация Laravel (`server/config/session.php:159,172,185,202`) использует env для домена и Secure, HttpOnly по умолчанию, SameSite lax. Проверка фактических заголовков и cookie обязательна до пилота. Будущее выделение рабочего origin требует отдельного ADR и проектирования OIDC Authorization Code + PKCE.

Общий origin даёт существующую сессию и shell, но расширяет последствия XSS. В проверенном коде найдено `v-html="item.body"` в `UserNotificationsPanel.vue:82`; `AdminNotificationController.php:87,102,151` сохраняет строку уведомления, `UserNotificationController.php:37` отдаёт её. Это подтверждённый путь HTML, с правами существующей админки. Перед пилотом проверить и безопасно ограничить его и остальные HTML sinks. У `client/index.html:8,69` есть inline-скрипты. Подтвердить CSP в реальном браузере, рассмотреть nonce/hash или вынесение inline и использовать минимальный список точных URL официальных расширений SDK. Проверить сторонние assets, аналитику, загрузки, iframe, обработку локального Blob и блокировку service worker/клиентского хранилища для файлов. Нативный трафик проверки доверия измерять отдельно от панели браузера.

Лимит контролирует штатный интерфейс. CSP на устройстве может работать вне этого интерфейса; сервер не может независимо подтвердить результат, не получив дополнительные сведения о подписи. При неизвестном исходе приоритет у сохранности пользовательской работы и честной статистики. Серверные ресурсы архива, экспорт и доступ проверяются независимо и строго на backend.

## 4. Этапы, приёмка и открытые решения

| Блок | Граница, зависимости и критерии |
|---|---|
| 1. PoC | Только `client/crypto-poc/`, `client/src/modules/crypto/provider/` и `docs/crypto/`. Loopback, проверенный официальный JS, загрузка по явному действию, файл в памяти, текущий пользовательский store, detached/attached BES, обратная проверка, локальная загрузка CMS. Без импорта в дерево SPA и без БД. Проверки типизации, контракта SDK, заголовков, реального Chrome/КриптоПро и независимого CLI по ручному сценарию. |
| 2A. Серверная политика и учёт | `server/app/{Domain,Services,Models,Http}`, API и console, добавочные миграции, целевые тесты. Проверить вышеприведённые инварианты, INT05–16/18–21, параллельность на MariaDB, безопасные ошибки и выключенную конфигурацию. |
| 2B. Shell, кабинет, admin | `client/src/modules/crypto`, общий shell/router, существующий кабинет и admin; зависит от контракта 2A и оценки общего origin. Проверить INT01–05/09/15–17/20–23, клавиатуру и desktop/mobile, остальные пункты меню и входы. |
| 2C. Публичный сайт | Отдельный доменный web-маршрут, Blade и публичные assets, источник условий из 2A, шаблон vhost и справка. INT24, canonical/robots/sitemap и отсутствие cookies и загрузки КриптоПро на публичном сайте. |
| 3. P0 signing, verification, hardening | Пакет подписаний, ZIP, модель верификации и протокол, список сертификатов, диагностика и UX, сеть без чувствительных данных. A01–A30, UX01–UX23, INT P0, реальная совместимость. После готовности — правовой и эксплуатационный допуск. |
| 4–6. P1/P2/P3 | Раздельная приёмка штампа, соподписи, крупных файлов и доверенного времени. Шифрование после правового допуска. Общий S1, обмен и версии документов в P2, МЧД и внешний API в P3. |

Регрессионные опоры: `client/src/modules/price-indices/application.spec.ts`, `client/src/components/settings/AccountStorageSection.spec.ts`, Vitest guards для новых маршрутов, `server/tests/{Unit,Feature}/Billing`, `Feature/PriceIndices/PublicSeoTechnicalAuditTest.php`, `Feature/Billing/AccountStorageLifecycleTest.php`, `Integration/AccountStorageReservationRaceTest.php`. Приёмка спланирована, её результат фиксируется отдельно.

До публичного запуска подтвердить нативную матрицу и предельные размеры, безопасный общий origin, действующее расписание очистки, резервное копирование, юридическую модель и право на поставку SDK, сроки учёта и диагностики, параметры тарифа, порядок пилота, rollback и согласование релиза. Подтверждение юридического статуса подписи, владельца сертификата или его полномочий требует отдельной проверки.
