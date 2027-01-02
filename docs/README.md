# Документация Avilona_turfirma

Дата актуализации содержания: **2027-01-02** (закрытие подготовки LEGAL S1-B — реестр публикаций и доверенное время, Gates 1–2, только документация); ранее — **2026-12-31** (консолидация проектных решений LEGAL S1-B, Gates 1–5, только документация); ранее — **2026-12-30** (закрытие LEGAL S1-B / компоновка legal-проверки в сборщике, только документация); ранее — **2026-12-29** (закрытие LEGAL S1-B / S1B-PKG-PREP-01, только документация); ранее — **2026-12-27** (закрытие LEGAL S1-B / S1B-RT-PREP-01, только документация); в тот же день — закрытие LEGAL S1-B / B1b-R, только документация; до этого — **2026-12-21** (закрытие LEGAL S1-B / B1b-V, только документация); до этого — **2026-12-20** (закрытие LEGAL S1-B / B1a и ход ORG-RKN-01, только документация); до этого — **2026-12-08** (ход ORG-RKN-01, только документация; до этого — 2026-11-25, закрытие LEGAL S1-A, только документация; 2026-11-21 ROADMAP-SYNC-05; 2026-11-20 ROADMAP-SYNC-04 и 2026-11-15 ROADMAP-SYNC-03; ранее — 2026-10-19, ROADMAP-SYNC-01). Исторические разделы ниже (§4–§13, ledger в §1.1) **не переписывались**; где они расходятся с §1.0, §8.1, §13 и `docs/roadmap.md` §A10 — актуальны последние.

> **Статус этапов, порядок работ (NEXT), решения владельца, открытые решения и production readiness ведутся ТОЛЬКО в [`docs/roadmap.md`](roadmap.md) — единственном каноническом источнике.** Этот файл — индекс документации, workflow/guards и checkpoint ledger; любые упоминания «следующего шага» ниже либо исторические, либо ссылаются на roadmap. При расхождении прав `docs/roadmap.md`.

## 1. Текущий checkpoint

### 1.0 Сводка текущего состояния (на 2026-11-15; статусы — только в `docs/roadmap.md`)

Этот раздел — краткая справка (пункты A, B, P, Q, R плана handoff). Пункты C–O (карта этапов, история NOV-PUBLIC, тесты, критический путь ноября, цель 31 января 2027, VPS, контент, SEO, юридические документы, GO/NO-GO, риски, следующие шаги) — в [`docs/roadmap.md` §A10](roadmap.md). Здесь они **не дублируются**.

**A. Назначение.** Laravel-сайт и внутренняя CRM туристического агентства ООО «Авилона» (Санкт-Петербург): публичный сайт (каталог стран/направлений, статьи, контакты, юридические документы, поиск туров через модуль Tourvisor), личные кабинеты Tourist / Manager / Admin, Booking, защищённые чат и документы, `Inquiry` и аудит. Два срока владельца: **публичный сайт на avilona.ru в ноябре 2026** (доступный, пригодный к использованию, технически индексируемый) и **31 января 2027 — целевая сдача согласованного полного проекта**. Ноябрьский запуск ≠ завершение CRM (`roadmap.md` §A1.1, §A10.G/H).

**B. Стек (проверено по `composer.json`, `composer.lock`, `package.json`, коду; 2026-11-15).**

| Компонент | Значение |
|---|---|
| Backend | Laravel **12.72.0** (`composer.lock`), `php ^8.3` (после NOV-PUBLIC-03B-L1, `b7adafda`); код поддерживает PHP 8.3 – 8.5 |
| PHP-расширения (из lock) | ctype, dom, fileinfo, filter, gd, hash, json, libxml, mbstring, openssl, pcre, session, tokenizer + `pdo_mysql` |
| БД | MySQL; целевой reported сервер **8.4.13** (миграции на 8.4.13 **не проверены**; прежние MySQL-проверки — на disposable MySQL 9.7.1); тесты — SQLite `:memory:` |
| Frontend | Blade + Bootstrap 5 (публичный layout подключает Bootstrap с CDN); Vite 7.3.6 + `laravel-vite-plugin` 2.1.0 только для сборки; release-пакет не содержит `node_modules`/`public/dist` |
| Маршруты | `routes/web.php` (CRM + публичные), `routes/public.php` (только публичные — 23 объявления), `routes/seo.php` (`robots.txt`, `sitemap.xml`), `routes/api.php`; при `RELEASE_PUBLIC_ONLY=true` регистрируются только `public.php` + `seo.php` (`RouteServiceProvider`, `config/release.php`; по умолчанию OFF) |
| Аутентификация/роли | `admin`, `manager`, `tourist` (`CheckRole`, `EnsureAccountIsActive`, Sanctum для API); приоритет `admin > назначенный manager > владелец-турист` |
| Файлы | диски `local`/`public`/`s3` в `config/filesystems.php`; документы Booking, личные документы и вложения чата — диск `local` (`storage/app`, не публичный), скачивание через авторизованные маршруты; аватары — диск `public` (нужен `storage:link`; только CRM) |
| Почта | Laravel Mail, `MAIL_MAILER` по умолчанию `smtp`; SMTP-доставка на сервере **не проверена** |
| Очередь / scheduler | `QUEUE_CONNECTION` по умолчанию `sync`; единственный `ShouldQueue` — `ImportTourvisorInquiry` (CRM); одна задача расписания — `bookings:send-trip-reminders` ежедневно 10:00 (CRM) |
| Интеграции | Tourvisor (модуль на публичной странице; Export API и webhook — только CRM, в public-only профиле маршрутов нет), RSS-синхронизация новостей (команда), Google Maps за consent-гейтом |
| Trusted proxies | **не настроены в коде** (`TrustProxies::$proxies = null`, переменная окружения не читается) — риск R-V4 в `roadmap.md` §A10.N |
| Версии PHP локально | CLI `PATH` → **8.4.13**; WampServer: 8.5.12, 8.4.13; **8.3.32 уязвим — не использовать как runtime**; 8.3.36 — только изолированная проверенная сборка (в WAMP не установлена) |

**P. Правила сотрудничества ChatGPT ↔ Claude Code.**
- Владельцу — по-русски; implementation prompts для Claude Code и финальные технические отчёты Claude Code — **по-английски**.
- Для каждой задачи Claude Code ChatGPT-ассистент **вне prompt** рекомендует: модель, режим, effort и **НОВЫЙ ЧАТ / ПРОДОЛЖИТЬ ТЕКУЩИЙ**; эти настройки **не** кладутся внутрь английского prompt. Не использовать дороже, чем нужно (достаточно подходящих настроек Sonnet 5.5). Предпочитать один полный копируемый prompt без повторного контекста; не просить ZIP без необходимости; беречь кредиты владельца.
- После полностью пройденной scoped-проверки обычный guarded commit + push разрешён без нового согласования; **отдельное согласие владельца** нужно для: расширения scope, опасных/необратимых действий, production-изменений, реальных БД, неутверждённой инфраструктурной работы. Не менять несвязанную функциональность; не деплоить без разрешения; не использовать auto-accept для рискованных правок.
- Ручные PowerShell-инструкции — только полные копируемые блоки, без частичных фрагментов.
- Любые действия на VPS — только через координацию с инфраструктурным чатом и явное разрешение владельца (`roadmap.md` §A10.I).

**Q. Защита баз данных (жёстко).** Canonical local DB `turfirma_rebuild_v4` **никогда** не открывать (даже read-only) без отдельного явного разрешения владельца; не использовать локальные порты WAMP **3306 / 3308**; не использовать default `.env` подключение для операций с данными; никаких DROP/CREATE/деструктивных команд против реальных окружений; реальных данных в фикстурах нет; PHPUnit — только SQLite `:memory:`; проверка MySQL-движка — только на независимо проверенных disposable QA-окружениях или позднее на авторизованном staging; общая VPS-база сейчас **вне scope**. `composer update`, `npm update`, миграции/seed/import против реальных БД без отдельного утверждённого guarded plan — запрещены (§11).

**R. Точная процедура refresh Project Sources** — §8.1.

### 1.1 Ledger checkpoint-ов (строки ниже — ИСТОРИЧЕСКИЕ, кроме явно помеченных; live HEAD определяет Git)

| Параметр | Значение |
|---|---|
| Project | `C:\wamp\www\Avilona_turfirma` |
| Branch | `db-rebuild-stage3` |
| **Live HEAD** | Определяет Git (`git rev-parse HEAD`), не фиксируется в документах. *На 2026-11-20 (OWNER_CONSOLE, ручной read-only аудит владельца): local = tracking = live origin = `801746f11b5dee486a5084bc01d6b8c666b7dae6` — это **проверенная владельцем база до docs-коммита**, а не HEAD будущего documentation commit (его хэша ещё нет); worktree на момент аудита не чист: три намеренные неподтверждённые в коммит docs-правки + untracked `.claude/settings.json`.* На начало ROADMAP-SYNC-03 (2026-11-15) он был `0d34526e053dd78e9dae89ceb0753a7925c3dc07` (NOV-PUBLIC-03B-L3) — после docs-коммита это ИСТОРИЧЕСКОЕ значение. Предыдущие якоря: `b7adafda06c6f3edfd45789c4aa4f20b48b36776` (L1, зависимости); `72ae200d` (04B). Строка ниже про `4b7abff2` (AO-FIX-06) — **исторический** тестовый checkpoint. Статус и порядок работ — только в `docs/roadmap.md` |
| **Последний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / подготовка реестра публикаций и доверенного времени, 2027-01-02)** | `c84e66d5b11311e2a6a89d898e569471815df3fd` (`feat: prepare legal publication ledger and trusted time checks`; parent `b43f302b18fefaef14388627b706aac5fad488b8`; 9 файлов: 7 новых, 2 изменены, +5845/−3) — приложение **ACCEPTED AND PUSHED** (`OWNER_CONSOLE`), FIX-02 и проверка точного коммита независимо приняты (`REVIEWER_REPORTED`). Только офлайн-проверка копий (`ledger`, `time`, `time-start`) и runbook: реального реестра, хранения, pin и наблюдений времени **нет**; в сборщик и runtime не подключено; T01 и T05 операционно открыты; T10 операционно не завершён; Gates 3–5 не реализованы; Gates 6–10 открыты и **не авторизованы**; S1 и S1-B открыты; `legal_archive=NOT_ACTIVE`; production NOT DEPLOYED / NO-GO. Новый трёхверсионный baseline **не** устанавливается. Документационное закрытие — кандидат: независимая проверка, docs-commit и push ещё впереди. [Ledger/time preparation closure](NOV-PUBLIC-LEGAL-01-s1b-ledger-time-prep-closure-2027-01-02.md) |
| **NOV-PUBLIC-LEGAL-01 S1-B — оставшийся объём, проектные решения (2026-12-31, только документация; кандидат, не проверен и не закоммичен)** | Gates 1–5 — **DESIGN ACCEPTED / OWNER_APPROVED**, **не реализованы и не закрыты**; Gates 6–10 открыты и **не авторизованы**. Application checkpoint и тестовый baseline не меняются; код не менялся, тесты не запускались. *Обновление 2027-01-02:* этот документ с тех пор закоммичен и отправлен (`b43f302b`); Gates 1–2 получили подготовительную реализацию (строка выше). Документационное закрытие компоновки сборщика из строки ниже с тех пор закоммичено (`fab91758`; local = tracking). [Канонический проектный документ](NOV-PUBLIC-LEGAL-01-s1b-remaining-scope-design-2026-12-31.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / компоновка сборщика, 2026-12-30) — ИСТОРИЧЕСКИЙ (сведения о документации и следующем gate — на момент закрытия компоновки; документационное закрытие затем отправлено в `fab91758`) | `235e14076b50558d74f5049e2d8eec9331ae131d` (`feat: compose legal validation in public release builder`; parent `e550d680dc598693c00c2da61808778bf4ad76e5` — `chore: declare inactive legal archive state`; два коммита поверх `15669118`, 6 файлов, +1027/−50) — приложение **CLOSED AND PUSHED** (`OWNER_CONSOLE`), независимо принято (`REVIEWER_REPORTED`), с процедурным отклонением и ограничениями. Сборщик требует явное состояние `legal_archive` в manifest выбранной ревизии; legal-проверка выполняется **только при `ACTIVE`** и проверена на синтетических репозиториях; в репозитории — `NOT_ACTIVE`, реального архива и реестра нет; runtime wiring отсутствует; репетиция **не авторизована**; юридического утверждения нет. Документационное закрытие — кандидат: независимая проверка, docs-commit и push ещё впереди. S1 и S1-B открыты; B1c, B2-P, S2–S9 **не авторизованы**; B2-A **предложен, не авторизован**; production NOT DEPLOYED / NO-GO. [Builder composition closure](NOV-PUBLIC-LEGAL-01-s1b-builder-composition-closure-2026-12-30.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / S1B-PKG-PREP-01, 2026-12-29) — ИСТОРИЧЕСКИЙ (сведения о документации, подключении к сборщику и следующем gate — на момент закрытия S1B-PKG-PREP-01; документационное закрытие затем отправлено в `15669118`) | `3ed4ca2a4f84e83f222fa04e0a92be6341cde915` (`feat: prepare offline legal package validation stage`; parent `5252d13b724542a36bb23e9e8c982bff318901da`; 2 новых файла, +852/−0) — приложение **CLOSED AND PUSHED** (`OWNER_CONSOLE`), независимо принято с ограничениями (`REVIEWER_REPORTED`). Только офлайн-стадия проверки legal-части пакета: **не подключена** к сборщику и приложению; сборщик и manifest не менялись; реального архива и реестра нет; `legal_archive=NOT_ACTIVE`; репетиция **не авторизована**; юридического утверждения нет. Документационное закрытие — кандидат: независимая проверка, docs-commit и push ещё впереди. S1 и S1-B открыты; интеграция в сборщик, runtime wiring, синтетическая репетиция, юридическое утверждение и реальная активация — отдельные **неавторизованные** gates; B1c, B2-P, S2–S9 **не авторизованы**; B2-A **предложен, не авторизован**; production NOT DEPLOYED / NO-GO. [S1B-PKG-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-pkg-prep-01-closure-2026-12-29.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / S1B-RT-PREP-01, 2026-12-27) — ИСТОРИЧЕСКИЙ (сведения о документации и следующем gate — на момент закрытия S1B-RT-PREP-01; документационное закрытие затем отправлено в `5252d13b`) | `58109b43b921fcf8070d7150ba243d42af08b25c` (`feat: prepare verified legal consent page response`; parent `d2cb8e2b6ca765660205d898f30aec1f95c30d96`; 5 файлов: 4 новых, 1 изменён, +1147/−1) — приложение **CLOSED AND PUSHED** (`OWNER_CONSOLE`), независимо принято с ограничениями (`REVIEWER_REPORTED`). Только подготовка HTTP-ответа страницы согласия: **не подключена** к приложению; реального архива и реестра нет; `legal_archive=NOT_ACTIVE`; юридического утверждения нет. S1B-PLAN-01 и Evidence C (S1B-EC-01) независимо приняты. Документационное закрытие — кандидат: независимая проверка, docs-commit и push ещё впереди. S1 и S1-B открыты; далее (предложение, **не авторизовано**) — отдельная проверка планирования и разрешения оставшегося объёма синтетической проверки пакета / компоновки сборщика и предпосылок репетиции; B1c, B2-P, S2–S9 **не авторизованы**; B2-A **предложен, не авторизован**; production NOT DEPLOYED / NO-GO. [S1B-RT-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-rt-prep-01-closure-2026-12-27.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / B1b-R, 2026-12-27) — ИСТОРИЧЕСКИЙ (сведения о документации, Evidence C и следующем gate — на момент закрытия B1b-R; документационное закрытие затем отправлено в `d2cb8e2b`) | `fc6c52f5f837ccd9ccae74bf9ee418a12dee276e` (`feat: add verified current legal consent loader`; parent `2be06f618b16fb49bfff168c107ed0a7cbdc31e4`; 2 новых файла, +1755/−0) — приложение **CLOSED AND PUSHED** (`OWNER_CONSOLE`), независимо принято с ограничениями (`REVIEWER_REPORTED`). Только загрузчик текущего текста согласия: **не подключён** к приложению; реального архива и реестра нет; `legal_archive=NOT_ACTIVE`; юридического утверждения нет. Документационное закрытие — кандидат: независимая проверка, docs-commit и push ещё впереди. S1 и S1-B открыты; далее — после закрытия документации и проверенного refresh Project Sources отдельная проверка планирования и разрешения оставшегося объёма S1-B (его состав здесь не определяется и не авторизуется); Evidence C **PENDING / не авторизовано**; B1c, B2-P **не авторизованы**; B2-A **предложен, не авторизован**; S2–S9 по отдельности **не авторизованы**; production NOT DEPLOYED / NO-GO. [B1b-R closure](NOV-PUBLIC-LEGAL-01-b1br-closure-2026-12-27.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / B1b-V, 2026-12-21) — ИСТОРИЧЕСКИЙ (сведения о документации и следующем gate — на момент закрытия B1b-V; документационное закрытие затем отправлено в `2be06f61`) | `582fff6b0c85c8f70886d88ac512ae1f250252d2` (`feat: add offline legal candidate verification`; parent `b11c095331d104b2fa7d60974f104147f53c7d07`; 5 файлов: 4 новых, 1 изменён, +1759/−0) — приложение **CLOSED AND PUSHED** (`OWNER_CONSOLE`), независимая техническая приёмка до и после коммита PASS с ограничениями (`REVIEWER_REPORTED`). Только офлайн-проверка кандидата: в сборщик и runtime не подключена; `legal_archive=NOT_ACTIVE`; юридического утверждения нет. Документационное закрытие — кандидат: независимая проверка, docs-commit и push ещё впереди. S1 и S1-B открыты; далее только планирование и проверка разрешения B1b-R (реализация **не авторизована**); Evidence C, B1c, B2-P **не авторизованы**; B2-A **предложен, не авторизован**; S2–S9 по отдельности **не авторизованы**; production NOT DEPLOYED / NO-GO. [B1b-V closure](NOV-PUBLIC-LEGAL-01-b1bv-closure-2026-12-21.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-B / B1a, 2026-12-19) — ИСТОРИЧЕСКИЙ (сведения о следующем gate — на момент закрытия B1a) | `b27157ac9cf479083aa18ff0545d9e6b6575d264` (`feat: add prepared legal registry preflight`; parent `b20df9f3687f339db232c17b0206622b91f6e603`; 6 изменённых файлов, +999/−34) — **CLOSED AND PUSHED** (`OWNER_CONSOLE`), принят независимой проверкой вместе с зафиксированными отклонениями и ограничениями. `legal_archive=NOT_ACTIVE`; юридического утверждения нет; S1 открыт; следующий отдельный gate — B1b (не начат); B2-P, B2-A, S2–S9 **не авторизованы**; production NOT DEPLOYED / NO-GO. [B1a closure](NOV-PUBLIC-LEGAL-01-b1a-closure-2026-12-19.md) |
| **ORG-RKN-01 — организационный checkpoint (2026-12-20, только документация)** | По сведениям владельца уведомление в РКН отправлено; доставка, принятие и обновление реестра **не проверены**. Просмотрен скан подписанного приказа № 03 от 2026-12-17 о назначении генерального директора ответственным (`CHAT_REVIEWED_SIGNED_ORDER_SCAN`); фактическая дата подписания и подлинность подписи **не проверены**, обратная сила не заявляется; скан в Git не хранится. ORG-RKN-01, RKN-02, R-LG3, DR-17 **OPEN**. [Запись](ORG-RKN-01-progress-checkpoint-2026-12-20.md) |
| **ORG-RKN-01 — организационный checkpoint (2026-12-08, только документация)** | По сведениям владельца (независимо не проверено): уведомление об изменениях передано в электронном виде, печатная форма подготовлена; подписание, отправка, доставка и принятие в реестр **не подтверждены**; приказ о назначении — **проект**, назначение **не подтверждено**. ORG-RKN-01 **OPEN / IN PROGRESS**; RKN-02, R-LG3, DR-17 открыты. Application checkpoint, тесты и gates без изменений; идентификатор и ключ уведомления в Git не записываются. [Запись](ORG-RKN-01-progress-checkpoint-2026-12-08.md) |
| Прежний application checkpoint (NOV-PUBLIC-LEGAL-01 S1-A, 2026-11-25) — ИСТОРИЧЕСКИЙ | `7706517ddc663e0b8b6787e42a281445514a0ec0` (`feat: establish legal archive registry foundation (S1-A)`; parent `b71755b55ca4f04e3b9a0afc26a58249dd643a3b`; 10 файлов: 9 новых, 1 изменён) — pushed, техническая приёмка PASS (`OWNER_CONSOLE`). `legal_archive=NOT_ACTIVE`; юридического утверждения нет; S1 открыт; S1-B **не авторизован**; production NOT DEPLOYED / NO-GO. Полная запись — [S1-A closure](NOV-PUBLIC-LEGAL-01-s1a-closure-2026-11-25.md) (на момент подготовки записи она ещё не была принята независимой проверкой, закоммичена и отправлена; live docs HEAD определяет Git). Порядок: независимая проверка → guarded docs-commit и push → проверенный refresh пяти файлов Project Sources → подтверждение владельцем promotion → новый чат ChatGPT → проверка готовности и утверждения юридических документов для S1-B → отдельное разрешение на реализацию S1-B. Активные Sources остаются `b89dd39a` до фактического promotion |
| Отдельный test-only checkpoint (QA-FLAKY-01, 2026-11-25) | `b71755b55ca4f04e3b9a0afc26a58249dd643a3b` (`test: make cabinet chat header assertion deterministic`; 1 файл, +7/−1) — pushed; apostrophe-flake в `CabinetChatContinuityTest` исправлен |
| Прежний application checkpoint (NOV-PUBLIC-OFFICE-01, 2026-11-22) — ИСТОРИЧЕСКИЙ | `59d9c2299f6428c1bd2c16ff59c79df93570ec71` (`fix: unify public office operating information`; parent `2bd32df6bf4f4f3d54c407fad60edeb8e87b181b`; 6 файлов, +97/−34) — pushed. Утверждённая формулировка: «Работаем преимущественно онлайн. Посещение офиса — по предварительной договорённости.»; scoped Browser QA (статический preview) PASS — без CAPTCHA-изображений, реальной отправки форм, SMTP, внешней карты и live-приёмки. R-P1 закрыт для локальной разработки. Следующий локальный workstream: решения по юридическим документам и утверждённые ревизии (R-L1 / N-4 / G7). Инфраструктурная пауза и public-production NO-GO без изменений. Project Sources для этого checkpoint **не** регенерировались (старый набор ему не соответствует); хэш будущего docs-only коммита закрытия здесь не фиксируется — live HEAD определяет Git |
| **NOV-PUBLIC-LEGAL-01 S0 — ✅ CLOSED AND PUSHED, documentation checkpoint `593d9c71f1d30835f2ac1a6ba5e8f64650548219`** (`docs: establish NOV-PUBLIC-LEGAL-01 S0 legal decisions and evidence foundation`, parent `67e425b5`; owner-console 2026-11-25: local = tracking = origin, 6 файлов, +360/−1, push без force). Дальнейшая сверка — [closure and transition 2026-11-25](NOV-PUBLIC-LEGAL-01-s0-closure-and-transition-2026-11-25.md) (**сама ещё не проверена/не закоммичена**). *Историческое описание исходной задачи S0 (2026-11-24, только документация, не закоммичено задачей S0):* | Четыре реестра: [decision register DR-01…DR-18](NOV-PUBLIC-LEGAL-01-s0-decision-register-2026-11-24.md), [retention-rule register](NOV-PUBLIC-LEGAL-01-s0-retention-rule-register-2026-11-24.md), [RKN registry discrepancy register](NOV-PUBLIC-LEGAL-01-s0-rkn-registry-discrepancy-register-2026-11-24.md), [legal-evidence prerequisites](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md); риски R-LG1…R-LG5 и пометки в `roadmap.md` §A10.L/N/O и §A8 (U-10). Базовая линия: HEAD `67e425b5b86824631e16b1839caa0d48b924e168` (прочитан из `.git`; owner-console: local = tracking = live origin, staging пуст; посторонний untracked `public/documents/documents.zip` обнаружен, S0 его не трогал — владелец решает отдельно), 2656 тестов / 20707 assertions на PHP 8.3.36 / 8.4.13 / 8.5.12 (owner-run, ранее зафиксировано в `roadmap.md` §A10.F); результаты 2646 остаются историческими; **S0 тестов не запускал**. S1 и последующие slices **не авторизованы**; Project Sources не обновлялись; production NOT DEPLOYED / NO-GO без изменений |
| **NOV-PUBLIC-LEGAL-01 S1 — уточнение объёма (2026-11-25, только документация; база `b89dd39a`, ещё не закоммичено и не отправлено).** Решения владельца: пять прежних PDF сохраняются в частном архиве вне Git и не копируются в архив приложения; история Git сохраняется; текущие публичные PDF не меняются (и остаются в исходниках и релизных пакетах) до отдельно разрешённой замены; история версий приложения начинается с новых утверждённых редакций; метаданные очищаются и проверяются до утверждения новых файлов. | Доказательства и предлагаемое разделение S1-A / S1-B — [prerequisites §8](NOV-PUBLIC-LEGAL-01-s0-legal-evidence-prerequisites-2026-11-24.md). Разделение — рекомендация рецензента, не решение владельца. **S1-A и S1-B не авторизованы**; тесты не запускались; юридического утверждения нет; production NOT DEPLOYED / NO-GO. *Обновление 2026-11-25 (предыдущий текст ячеек — историческое состояние):* эта запись отправлена в `1b6c5771`; S1-A затем реализован, принят и отправлен (`7706517d`); S1-B по-прежнему не авторизован — [S1-A closure](NOV-PUBLIC-LEGAL-01-s1a-closure-2026-11-25.md) |
| Предыдущие checkpoints | docs `cb6e440a` (`docs: establish E5.5 agency operations architecture`, E5.5-A0); docs `c68b6814` (`docs: close E5 and prepare final audit`); application HEAD закрытия E5 `c56e330685ffa8953b22c803d6dce5334c69e81b` (`fix: complete final tour search polish (E5-A4)`) — все НЕ текущий HEAD |
| Documentation/source checkpoint после закрытия E4 / входа в E5 (предыдущий docs-only commit; база **ИСТОРИЧЕСКОГО** набора Project Sources от 2026-09-23) | `a1d72a4034b1d76b35e0033f4c1e2a69121ee06b` (`docs: close E4 and prepare E5`) — предшествует ВСЕЙ реализации E5, НЕ текущий HEAD, НЕ авторитетен над текущим репозиторием |
| Application HEAD на момент закрытия E4 | `55a9fcaf6371ef0c749bb668c9b27783d1df358c` (`fix: close final E4 application polish`) — НЕ текущий HEAD |
| Documentation/source checkpoint после E3-A6 / входа в E4 (историческое) | `c89e923f966f5aaa8bb972e2d6944018f8dce4a8` (`docs: close E3-A6 and advance to E4`) — предшествует E4-A…E4-E1, НЕ текущий HEAD |
| Application HEAD на момент закрытия E3-A6 | `ed550df8989b44e7305bdce6b6f5f063b82a2616` (`fix: polish cross-role chat switching (E3-A6-B)`) — НЕ текущий HEAD |
| Documentation/source checkpoint после E3-A5 (историческое) | `20cde21dda2c38682c796214fbb2401e3f1f7804` (`docs: close E3-A5 and refresh roadmap`) — предшествует E3-A6-A/B, НЕ текущий HEAD |
| Application HEAD на момент закрытия E3-A5 | `9fee7dfb990c7a6c18fc9dcf9205e3db3dca24e6` (`feat: modernize admin cabinet (E3-A5)`) — НЕ текущий HEAD |
| Documentation/source checkpoint после закрытия E2 (историческое) | `886bde9813a088d56d7db1e6b963f6f1d05ab4b2` (`docs: close E2 public redesign`) — НЕ текущий HEAD |
| Documentation/source checkpoint после E2-A5 (историческое) | `eb88f0fc02b2bea37f4817c7cfc3ace0ef002caa` (`docs: checkpoint E2 through E2-A5`) — предшествует E2-A6/E2-A7/E3, НЕ текущий HEAD |
| Application HEAD на момент закрытия E2 (E2-A7) | `35f91b9e270cf68654877d42fc8b0d0d59d12458` (`feat: finalize public visual system palette (E2-A7)`) — НЕ текущий HEAD |
| Историческое E1 closure application commit | `08d0626311234faa06dedf2828cb878805241990` (`fix: close final public audit gaps`) — НЕ текущий HEAD |
| Предыдущий функциональный checkpoint (Stage 13) | `dba20e2c6e2e66b6f69f33710b2626b3fe181e31` (`fix: remove obsolete guest booking flow`) |
| Активный внешний documentation/source (Project Sources) checkpoint | **Определяется именем файлов активного набора** (`Avilona_*_<date>_<sha8>.*` в `C:\Avilona_private\ChatGPT_sources`); набор актуален только если `<sha8>` = `git rev-parse --short=8 HEAD` на clean pushed docs HEAD (см. §8.1). Наборы 2026-09-23 (`a1d72a40`) и 2026-10-01 (`c68b6814`) — **ИСТОРИЧЕСКИЕ / STALE**. *2026-12-27 (`OWNER_CONSOLE`):* подтверждённый владельцем активный набор — checkpoint `2be06f618b16fb49bfff168c107ed0a7cbdc31e4` (promotion и загрузка 2026-12-22); он старше application checkpoint `fc6c52f5`. *Обновление 2026-12-27 (`OWNER_CONSOLE`, заменяет предыдущее предложение о наборе `2be06f61`):* активный набор, продвинутый владельцем 2026-12-27, — checkpoint `d2cb8e2b`; application checkpoint `58109b43` новее этого снимка. *Обновление 2026-12-29 (`OWNER_CONSOLE`, заменяет предыдущие сведения об активном наборе):* подтверждённый владельцем активный набор — checkpoint `5252d13b724542a36bb23e9e8c982bff318901da` (promotion и загрузка 2026-12-28); он намеренно старше application checkpoint `3ed4ca2a`. *Обновление 2026-12-30 (`OWNER_CONSOLE`, заменяет предыдущие сведения об активном наборе):* подтверждённый владельцем активный набор — checkpoint `15669118879e1f0baee8ee4f51f64307743aff50` (promotion и загрузка 2026-12-29); он старше application checkpoint `235e1407`. *Обновление 2027-01-02 (заменяет предыдущие сведения об активном наборе):* по подтверждению владельца (`OWNER_CONSOLE`) независимая проверка, guarded promotion и фактическая загрузка пятифайлового набора выполнены 2027-01-01; активный загруженный набор — checkpoint `b43f302b18fefaef14388627b706aac5fad488b8`. Независимый рецензент сверил четыре файла набора с активной CSV-описью (`REVIEWER_REPORTED`); Claude Code этого локально не проверял. Наборы `fab91758` и `15669118` — **исторические**. Активный снимок старше application checkpoint `c84e66d5`; документационная задача refresh, promotion и загрузку не выполняла |
| Full PHPUnit baseline | *2027-01-02 (`c84e66d5`): принятый трёхверсионный baseline **не меняется**. Для подготовки реестра и времени полный набор выполнен только на PHP 8.5.12 до коммита (2958 / 29779, 2 skipped), на точном коммите — только `PublicReleasePackagingTest` (5 / 110, PHP 8.5.12) ([closure](NOV-PUBLIC-LEGAL-01-s1b-ledger-time-prep-closure-2027-01-02.md) §6).* **Действующий принятый (2026-12-30, LEGAL S1-B / компоновка сборщика, `235e1407`):** **2889 tests / 28774 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12 (PHPUnit 11.5.56) на точном коммите, 0 failures/errors, 2 skipped (тест symbolic links и archive-exposure), 1 XML-schema deprecation ([builder composition closure](NOV-PUBLIC-LEGAL-01-s1b-builder-composition-closure-2026-12-30.md) §5). *Прежний — ИСТОРИЧЕСКИЙ (2026-12-29, LEGAL S1-B / S1B-PKG-PREP-01, `3ed4ca2a`):* **2877 tests / 27097 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12 на точном коммите, 0 failures/errors, 2 skipped (тест symbolic links и archive-exposure), 1 XML-schema deprecation ([S1B-PKG-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-pkg-prep-01-closure-2026-12-29.md) §5). *Прежний — ИСТОРИЧЕСКИЙ (2026-12-27, LEGAL S1-B / S1B-RT-PREP-01, `58109b43`):* **2872 tests / 26750 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12, до и после коммита, 0 failures/errors, 2 skipped (тест symbolic links и archive-exposure), 1 XML-schema deprecation ([S1B-RT-PREP-01 closure](NOV-PUBLIC-LEGAL-01-s1b-rt-prep-01-closure-2026-12-27.md) §7). *Прежний — ИСТОРИЧЕСКИЙ (2026-12-27, LEGAL S1-B / B1b-R, `fc6c52f5`):* **2831 tests / 24813 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12, до и после коммита, 0 failures/errors, 2 skipped (тест symbolic links и archive-exposure), 1 XML-schema deprecation ([B1b-R closure](NOV-PUBLIC-LEGAL-01-b1br-closure-2026-12-27.md) §6–§9). *Прежний — ИСТОРИЧЕСКИЙ (2026-12-21, LEGAL S1-B / B1b-V, `582fff6b`):* **2792 tests / 22892 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12, до и после коммита, 0 failures/errors, 1 skipped (archive-exposure), 1 XML-schema deprecation ([B1b-V closure](NOV-PUBLIC-LEGAL-01-b1bv-closure-2026-12-21.md) §6–§9). *Прежний — ИСТОРИЧЕСКИЙ (2026-12-19, LEGAL S1-B / B1a, `b27157ac`):* **2757 tests / 22013 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12, до и после коммита, 0 failures/errors, 1 skipped (archive-exposure), 1 XML-schema deprecation ([B1a closure](NOV-PUBLIC-LEGAL-01-b1a-closure-2026-12-19.md) §6–§9). *Прежний — ИСТОРИЧЕСКИЙ (2026-11-25, owner-run, LEGAL S1-A, `7706517d`):* focused 80 tests / 995 assertions (из них 75 / 885 новых); полный набор на PHP 8.3.36 / 8.4.13 / 8.5.12 — **2731 tests / 21592 assertions** на каждой, до **и после** коммита, 0 failures/errors, 1 skipped (archive-exposure, **не** выполнен), 1 XML-schema deprecation; SQLite `:memory:`; проверка пакета для этого checkpoint — PASS ([S1-A closure](NOV-PUBLIC-LEGAL-01-s1a-closure-2026-11-25.md) §6–§10). *Прежний baseline — ИСТОРИЧЕСКИЙ (2026-11-22, owner-run, NOV-PUBLIC-OFFICE-01, application commit `59d9c229`):* focused PHP 8.5.12 — 89 tests / 1862 assertions; полный набор на PHP 8.3.36 / 8.4.13 / 8.5.12 — **2656 tests / 20707 assertions** на каждой, 0 failures, 0 errors, 1 skipped (archive-exposure, **не** выполнен), 1 XML-schema deprecation; SQLite `:memory:`; Faker-flake не наблюдался, но не доказано, что исправлен. Прогон выполнен до коммита; затем проверено, что файлы идентичны закоммиченным blob'ам; после commit/push PHPUnit не перезапускался; свежая проверка release-пакета для `59d9c229` **не выполнена**. *Историческое (2026-11-15; в docs-slice не перезапускались):* L1 `b7adafda` — **2646 tests / 20559 assertions** на PHP 8.3.36 / 8.4.13 / 8.5.12 (1 skipped, 1 PHPUnit deprecation, известный Faker-apostrophe flake); 04B `72ae200d` — 2646 / 20567 (другая среда; **не смешивать**); L3 `0d34526e` полный набор **не запускался** (только 13 tests / 291 assertions по пакетированию). Подробности — `roadmap.md` §A2/§A10.F. *Исторические значения ниже:* AO-FIX-06 `4b7abff2` — **1478 / 11644** (0 failures, 0 errors; сообщён, не перезапускался в docs-slice). Ранее: AO-FIX-01 — 1403 / 9799 (SQLite `:memory:`). Предыдущий финальный E5 baseline **1393 tests / 9759 assertions** (checkpoint `c56e3306`; SQLite `:memory:`; 1 PHPUnit deprecation — XML-конфигурация `phpunit.xml` валидируется против deprecated schema, подтверждено выводом PHPUnit `--display-phpunit-deprecations`). Исторически: на закрытии E5-A3 — 1383 / 9682; на закрытии E4 — 1286 / 8628; на входе в E4 — 1242 / 8056; на закрытии E3-A5 — 1233 / 8023; после закрытия E2 — 1051 / 7180; E1-closure: 1001 / 7013 |
| PHP | **Актуально:** CLI `PATH` = PHP **8.4.13** (также доступен WAMP 8.5.12); поддерживаются 8.3–8.5 (`php ^8.3`); `php8.3.32` — **уязвимая** сборка, не использовать как runtime. *Историческая запись (до NOV-PUBLIC-01/L1):* `C:\wamp\bin\php\php8.3.32\php.exe` |
| PHPUnit DB | SQLite `:memory:` only |
| Laravel | **12.72.0** (`composer.lock`, после L1 `b7adafda`); *было:* 12.65.0 |
| PHPUnit | 11.5.56 |
| Stage 0–13 | ✅ CLOSED |
| E1 Comprehensive Audit | ✅ **TECHNICALLY CLOSED** (см. §5A) |
| E2 — Public UX / UI / Design Redesign | ✅ **COMPLETE / CLOSED на уровне приложения** (E2-A1…E2-A7; см. §9B) |
| E3 — Cabinet UX/UI/Design Modernization | ✅ **CLOSED на уровне приложения** — E3-A1…E3-A5 (Foundation, Tourist, Shared Booking, Manager, Admin) + **E3-A6 point-polish (A + B) ✅ CLOSED**; E3-A6-C не требуется (см. §9C) |
| S13-R2 (Manager review cache parity relevance check) | ✅ **CLOSED** — нет живого public review cache layer, parity не требуется (см. §5.7) |
| **E4 — Post-redesign stabilization / resilience QA** | ✅ **CLOSED** (E4-A…E4-E1; см. §9.4). Закрыт ранее, документационный checkpoint `a1d72a40`. |
| **E5 — Final Tour Search / Aggregation Product Block** | ✅ **CLOSED на уровне приложения** — E5-A1 … E5-A4 закрыты и запушены (см. §10). **Приложение закрыто, но production НЕ развёрнут:** production-деплоя не было, проект **не production-ready** до закрытия E6. |
| **Следующий шаг** | **См. `docs/roadmap.md` §A9 (канонический источник).** Ничего не дублируется здесь. |
| **E5.5 — Agency Operations Automation (AOA)** | 🟢 **ACTIVE.** AOA-01, AOA-02, AOA-03, AOA-04 — ✅ CLOSED (AOA-03/04 как development stage); **AOA-05 — 🟡 ACTIVE** (I1, I3, I4 завершены; I2 — planning-only); AOA-06…AOA-18 не начаты; E5 остаётся CLOSED. Актуальная таблица — `docs/roadmap.md` §A1/§A6/§A10.C; техническая архитектура — `docs/E5.5-agency-operations-automation-architecture-2026-10-19.md`. *Историческая формулировка этой строки («закрыты только E5.5-A0 и AO-FIX-01») устарела.* |
| E6 | ⬜ PENDING — final production / operations stage; **production НЕ развёрнут**, чеклист — §12; инфраструктурное состояние — §13 |

**ПРИЛОЖЕНИЕ ЗАКРЫТО (E5) — НО PRODUCTION НЕ РАЗВЁРНУТ.** E5 закрыт на уровне
приложения; production-деплоя не было, E5-миграции (как минимум
`2026_10_01…` и `2026_10_02…`) не применены к canonical MySQL,
production-секреты/webhook Tourvisor не настроены. Закрытие E5 **не**
означает production-readiness — это задача E6 (§12).

Единственная PHPUnit deprecation (1 штука) — предупреждение PHPUnit test runner:
«Your XML configuration validates against a deprecated schema» (`phpunit.xml`;
вывод подтверждён запуском `--display-phpunit-deprecations`). Это не
функциональный/кодовый сбой.

*(Историческая запись ниже относится к периоду E5 / AO-FIX; актуальные baseline-ы — в таблице выше и в `roadmap.md` §A2.)* Последний проверенный на тот момент baseline 1478 / 11644 (`4b7abff2`, AO-FIX-06); 1403 / 9799 — результат AO-FIX-01 (`6cbdbcda`).
Предыдущий baseline 1393 / 9759 — финальный верифицированный E5 baseline, получен
повторным полным прогоном в E5 docs-slice на checkpoint `c56e3306`
(`C:\wamp\bin\php\php8.3.32\php.exe -d xdebug.mode=off -d memory_limit=2048M
vendor/bin/phpunit`, SQLite `:memory:`): **1393 tests / 9759 assertions, 0
failures, 0 errors**. Дефолтный 128M CLI `memory_limit` для `php artisan test`
на полном наборе недостаточен — это ограничение локального runner'а, не дефект
приложения. PHPUnit против canonical MySQL остаётся запрещён; canonical MySQL
`turfirma_rebuild_v4` тестами/этим slice не затрагивалась.

Application checkpoint = `6cbdbcdab1df4b7d7605ed22cc469c53128163a3`. Этот файл,
`docs/roadmap.md` и корневой `README.md` фиксируются отдельным docs-only commit
**поверх** этого application HEAD. Documentation checkpoint HEAD после того commit
будет новее application commit и определяется Git — он **не** известен заранее
и не зашивается в этот файл.

Project Sources: наборы от 2026-09-23 (`a1d72a40`) и 2026-10-01 (`c68b6814`)
**ИСТОРИЧЕСКИЕ** — они предшествуют AO/AOA/NOV-PUBLIC и **не** авторитетны над текущим репозиторием.
Авторитетны текущее дерево, `git log`, тесты, миграции и docs на pushed HEAD.
Свежий набор генерируется из нового чистого pushed docs HEAD — см. §8.1.

## 2. Источники истины

Приоритет:

1. current Git HEAD, source code и tests (текущее поведение);
2. **`docs/roadmap.md` — единственный канонический источник статуса этапов, порядка работ, решений владельца и production readiness**; затем `README.md` (краткая сводка) и этот файл (индекс/ledger);
3. independently verified test/browser/DB evidence;
4. внешний Project Sources set, созданный из clean pushed documentation HEAD;
5. исторические материалы под `docs/archive/` и старые Project Sources.

Исторический внешний source set (основан на `a1d72a40`, до E5; см. §8.1) после нового refresh сохраняется в archive, а не удаляется.

## 3. Workflow / guards

- Ответы пользователю — на русском.
- Claude Code нужен только для реального анализа/правки; prompts для Claude — на английском.
- Пользователь сам выполняет terminal/Git/test/browser QA.
- Один маленький semantic slice за раз.
- Перед кодом — exact allowed paths.
- Перед commit/push — exact changed/staged/committed paths.
- После успешного focused/full verification и final diff review отдельного разрешения на commit/push не требуется, если scope уже утверждён и нет опасного нового действия.
- Любой новый крупный independent slice / review — новый Claude chat; tiny correction текущего slice может продолжать текущий чат.
- Экономить Claude credits: не использовать дорогие модели без необходимости.

### PHPUnit guard

**Актуально (с NOV-PUBLIC-01 / L1, 2026-11-15):** PHPUnit — только SQLite `:memory:`, последовательно (не параллельно), Xdebug off, `memory_limit` ≥ 2048M, на **PHP 8.4.13** (CLI по `PATH`), **8.5.12** (WampServer) и, для проверки целевого минимума, на изолированной checksum-проверенной сборке **8.3.36**; **уязвимый `php8.3.32` как runtime не использовать**.

```text
DB_CONNECTION=sqlite
DB_DATABASE=:memory:
```

*Историческая формулировка (до NOV-PUBLIC-01) требовала `C:\wamp\bin\php\php8.3.32\php.exe` — она устарела.* PHPUnit против canonical MySQL запрещён.

## 4. Stage 0–12

Stage 0–12 полностью завершены. Не возвращаться к recovery/Stage 5–12 без нового конкретного дефекта.

Ключевые ранее закрытые области:

- recovery canonical DB;
- booking lifecycle;
- protected chat/documents;
- role precedence `admin > assigned manager > owner-facing tourist`;
- local/public tour catalog filtering;
- public content/CMS/RSS;
- notifications;
- security/reliability/performance hardening;
- dependency modernization, Laravel 12 / Vite 7, repository hygiene.

## 5. Stage 13 — ✅ COMPLETE

Repository/local technical closure at functional HEAD `dba20e2c6e2e66b6f69f33710b2626b3fe181e31`. Это не заявление о production deployment или о завершении последующего финального аудита/redesign (см. §9, §10).

### 5.1 Ранние production-readiness slices

До review work завершены и pushed:

- generated Vite output untracking;
- public browser runtime fixes;
- mobile/tablet responsive corrections;
- cleanup development-facing public notices;
- cookie consent + analytics gating;
- public company details alignment;
- separate personal-data consent на «Главной» и «Контактах».

### 5.2 Reviews — завершённая текущая цепочка

Ниже перечислены функционально завершённые review slices после старого source checkpoint `aca92d5c`.

| Slice | Commit / prefix | Состояние |
|---|---|---|
| Public review submission/UGC hardening | `709e699…`, `385b6b23…` | ✅ pushed |
| Cookie UX follow-up | `5369b398…` | ✅ pushed |
| C1 review consent evidence foundation | `ccb4b841…` | ✅ pushed; local migration applied |
| C2 review legal pages | `63a9bc6e…` | ✅ pushed |
| C3 form + evidence integration | `8f2f51c…` | ✅ pushed |
| C3 validation UX | `0d8d051c…` | ✅ pushed |
| C4A moderation state foundation | `2a48951c639eac77c3dedf3e43009c7ccca54ef6` | ✅ pushed; local migration applied |
| C4B1 server-side moderation enforcement | `ebbc60e46b27f2aa9e0faab0efbe5c15e465cbc7` | ✅ pushed |
| C4B2 Admin/Manager moderation UI | `149bce99d9928022d10747e8d686c1880388d1f8` | ✅ pushed + browser QA |
| C4C public moderator-edit disclosure | `15bd01a29cdb17c8bda3e3812027343971d6bd80` | ✅ pushed + browser QA |

#### Финальный review contract, уже реализованный

- Reviews публичны только после moderation.
- Auto-publish отсутствует.
- Public identity — `Reviews.name`; anonymous review не используется.
- Public scope — только `name + content`.
- `consent_full_name` и `consent_email` — evidence/private only.
- Три required confirmations:
  1. User Agreement;
  2. review-specific personal data processing consent;
  3. review publication/distribution consent.
- Review subject/title удалён из будущей public form и public output; legacy DB field пока сохранён.
- ReviewConsent хранится отдельно, one-per-review.
- Не собираются IP/user-agent/device/session evidence для review consent.
- Условия/запреты автора могут быть сохранены как `publication_conditions`.
- Если conditions непустые, публикация требует fresh explicit moderator confirmation.
- Content edit сбрасывает stale confirmation; same request edit + fresh confirmation может публиковать.
- Moderator не может менять public author name.
- Реальный content edit ставит sticky `is_moderator_edited=true` и обновляет `moderator_edited_at`.
- `moderator_edited_at` публично не показывается.
- Public disclosure только при marker=true и ровно с текстом:
  `Текст отзыва отредактирован модератором без изменения общего смысла.`
- Admin/Manager UI parity подтверждён.
- Conditions escaped; private consent identity в moderation UI не показывается.
- Public review UGC escaping сохранён.

#### C4C evidence

- focused: 13 / 81;
- review/moderation regression: 113 / 709;
- full: **839 / 3718**;
- browser QA `/reviews`: edited marker visible only on edited C4B2 Admin QA; unedited Manager QA without marker;
- browser QA homepage: same isolation PASS;
- private evidence not visible;
- local/tracking/live origin after push: `15bd01a29cdb17c8bda3e3812027343971d6bd80`;
- working tree clean after push.

### 5.3 Публикационное согласие — отзыв (withdrawal)

Commits: `e2a7ce0637f146b77c1ce1fcbc13008c18a50fb2` (`feat: enforce withdrawn review publication`), `ac11dc3237272999dbb1a31d1371b384d5971e97` (`feat: add review consent withdrawal workflow`).

- `withdrawn_at` enforced на публичном пути: withdrawn review не публикуется, даже если stale `is_published=true`;
- Admin/Manager не могут публиковать/republish withdrawn review;
- explicit unpublish остаётся возможным;
- отдельный operator workflow фиксирует уже полученный/проверенный withdrawal request (не self-service);
- первый timestamp сохраняется при повторном действии;
- ReviewConsent не фабрикуется;
- `publication_conditions_satisfied_at` сохраняется;
- private consent identity показывается только на dedicated withdrawal confirmation экране;
- публичный self-service withdrawal не вводился.

### 5.4 Registration consent — S13-R3

Commits: `1cef8d2642b3785e3ab759d5eedbc1ddd65b9cf9` (`feat: add registration consent evidence`), `a3824554033f92c0ef8723c6ab1cdc2a5c6eaa0f` (`docs: extend user agreement for registration`).

Финальные два раздельных обязательных подтверждения при регистрации:

1. «Я принимаю условия Пользовательского соглашения.»
2. «Я даю согласие на обработку моих персональных данных в целях регистрации учётной записи и использования личного кабинета в соответствии с Согласием на обработку персональных данных.»

- отдельная страница registration personal-data consent;
- `UserRegistrationConsent` — one-to-one evidence;
- server-side timestamps и SHA256 document versions;
- один общий acceptance instant;
- client не может подделать evidence timestamps/versions;
- user + роль Tourist + consent evidence создаются атомарно (одна транзакция);
- `Registered` event / Auth login только после успешного commit транзакции;
- не собираются marketing/publication/IP/UA/device/session/geolocation evidence.

**R3A — User Agreement.** Пользовательское соглашение расширено §9 для регистрации/использования личного кабинета. Канонические артефакты (не изменялись в этой правке):

- `public/documents/Пользовательское соглашение.docx`, SHA256 `24322d36383b8ed61599b0f1f2f087a88d11ac1c6286da31bc6f2221d7084ba4`;
- `public/documents/User_Agreement.pdf`, SHA256 `a686c44c3a38529422734ba4ea54dcc10ecda3d57664db54a7d120bd21de87d9`.

### 5.5 Password visibility UX

Commit: `7818c54ee3315e34f26fc8c1e9796b9b6417e79c` (`feat: add password visibility toggles`).

- login password visibility toggle;
- независимые toggle для registration password и password-confirmation;
- accessible show/hide controls;
- default hidden state;
- browser QA пройдено успешно.

Это UX-улучшение внутри Stage 13, отдельным нумерованным этапом не считается.

### 5.6 S13-R4 — Authenticated-only booking cleanup (Stage 13)

Commit: `dba20e2c6e2e66b6f69f33710b2626b3fe181e31` (`fix: remove obsolete guest booking flow`).

- анонимное бронирование не поддерживается;
- удалён мёртвый anonymous `StoreController`;
- удалены недостижимые booking `@guest` form/layout остатки;
- удалено сломанное дублирующее `/tours` booking modal;
- `/tours` CTA использует канонический `bookings.create` с `tour_id`;
- переиспользуется существующее поведение prefill `tour_id`;
- граница unauthenticated create/store route покрыта тестами;
- Tourist ownership и Admin/Manager new-client flow сохранены;
- изменений booking schema/migrations не было.

### 5.7 S13-R2 — Manager review cache parity relevance check — ✅ CLOSED

Историческая обеспокоенность: у Admin и Manager когда-то было асимметричное
legacy-очищение кэша отзывов. Пункт намеренно нёс статус READ-ONLY FIRST и был
перенесён через E1/E2 в E3 (cabinet pass) как relevance check, а не как
подтверждённый дефект.

**Закрыт в рамках E3-A5** после повторной проверки текущей реализации:

- `AdminController::updateReview()` действительно содержит
  `Cache::forget('home_reviews')` и цикл `Cache::forget('reviews_page_'.$page)`
  (по 10 страниц) при сохранении отзыва — это и есть исторический источник
  асимметрии, `ManagerController::updateReview()` эквивалентного вызова не
  делает;
- однако ни один контроллер приложения нигде не выполняет
  `Cache::remember('home_reviews', ...)` или
  `Cache::remember('reviews_page_...', ...)` — эти ключи нигде не
  заполняются, а публичные Reviews/Home читают отзывы напрямую из БД без
  кэширования;
- следовательно вызовы `Cache::forget(...)` в Admin — это очистка
  никогда не существующих записей кэша (no-op), а не работающий live
  cache layer;
- публичные изменения отзывов (Admin или Manager) видны немедленно вне
  зависимости от того, какая роль сохранила отзыв;
- **вывод: живого дефекта нет, parity-реализация не требуется.** Это
  завершённый relevance check / устаревшая историческая обеспокоенность, а
  не открытый дефект.

Не вводить новый review-cache код исключительно ради симметрии. Не путать
это закрытие с решением "добавить кэш отзывов" — кэш отзывов сознательно не
существует на публичном пути на этом checkpoint; если он появится позже, эту
проверку нужно будет провести заново.

## 5A. E1 Comprehensive Audit — ✅ TECHNICALLY CLOSED

Authoritative E1 closure application commit:
`08d0626311234faa06dedf2828cb878805241990` (`fix: close final public audit gaps`).

Authoritative PHPUnit baseline на закрытии E1:

```text
PHP 8.3.32
PHPUnit 11.5.56
SQLite :memory:
full: 1001 tests / 7013 assertions
```

Единственная PHPUnit deprecation — pre-existing XML schema deprecation; это не
функциональный/кодовый сбой.

### 5A.1 Закрытые области E1

**E1-A1**
- канонический host для social image;
- дубли ID в публичной навигации;
- gating Google Maps за cookie consent.

**E1-A2**
- `tel:` href сотрудника;
- актуальная копия по оплате/возврату;
- публичные реквизиты компании в транзакционных письмах;
- disposition устаревшего публичного profile/dashboard вопроса.

**E1-A3**
- sitemap;
- robots.txt;
- regression-покрытие.

**E1-A4**
- page-specific динамический OG/Twitter title/description для detail-страниц.

**E1-A5 / RSS**
- санитизация HTML внешнего RSS News при ингесте;
- render-time санитизация для исторических News-строк;
- безопасная обработка URL-схем;
- RSS-related security regressions.

**E1-RPD (consolidated package)**
- News listing decode-then-raw XSS исправлен;
- публичные inner-cache TTL исправлены на задуманный один час;
- Destination nullable image robustness;
- Specials nullable images;
- Destination null-slug rendering.

**E1-FINAL**
- About page country links используют slug;
- Article rich HTML санитизируется на Admin/Manager write;
- Article detail пересанитизируется для исторических строк;
- Article listing excerpt — plain/escaped;
- article/special listing robustness;
- About cache TTL исправлен;
- убраны hardcoded SEO-заявления «55/12»;
- reload-captcha убран из response cache;
- Awards public regression coverage;
- заявление аудита про Cyrillic `Str::slug` ОПРОВЕРГНУТО runtime-проверкой:
  `«Путешествие по Азии» -> putesestvie-po-azii`; лишний slug fallback не добавлялся.

### 5A.2 Намеренно отложенные / pending пункты E1

Эти пункты **не «баг»** и не блокировали техническое закрытие E1. Последующие
агенты не должны «чинить» их случайно.

- **`PENDING_BUSINESS_DECISION_OPENING_HOURS`** — *историческая запись E1:* конфликт копий часов
  работы (home «будни 10:00–20:00» vs contacts «будни 11:00–20:00, по предварительной
  записи»). **РЕШЕНО владельцем 2026-11-22; NOV-PUBLIC-OFFICE-01 CLOSED AND PUSHED
  (`59d9c229`)** — см. §9A и `roadmap.md`.
- **OG type** — ✅ закрыто в E2-A5 (§9B): News detail и Article detail объявляют
  `og:type=article`; `layouts/main` использует `@yield('og_type', 'website')`.
- **Tour search** — существующий публичный tour-search widget остаётся
  ВРЕМЕННЫМ. В E2 он только визуально интегрируется в новые surfaces; механика/
  архитектура не финальны. Не переделывать/заменять до E5 (выделенная фаза
  финального решения по поиску туров).
  **[Историческая запись E1/E2; ✅ РЕШЕНО в E5 — временный поиск заменён модулем Tourvisor, см. §10.]**
- **News RSS scheduling** — не добавлять Laravel scheduling вслепую; внешний
  production cron может уже существовать. E2-A5 добавил только HTML autodiscovery
  на listing новостей; production scheduling НЕ верифицирован. Проверить реальный
  production-механизм в рамках E6 (operations/deployment).
- **Future-risk raw HTML** — `Best_offer` / `OurClient` / `Countries_image` /
  `Destination_image` raw-контент сейчас не имеет untrusted web write path. Не
  переоткрывать как текущие XSS-дефекты, пока не появится CMS/write path.

## 6. Local DB notes

Review schema/evidence work introduced migrations after the old Stage 12 migration count.

Known guarded local-dev state:

- C1 review consent schema was applied locally under its guarded plan;
- C4A moderation-state migration was applied locally under its guarded plan;
- pre-C4A backup:
  `C:\Avilona_private\DB_backups\Avilona_turfirma\20260818-002802_turfirma_rebuild_v4_pre_C4A_moderation_state.sql`;
- backup SHA256:
  `5bc2b008be72c02c775f8e380775be35b2786ecd928471057dacbcfdfbaa9ad8`.

Не переносить local migration assumptions на production. Перед production migration нужен отдельный guarded deploy/migration plan с independent inventory.

### 6.1 Полный Stage 13 migration inventory

Оригинальная таблица `reviews` / основа `is_published` предшествует Stage 13. Stage 13 добавил ровно четыре миграции:

- `2026_08_16_000000_create_review_consents_table.php`;
- `2026_08_17_000000_add_moderation_state_to_reviews_table.php`;
- `2026_08_17_000001_add_publication_conditions_satisfied_at_to_review_consents_table.php`;
- `2026_08_20_000000_create_user_registration_consents_table.php`.

Closure audit на canonical local MySQL (`127.0.0.1:3308`, `turfirma_rebuild_v4`): все четыре Stage 13 миграции = **Ran**, pending Stage 13 миграций = **0**. Это local/canonical-dev статус, не production DB migration статус.

## 7. Известные browser-QA fixtures / local QA data

В local dev DB намеренно могут оставаться review QA rows, включая:

- C3 Browser QA;
- C4B2 Admin QA;
- C4B2 Manager QA.

C4B2 Admin QA был реально изменён при C4C browser QA и поэтому имеет moderator-edited marker. Эти локальные QA rows не являются production data. Cleanup — отдельная local-only операция, если она понадобится.

Closure audit зафиксировал, что канонические local MySQL evidence-таблицы структурно корректны, но на момент closure пусты: `reviews = 0`, `review_consents = 0`, `user_registration_consents = 0`, `tours = 0`. Это не является дефектом приложения — automated Stage 13 coverage полный, а local QA evidence rows на момент closure не сохранены.

## 8. E1 closure / E2 closure / E3 (A1…A6) closure и Project Sources статус

Stage 13 закрыт на уровне repository/local technical closure на функциональном HEAD `dba20e2c6e2e66b6f69f33710b2626b3fe181e31`. E1 Comprehensive Audit технически закрыт на историческом application commit `08d0626311234faa06dedf2828cb878805241990` (§5A). E2 закрыт на application HEAD `35f91b9e270cf68654877d42fc8b0d0d59d12458` (§9B), documentation-checkpoint `886bde98` (`docs: close E2 public redesign`). После E2 closure repository прошёл E3-A1…E3-A6 и находится на application HEAD `ed550df8989b44e7305bdce6b6f5f063b82a2616` (§9C):

- все Stage 13 миграции применены, pending = 0 (§6.1);
- Stage 13 code/schema/legal/test reconciliation — PASS;
- E1 closure baseline: **1001 tests / 7013 assertions**; после E2 closure: **1051 tests / 7180 assertions**; baseline на закрытии E3-A5: **1233 tests / 8023 assertions**; текущий baseline после E3-A6: **1242 tests / 8056 assertions** (§9C.5);
- функциональных блокеров Stage 13 / E1 не осталось (см. §5A.2 про намеренно отложенные пункты);
- E2 **завершён на уровне приложения** (E2-A1…E2-A7, §9B). Временный блок поиска/виджета `/tours` (`resources/views/tours/index.blade.php`) намеренно исключён из E2-A7 и оставался временным до E5 *(историческая запись E2; заменён модулем Tourvisor в E5, §10)*;
- E3 **Cabinet UX/UI/Design Modernization завершён на уровне приложения через E3-A5** (Foundation → Tourist → Shared Booking → Manager → Admin, §9C), точечная полировка **E3-A6 (A + B) закрыта**, E3-A6-C не требуется. S13-R2 (Manager review cache parity relevance check) закрыт как часть E3-A5 (§5.7);
- (историческое состояние на момент E3) тогда следующим шагом был E4; с тех пор E4 и E5 закрыты на уровне приложения — актуальный статус и следующий шаг см. §1 и §10.11.

### 8.1 Project Sources — refresh workflow

- Project Sources / Handoff — **версионированные снимки** канонического репозитория, а не отдельный источник истины; авторитетны текущий Git HEAD и `docs/roadmap.md`.
- Наборы от 2026-09-23 (`a1d72a40`) и 2026-10-01 (`c68b6814`, E5 closure) — **ИСТОРИЧЕСКИЕ**: они предшествуют AO-FIX-01 (`6cbdbcda`), AOA, NOV-PUBLIC и ROADMAP-SYNC и не авторитетны над текущим репозиторием;
- свежий набор строится только из **нового чистого pushed documentation HEAD** после docs-only commit/push и выравнивания local = tracking = live origin; имя архива, timestamp, SHA256 и размер определяются самой генерацией и не выдумываются заранее;
- предыдущие наборы сохраняются (не удаляются);
- механизм — существующий guarded PowerShell refresh (per-checkpoint wrapper + shared `Create-Avilona-ChatGPT-SourceArchive.ps1`, вне репозитория, `C:\Avilona_private\`): для нового checkpoint копируется предыдущий `_v1` wrapper-пакет в новую `_v1`-директорию и переписывается (config-блок, canonical blob-хэши, шаблоны, self-digest); исторические wrapper-пакеты не редактируются; shared helper не модифицируется;
- архив — только tracked-источники проекта: без `.claude/`, `.env`, `vendor/`, `node_modules/`, приватных артефактов (`C:\Avilona_private\…`), секретов.
- **Уточнение 2026-11-25 (процесс подтверждён владельцем; пути сообщены владельцем, не проверялись; полный 14-шаговый процесс — [closure and transition §12](NOV-PUBLIC-LEGAL-01-s0-closure-and-transition-2026-11-25.md)):** перед refresh **сначала проверить фактическое активное зеркало (`C:\Avilona_private\ChatGPT_sources`) и текущую конфигурацию helper/шаблонов** — исторические wrapper-пакеты (например `Avilona_B52_Project_Sources_Refresh_v2`) не считать актуальными; набор — ровно пять файлов (ZIP, `Handoff.md`, `Roadmap.md`, `New_Chat_Prompt.md`, CSV-manifest с четырьмя строками данных), собранных из tracked committed blobs; предыдущий набор архивировать до promotion; владелец сам заменяет Project Sources и подтверждает загрузку; новый чат получает самодостаточный prompt; transition-supplements помечаются историческими только после переноса их сведений в канонические документы и новый набор. Обычный guarded commit/push после успешной scoped-проверки не требует отдельного подтверждения; никогда force push, `git add .`, destructive rollback. Project Sources после S0 **ещё не обновлялись**.
- **Обновление 2026-11-25 (заменяет последнюю фразу предыдущего пункта; подтверждено владельцем):** Project Sources обновлены и загружены для checkpoint `b89dd39a`. Это действующий checkpoint Sources до следующего фактически проверенного refresh и promotion; последующие незакоммиченные правки документации в него не входят. Пометки «сама ещё не проверена/не закоммичена» о сверке closure and transition (в т.ч. в таблице §1) — исторические: сверка зафиксирована в `b89dd39a`.
- **Обновление 2026-11-25 (закрытие S1-A):** активный набор по-прежнему `b89dd39a` и **намеренно устаревший** — после него отправлены `1b6c5771`, `b71755b5` и `7706517d`. Порядок: независимая проверка diff этой документации → guarded docs-commit и push владельцем → проверенный refresh ровно пяти файлов из этого нового clean pushed HEAD → подтверждение владельцем promotion → переход в новый чат. Хэш будущего docs-коммита здесь не фиксируется.
- **Обновление 2026-12-21 (заменяет сведения двух предыдущих пунктов о том, какой набор активен):** подтверждённый владельцем активный набор Project Sources — checkpoint **`b11c0953`**; application checkpoint `582fff6b` новее. Следующий refresh требует чистого pushed documentation HEAD, проверенной генерации, promotion и загрузки владельцем. При документационном закрытии B1b-V refresh **не выполнялся**.
- **Обновление 2026-12-27 (заменяет сведения предыдущего пункта о том, какой набор активен):** подтверждённый владельцем активный набор Project Sources — checkpoint **`2be06f618b16fb49bfff168c107ed0a7cbdc31e4`**, успешно выполнены promotion и загрузка 2026-12-22 (`OWNER_CONSOLE`). Он старше application checkpoint `fc6c52f5`. Следующий refresh требует чистого pushed documentation HEAD, проверенной генерации, promotion и загрузки владельцем; хэш будущего docs-коммита, имена, время, размеры и хэши файлов заранее не фиксируются. При документационном закрытии B1b-R refresh **не выполнялся**.
- **Обновление 2026-12-27, после закрытия S1B-RT-PREP-01 (заменяет сведения предыдущего пункта о том, какой набор активен):** активный набор Project Sources, продвинутый владельцем 2026-12-27, — checkpoint **`d2cb8e2b`** (`OWNER_CONSOLE`). Application checkpoint `58109b43` новее этого снимка. При документационном закрытии S1B-RT-PREP-01 refresh и promotion **не выполнялись**.
- **Обновление 2026-12-29 (заменяет сведения предыдущего пункта о том, какой набор активен):** подтверждённый владельцем активный набор Project Sources — checkpoint **`5252d13b724542a36bb23e9e8c982bff318901da`**, promotion и загрузка 2026-12-28 (`OWNER_CONSOLE`). Он намеренно старше application checkpoint `3ed4ca2a`. При документационном закрытии S1B-PKG-PREP-01 refresh и promotion **не выполнялись**; следующий refresh — только после docs-commit и push из чистого pushed HEAD (его хэш заранее не фиксируется).
- **Обновление 2026-12-30 (заменяет сведения предыдущего пункта о том, какой набор активен):** подтверждённый владельцем активный набор Project Sources — checkpoint **`15669118879e1f0baee8ee4f51f64307743aff50`**, promotion и загрузка 2026-12-29 (`OWNER_CONSOLE`). Он старше application checkpoint `235e1407`. При документационном закрытии компоновки сборщика refresh, promotion и загрузка **не выполнялись**; следующий refresh — только после docs-commit и push из чистого pushed HEAD (его хэш заранее не фиксируется).
- **Обновление 2027-01-02:** при документационном закрытии подготовки реестра и доверенного времени (`c84e66d5`) refresh, promotion и загрузка Project Sources **не выполнялись**; следующий refresh — только после docs-commit и push из чистого pushed HEAD (его хэш заранее не фиксируется).
- **Обновление 2027-01-02, уточнение об активном наборе (заменяет сведения предыдущих пунктов о том, какой набор активен):** по подтверждению владельца (`OWNER_CONSOLE`) независимая проверка, guarded promotion и фактическая загрузка пятифайлового набора checkpoint **`b43f302b18fefaef14388627b706aac5fad488b8`** выполнены 2027-01-01; это действующий загруженный набор. Независимый рецензент сверил четыре файла набора с активной CSV-описью (`REVIEWER_REPORTED`); локально Claude Code это не проверял. Предыдущие наборы `fab91758` и `15669118` — исторические. Application checkpoint `c84e66d5` новее активного снимка; новый refresh, promotion и загрузка документационной задачей **не выполнялись**.

**Точная процедура (пункт R; на 2026-11-15):**

1. Guards: ветка `db-rebuild-stage3`; local = tracking = live `git ls-remote origin` HEAD; staging пуст; tracked worktree чист (допустим только untracked `.claude/`).
2. **Shared helper нельзя запускать как есть:** его `ExpectedHead` захардкожен (на 2026-11-15 = `85a7b22b`, устарел), он создаёт только ZIP (не пятифайловый набор) и требует *полностью* чистого `git status`. Исходный скрипт **не редактируется** и не подменяется: делается изолированная, зарезервированная копия (backup оригинала + SHA-256) с узкой правкой `ExpectedHead` на новый HEAD и обработкой untracked `.claude/`; HEAD-проверки **не отключаются**.
3. Сборка — во временной приватной директории: (1) tracked-source ZIP (исключения: `.env*`, `vendor`, `node_modules`, `storage` runtime, `bootstrap/cache`, `public/build|dist|plugins|img|images|uploads|storage`, дампы/архивы/логи/office/бинарные медиа; внутренний `_ARCHIVE_MANIFEST.txt`); (2) Handoff `.md`; (3) Roadmap `.md`; (4) New-Chat-Prompt `.md`; (5) CSV manifest (имя, размер, SHA-256). Все пять файлов несут один и тот же `<date>_<sha8>`.
4. Валидация до promotion: ровно пять файлов; согласованные идентификаторы; целостность ZIP; пересчёт SHA-256 и размеров; безопасные пути записей; отсутствие секретов/персональных данных/приватного контента; ни один файл не называет старый HEAD текущим.
5. Promotion: предыдущий активный набор — в датированный проверенный backup (`C:\Avilona_private\Avilona_Project_Sources_<date>_<sha8>_<timestamp>\` или `ChatGPT_sources\archive`), затем атомарное размещение новых пяти файлов в `C:\Avilona_private\ChatGPT_sources`; повторное чтение набора и пересверка хэшей; HEAD/staging/worktree не изменились. При любой ошибке — rollback к прежнему набору; частичный набор не публикуется.
6. Ничего не загружается во внешние сервисы автоматически; владелец сам прикладывает файлы к новому чату.
## 9. Endgame roadmap — E1…E6

Канонический roadmap после Stage 13 (детали — `docs/roadmap.md`):

| Фаза | Название | Статус |
|---|---|---|
| E1 | Comprehensive Audit | ✅ TECHNICALLY CLOSED (§5A) |
| E2 | Public UX / UI / Design Redesign | ✅ **COMPLETE / CLOSED на уровне приложения** — E2-A1…E2-A7 (§9B) |
| **E3** | **Cabinet UX/UI/Design Modernization** (Tourist / Manager / Admin) | ✅ **E3-A1…E3-A5 CLOSED на уровне приложения** (§9C); **E3-A6 point-polish (A + B) ✅ CLOSED** |
| **E4** | Post-redesign stabilization / regression / browser-device / resilience QA | ✅ **CLOSED** (E4-A…E4-E1; §9.4) |
| **E5** | Final Tour Search / Aggregation Product Block | ✅ **CLOSED на уровне приложения** — E5-A1…E5-A4 (§10); production НЕ развёрнут |
| — | Screenshot Audit Pack + независимый анализ (Astra / ChatGPT Work) | ✅ выполнены вне репозитория (§10.11) |
| **E5.5** | Agency Operations Automation (AOA) | 🟢 **ACTIVE** — реализован только AO-FIX-01; план — `docs/roadmap.md` §A6 (§10.12) |
| E6 | Final Release / Deploy / Production Smoke | ⬜ PENDING, после E5.5 и финального независимого аудита (§12) |

Текущий статус: **E1–E5 закрыты на уровне приложения** (E5 — E5-A1…E5-A4, §10).
Следующий шаг и порядок работ — только в `docs/roadmap.md` §A9. Production не развёрнут.

### 9.0 E2 — стартовые принципы

E2 — это не просто косметическая перекраска. Публичный сайт рассматривается как
цельный современный туристический веб-сайт: information architecture,
header/navigation, иерархия главной страницы, типографика, spacing, цветовая
система, buttons/forms, cards, responsive behavior, мобильная навигация,
визуальная консистентность, destinations/countries, страницы компании,
сотрудники, awards, articles/news/special offers/reviews, contacts,
empty/error states, consent UI, accessibility, trust/credibility, conversion
paths, CTA consistency, image treatment, desktop/tablet/mobile.

E2 началась с READ-ONLY visual/UX inventory и design-system proposal, затем шла
согласованными slices. Механику финального поиска туров в E2 не переделывали:
текущий tour widget визуально размещён как временный компонент, но его
финальный provider/архитектура — это E5 (§10).

### 9B. E2 — выполненные slices (E2-A1…E2-A7) — ✅ COMPLETE

> **Историческая запись E2.** Упоминания «временный `/tours` / tour-search до E5» ниже описывают состояние на момент E2. E5 закрыт на уровне приложения — актуальное состояние см. §10.

E2 **завершён на уровне приложения**. Ниже — все завершённые slices. Публичный
shell и завершённые публичные E2-страницы/surfaces (header/footer/shell, home,
travel discovery, company/trust, news/articles, reviews, contacts,
informational/legal/404) переведены на единую E2-презентацию и финальную
визуальную систему (E2-A7). **Исключение:** временный блок поиска/виджета
`/tours` (`resources/views/tours/index.blade.php`) намеренно НЕ включён в E2-A7
и остаётся временным до E5 (§10). Финальный сайт будет позже показан руководству
компании; возможные замечания по дизайну — это последующий polish/follow-up, а
не открытый блокер закрытия E2.

Authoritative application HEAD на закрытии E2: `35f91b9e270cf68654877d42fc8b0d0d59d12458`
(`feat: finalize public visual system palette (E2-A7)`); прямой parent —
`baf7487b5fe03c978cbc101ad2b7e6c72481c610`.
Full baseline на закрытии E2: **1051 tests / 7180 assertions** (после E2-A5 было
1006 / 7037; E2-A6…A7 добавили публичные E2 regression-тесты).

#### E2-A1 — header / первый экран главной
✅ COMPLETE — `43a073e676d441021445f73f38733fa70a0e1463` (`feat: redesign public header and home first screen`)

- единый публичный header/навигация; route-derived active states; accessible `aria-current`;
- редизайн hero главной; один H1; улучшенная CTA-иерархия;
- временный tour-search widget визуально интегрирован — архитектура tour-search намеренно НЕ переделана (E5). Текущее решение поиска туров не финальное.

#### E2-A2 — home below-the-fold / shared public shell
✅ COMPLETE — `72202ab7d35b064ab4b0c66147bfff21357e5343` (`feat: redesign home and shared public shell`), `eaa2093f5f406e7a5fbd73c6fe3a1897802852a5` (`refactor: unify public manager interactions`)

- shared public shell; редизайн home below-the-fold; footer cleanup;
- взаимодействие с телефоном в header/footer больше не вызывает page jump;
- убран сломанный Yandex-информер; очищен map placeholder;
- контрол scroll-to-top доступен с клавиатуры;
- в verified QA нет page-level горизонтального overflow;
- общий слой manager-contact взаимодействия.
- Не заявление о production deployment.

#### E2-A3 — public travel discovery
✅ COMPLETE — `5e22e4b78ed6e8610d4c2b7f11043ff9e1336806` (`feat: redesign public travel discovery`)

- Countries; Destinations; Specials / публичные travel discovery surfaces;
- slice включал populated / browser QA.
- Историческая SQL для изолированного визуального/reference QA: `C:\Users\nikita\Downloads\u0588341_turfirma.sql`, SHA256 `A721C984DE0F2B366598A7B5D92E6B5F6C7D629692C2C34E2EED52BD85B3109A`. Исторические fixture-счётчики (countries_images 55, destination_images 12, our_clients 1, best_offers 4, reviews 46, employees 10, partners 20, awards 22, articles 50, news 138, users 7) — **только исторические QA/reference**, НЕ текущая бизнес-истина. Legacy users/персональные данные никогда не импортируются в canonical/production data.

#### E2-A4 — company / trust surfaces
✅ COMPLETE — `94aedad09468d50be45e8f11c4be0a8c41dbb474` (`feat: redesign company trust pages`)

Область: About Company, Employees, Awards.

- **About Company:** убрана legacy sidebar/grid презентация; один H1; E2 breadcrumbs/hero/секции; исправлен wide-desktop layout после browser QA; три существующих PDF сохранены (НЕ объявлены юридически/актуально up to date; их отображаемая/repository дата остаётся **22 May 2024**); канонические формулировки оплаты/возврата сохранены; публичный email `avilonatur@bk.ru` сохранён; публичная формулировка изменена с общей «курьерской доставки» на `«Передача документов по договорённости»`; общая формулировка рассрочки/кредита сохранена; country slug контракты сохранены.
- **Employees:** responsive E2 employee cards; контактные ссылки остаются прямыми личными контактами; tel/mailto/WhatsApp/VK поведение сохранено; поддержаны image placeholders; личные контакты сотрудников НЕ заменены на generic manager modal.
- **Awards:** responsive award grid; native button как триггер модалки; keyboard-accessible Bootstrap modal; portrait/landscape media handling; null-image-safe; без выдуманных дат, issuers, рейтингов, provenance.
- Populated QA: 10 employees, 22 awards. Финальный E2-A4 browser QA пройден.

#### E2-A5 — News + Articles editorial experience
✅ COMPLETE — `ad6e9c23986d479cbbbf6f511e96bc139ae26576` (`feat: redesign public News + Articles editorial experience (E2-A5-I1)`). Documentation checkpoint после E2-A5: `eb88f0fc02b2bea37f4817c7cfc3ace0ef002caa` (`docs: checkpoint E2 through E2-A5`).

Область: News listing/detail, Articles listing/detail, общий partial `includes/e2-editorial-card`, editorial CSS, детерминированный порядок пагинации News, безопасная граница публичного рендера ссылок-источников News, regression-тесты.

- **News listing:** удалена legacy sidebar; E2 breadcrumb + page hero; один H1; responsive 1/2/3 card grid; title-ссылки вместо повторяющихся «Подробнее»; `pub_date` на карточках News; date filter сохранён; убрана старая AJAX-пагинация → обычная server-side пагинация; добавлен RSS HTML autodiscovery `<link>`; сохранены `#news-container`, `.card-text`, контракт escaped first-paragraph excerpt.
- **News detail:** широкая центрированная editorial колонка (~84ch при ≥992px, ~88ch при ≥1200px — намеренно НЕ узкая generic 68ch); left-aligned H1; реальный `pub_date` рядом с заголовком (только если не null); сохранён `.news-content`; сохранена граница рендера `NewsHtmlSanitizer`; безопасное действие «Источник новости» (рендерятся только валидные явные http/https `News.link`; `target=_blank` + `rel="noopener noreferrer"`); `og:type=article`; back-to-news; CTA.
  - Browser-QA follow-up (включён в HEAD `ad6e9c23`): первая реализация рендерила `News.image` как отдельное верхнее изображение, тогда как то же изображение уже встроено в тело RSS → дубль. Пользователь явно запросил удаление ПЕРВОГО standalone-изображения. Отдельный блок медиа в News detail удалён; изображение в теле остаётся. Listings News и Articles не изменены.
- **Article listing:** E2 editorial cards; без выдуманных дат; `.card-text` сохранён; сохранена подстрока empty-state `«Статьи пока не добавлены»`; server-пагинация.
- **Article detail:** широкая центрированная editorial колонка; `Article.image` остаётся одним standalone hero (отдельное CMS-медиа, не дублировало протестированное тело статьи); сохранён `.article-content`; сохранена граница `NewsHtmlSanitizer`; дата публикации статьи не выдумывается; `og:type=article`; back-to-articles; CTA.
- **Shared layout (точечно):** `resources/views/layouts/main.blade.php` — hard-coded `og:type` website → `@yield('og_type', 'website')`; добавлен `@yield('head_extra')`. Это НЕ общий редизайн shared-layout.
- **HelpfulNewsController:** первичный порядок `pub_date DESC` + детерминированный вторичный `id DESC`. Без изменения cache-policy, без изменения page-size, без введения recent/related News запроса.

**Тестовый baseline.** До E2-A5: 1001 tests / 7013 assertions. После E2-A5: **1006 tests / 7037 assertions** (PHP 8.3.32, PHPUnit 11.5.56, Laravel 12.65.0, SQLite `:memory:`). E2-A5 намеренно добавил 5 regression-тестов: 2× публичная render-safety `News.link`, 2× editorial `og:type=article`, 1× News RSS autodiscovery. 1006 / 7037 — ожидаемо, не регрессия. Единственная PHPUnit deprecation — pre-existing XML schema deprecation.

**E1 security-контракты остаются закрытыми.** `NewsHtmlSanitizer` остаётся security-границей для публичного stored/external rich HTML. Известное наблюдение: структура HTML-таблиц сейчас не сохраняется allow-list санитайзера — это НЕ дефект E2-A5, и allow-list не расширяется в рамках этой работы.

**News RSS scheduling** остаётся operations-пунктом E6 — E2-A5 добавил только HTML autodiscovery, production cron не верифицирован.

#### E2-A6-I1 — Reviews + Contacts
✅ COMPLETE — `1de95ad88092e2fad482949a9cd19fb80682d674` (`feat: redesign public reviews and contacts experience (E2-A6-I1)`)

Область: `resources/views/reviews.blade.php`, `resources/views/contacts.blade.php`, contact/home form requests и mail, `public/css/unified.css`, `routes/web.php`, regression-тесты.

- **Reviews:**
  - современные responsive review cards; нейтральный avatar-fallback там, где нет реального изображения;
  - 2-колоночная компактная desktop-сетка отзывов; одна колонка на мобильном;
  - teaser/expand для длинных отзывов;
  - disclosure «отредактировано модератором» сохранён;
  - Stage 13 контракты moderation / consent / privacy сохранены; публичный вывод escaped;
  - современная форма отзыва; empty state;
  - пагинация в этом slice, позже обновлена до 6 на страницу в E2-A6-I2.
- **Contacts:**
  - современный E2 layout страницы; улучшенный UX формы обратной связи;
  - необязательное поле «Тема» детерминированно ограничено `nullable|string|max:150` (оба request: `SendContactRequest`, `SendHomeRequest`);
  - текущий публичный физический адрес; исторический/юридический адрес там, где он явно помечен как регистрационный, сохранён и не смешивается с физическим;
  - блок реквизитов перекомпонован в сбалансированные desktop-колонки; существующие PDF сохранены;
  - блок «Как нас найти»;
  - POST-throttling на утверждённых маршрутах отправки: `throttle:8,1` (8 запросов в минуту) — `contact.send` и `home.send`;
  - внутренний получатель формы остаётся `straus97@mail.ru` (`Mail::to(...)` в `SendContactController` / `SendHomeController`);
  - публичный e-mail остаётся `avilonatur@bk.ru`.
  - Роли этих двух адресов НЕ смешивать: `straus97@mail.ru` — внутренний получатель заявок, `avilonatur@bk.ru` — публичный контактный e-mail.

#### E2-A6-I2 — Informational / Legal / 404
✅ COMPLETE — `baf7487b5fe03c978cbc101ad2b7e6c72481c610` (`feat: complete public informational pages redesign (E2-A6-I2)`) — прямой parent E2-A7

Область: Travel Dictionary, пять legal-страниц, публичная 404, Reviews pagination, `public/css/unified.css`, regression-тесты.

- **Travel Dictionary (`helpful_information/travel_dictionary`):** удалена legacy sidebar; ровно один отрендеренный H1; E2 breadcrumbs/hero; native `details/summary` disclosure; контент сохранён; multi-column Terms-презентация на desktop; корректное responsive-поведение на мобильном.
- **Пять legal-страниц (`legal/cookies`, `legal/personal-data-consent`, `legal/registration-personal-data-consent`, `legal/review-personal-data-consent`, `legal/review-publication-consent`):** E2-презентация; юридический текст сохранён без модернизации/переписывания; улучшены breadcrumbs / H1 / читабельность.
- **404:** существующая публичная 404 переведена в общую E2-презентацию; фактическое поведение HTTP 404 сохранено; страницы 403 / 419 / 429 / 500 / 503 НЕ добавлялись — эти системные error-surfaces остаются пунктом E4 (resilience/stabilization), а не пропуском E2.
- **Reviews:** пагинация изменена с 4 на **6** на страницу (`Review/IndexController::paginate(6)`); порядок публикации / фильтр / семантика withdrawal сохранены.
- **Общая desktop-ширина:** generic E2 informational prose / hero / title больше не использует излишне узкий desktop character-width cap; на desktop используется доступная ширина parent/container; поведение на мобильном не изменилось; пользователь явно одобрил это направление.

#### E2-A7 — финальная публичная визуальная система
✅ COMPLETE — `35f91b9e270cf68654877d42fc8b0d0d59d12458` (`feat: finalize public visual system palette (E2-A7)`) — authoritative application HEAD на закрытии E2 (заменён E3)

Область: `public/css/unified.css` (E2 token-система), `public/css/style_min.css`, `resources/views/home.blade.php`, `resources/views/layouts/main.blade.php`, `resources/views/reviews.blade.php`, `resources/views/helpful_information/for_our_clients.blade.php`, один существующий тест обновлён (`tests/Feature/PublicReviewSubmissionHygieneTest.php`).

Пользователь **отклонил** прежнюю доминирующую палитру:

- cream/peach/тёплые surfaces;
- тёплые tan-границы;
- brown/orange primary CTA-система.

Финальное принятое направление текущего этапа:

- белая база главной страницы;
- прохладные светлые blue-gray alternate surfaces;
- прохладные нейтральные границы;
- sea-blue / blue primary actions;
- более тёмный синий для hover/strong states;
- orange сохранён только как сдержанный декоративный акцент;
- консистентная E2-обработка button / form / alert / header / footer;
- текущая публичная визуальная система принята для этого этапа.

Важные детали реализации:

- убран legacy `body { background: snow }` из `style_min.css`, который просвечивал сквозь E2-shell;
- общая E2 token-система — авторитетна для публичного shell;
- header auth-actions нормализованы в E2-презентацию;
- цвета активного поиска/виджета на главной приведены к E2-токенам без изменения механики поиска;
- презентация валидации Reviews нормализована;
- пагинация публичных special-offers выровнена;
- legacy-виджет `/tours` намеренно НЕ перекрашивался/не переделывался — финальная архитектура поиска туров остаётся E5.

Во время browser QA случайный CSS-терминатор комментария временно инвалидировал
E2 `:root` token-блок; это было исправлено до commit, полный прогон тестов
прошёл, финальный закоммиченный checkpoint здоровый. Финальный browser QA и
восстановление пройдены.

**Тестовый baseline после E2-A6…A7.** До E2-A6: 1006 tests / 7037 assertions.
На закрытии E2: **1051 tests / 7180 assertions** (PHP 8.3.32, PHPUnit 11.5.56,
Laravel 12.65.0, SQLite `:memory:`, exit 0). Новые тесты покрывают публичную
E2-презентацию Reviews/Contacts/Travel Dictionary/legal/404 и пагинацию
Reviews = 6. Рост ожидаемый, не регрессия. Единственная PHPUnit deprecation —
pre-existing XML schema deprecation.

**Browser QA:** PASS для финальной публичной визуальной системы E2 на текущем
этапе. Пользователь явно принял палитру / визуальную систему E2-A7 для этого
этапа. Готовый сайт будет позже показан руководству компании; итоговые
замечания по дизайну — последующий polish/follow-up, а не открытый блокер
закрытия E2.

### 9.1 Technical / product audit (E1 — выполнено)

Покрыто в E1 (§5A). Оставлено здесь как чеклист областей:

- functionality and error paths;
- security/privacy/data minimization;
- content consistency;
- responsive behavior;
- performance/query issues;
- duplicated/dead/obsolete code;
- component/page composition;
- accessibility/usability basics.

### 9.2 Public UX/UI/design pass (E2) — ✅ ВЫПОЛНЕНО

Выполнено в E2-A1…E2-A7 (§9B). Оставлено здесь как чеклист охваченных областей:

- visual hierarchy;
- page grid/layout;
- spacing and density;
- typography;
- header/footer/navigation;
- hero/sections/cards/tables/forms/alerts/modals;
- iconography;
- color system and states;
- mobile/tablet/desktop composition;
- outdated-looking or rough block placement;
- consistency between pages/components.

Публичный сайт менялся не механически: сначала audit/findings/priorities, затем approved redesign slices. Результат — единая E2 token-система и финальная визуальная система (E2-A7).

### 9C. E3 — выполненные slices (E3-A1…E3-A6) — ✅ CLOSED на уровне приложения

E3 — Cabinet UX/UI/Design Modernization — глубокий пройден для tourist /
manager / admin кабинетов: information architecture, navigation/sidebars/
headers, dashboard priorities, action placement, tables/forms/cards, icons,
status presentation/color system, spacing/typography/hierarchy,
mobile/tablet/desktop behavior, визуальная консистентность с публичной
E2-системой там, где уместно, без стирания role-specific UX. Design-решения
следовали из findings по каждому кабинету, а не из blanket-restyling —
Manager (E3-A4) и Admin (E3-A5) начались с существующих E3-shell/компонентов
и правили конкретные найденные дефекты, а не переписывали страницы с нуля.

Текущий authoritative application HEAD: `ed550df8989b44e7305bdce6b6f5f063b82a2616`
(`fix: polish cross-role chat switching (E3-A6-B)`); прямой parent —
`8a5018bdf6a95658d195772c05adc3c4f557329d` (`perf: polish manager dashboard queries (E3-A6-A)`).
Финальный full baseline: **1242 tests / 8056 assertions** (§9C.5).

#### E3-A1 — Shared Cabinet Foundation
✅ COMPLETE — `66b5628daf76cc5a7d05d4ca2ab85e8f2be74c3d` (`feat: establish shared cabinet foundation (E3-A1)`)

Design-фундамент, на котором построены все последующие E3-slices:

- новая token/primitive CSS-система `public/css/cabinet-e3.css` (общая база для tourist/manager/admin, без страницы-специфичных цветов);
- существенно упрощённый `resources/views/cabinet/layouts/app.blade.php` (общая shell-разметка, landmark/skip-link, mobile drawer control hooks);
- общий компонент `cabinet/components/flash.blade.php` — единая flash-область для всех существующих controller flash-ключей, dismissible Bootstrap-alert структура;
- обновлённые `booking-card`, `empty-state`, `stat-card`, `status-badge` компоненты;
- обновлённые sidebar-партиалы для всех трёх ролей (admin/manager/tourist) с активным-пунктом `aria-current`;
- header user-dropdown триггер — нативная `<button>`;
- редирект пользователя с обязательной сменой пароля сохранён через общую shell.
- Тесты: `tests/Feature/CabinetSharedShellFoundationTest.php` (контракт-ориентированные проверки: landmark-рендер для каждой роли, header profile/settings ссылки, состав sidebar по роли, `aria-current`, общая flash-область по каждому controller-ключу, видимость ошибок валидации, password-change-required редирект, mobile drawer хуки, dismissible flash, нативная кнопка dropdown).

#### E3-A2 — Tourist Cabinet и cross-role chat continuity
✅ COMPLETE — `6fdbe8eea6fb3eb5a7309396753efb8f2ae1f9ed` (`feat: modernize tourist cabinet and cross-role chat (E3-A2)`)

- 9 tourist blade-страниц переведены на E3-shell/токены; новая `tc-*` CSS-секция в `cabinet-e3.css`;
- `CabinetController::touristSidebarData()` — переиспользует существующую формулу непрочитанных сообщений, чтобы badge чата совпадал на всех tourist-страницах; добавлен `hasAnyDocuments` view-флаг и `manager` eager-load на документах брони; удалена мёртвая `pendingBookingsCount`-передача;
- Bonus-страница очищена от выдуманной реферальной программы/условий начисления — остаются только реальный баланс/уровень/суммы/транзакции; wishlist заменён на честное «в разработке» уведомление (route сохранён);
- общий кросс-role continuity-слой чата: `public/js/cabinet-chat.js` (AJAX-переключение thread без перезагрузки для tourist/manager/admin, History API, per-user/context/booking localStorage-черновики, AJAX-отправка, защита от гонки polling, progressive fallback);
- Admin-как-assignee контракт установлен здесь и сохранён во всех следующих slices: Admin читает любой booking chat; писать может только Admin, лично назначенный `booking.manager_id`; наблюдающий (не назначенный) Admin остаётся read-only — без композера, без poll, без изменения read-state;
- logout корректно очищает только собственные chat-черновики текущего пользователя (никогда не `localStorage.clear()` целиком).
- Тесты: `tests/Feature/TouristCabinetE3RedesignTest.php`, `tests/Feature/CabinetChatContinuityTest.php`.
- Перенесено дальше: AJAX thread-switch UX полировка → E3-A6/E4.

#### E3-A3 — Shared Booking Surfaces
✅ COMPLETE — `2b567f04b52ebee0085a11e195e973b621a58031` (`feat: modernize shared booking surfaces (E3-A3)`)

- переведены на E3-систему три общие role-sensitive страницы `resources/views/bookings/{show,edit,create}.blade.php`; новая CSS-секция `.booking-*` (только токены, без новой палитры) в `cabinet-e3.css`;
- новый переиспользуемый партиал `cabinet/components/booking-facts.blade.php` (key/value `<dl>`, пропускает null-значения);
- удалена мёртвая unauthenticated/guest-ветка из всех трёх view (route-группа всегда authed);
- нормализация статус-формулировки: канонический label для статуса `progress` — «В обработке» (источник истины — `Booking::availableStatuses()`/`getStatusLabelAttribute()`); единственный расходившийся `status-badge`-компонент исправлен; хранимые значения и `Booking::transitionMap()` не менялись;
- на booking `show` добавлены role-aware ссылки в чат (owner → `cabinet.chat`, назначенный manager → `cabinet.manager.chat`, admin → `cabinet.admin.chats` всегда, включая observer-режим), скрыты для owner до назначения менеджера;
- **заморожено без изменений:** `BookingPolicy`, `BookingController` (контроллер не менялся вовсе), routes, middleware, validation, `transitionMap`, правила назначения, `User::assignableToBookings()`, авторизация документов/сообщений.
- Тесты: `tests/Feature/SharedBookingSurfacesE3Test.php`.

#### E3-A4 — Manager Cabinet
✅ COMPLETE — `e9440fc99e1205c7066fe0074e30f1afcb992c07` (`feat: modernize manager cabinet (E3-A4)`)

Manager-страницы уже переиспользовали общий E3-shell/компоненты из более ранних
slices, поэтому это была не переделка с нуля, а точечное исправление
конкретных найденных дефектов плюс новая иерархия «что требует внимания» на
дашборде:

- Chart.js реально никогда не подгружался на Manager dashboard/statistics (canvas молча пустовал); подключён уже установленный `public/plugins/chart.js/Chart.min.js` без новой зависимости;
- убран N+1 в списке тредов Manager-чата (один `Message::count()` на бронь в цикле) — заменён одним сгруппированным запросом в `ManagerController::chat()`;
- sidebar-badge «Мои заявки» был мёртвым кодом (ни один контроллер не передавал такую переменную) — подключён реальный fallback-запрос по образцу существующего unread-messages fallback;
- **более крупная находка:** `ManagerController::dashboard()`/`::statistics()` использовали MySQL-only raw SQL (`DATE_FORMAT()`, `MONTH()`) для месячной группировки графика/статистики — из-за этого оба маршрута не имели Feature-тестового покрытия и падали бы под обязательным SQLite `:memory:`. Переписаны на группировку в PHP (`Collection::countBy`/`groupBy`) — тот же результат, портируемо, теперь тестируемо;
- в work queue (`bookings.blade.php`) добавлен индикатор непрочитанного чата (ограниченный сгруппированный запрос по броням текущей страницы);
- ярлык статистики «Общий доход» (двусмысленно читался как личный доход) переименован в «Выручка (завершено)» — под фактическую семантику суммы (завершённые брони) и под уже существующую формулировку `finance.blade.php`; данные не менялись;
- добавлена dashboard-секция «Требует внимания» (new/progress-брони, от старых к новым) над карточками статистики; существующая «Последние заявки» (все статусы, новые сверху) сохранена как есть.
- **Намеренно не тронуто** (вне явной приоритетной иерархии, без доказанного дефекта): `manager/{finance,content,articles/*,reviews/*,documents,profile,settings}.blade.php`. Маршрут `/manager/knowledge` подтверждён как orphan-from-navigation (делит контроллер/view с «Контент», но не имеет своего пункта в sidebar) — оставлен как есть.
- Независимая read-only ревизия (отдельная сессия, source/diff-level аудит) подтвердила: manager-scoping корректен везде по построению (attention queue, bookings, chat, sidebar badge — cross-manager утечка невозможна, все `whereIn` id-списки заранее ограничены аутентифицированным менеджером); `DATE_FORMAT()`/`MONTH()` → PHP `groupBy`/`countBy` семантически эквивалентен оригинальному MySQL; рост числа запросов 3→4 в `ManagerClientListQueryEfficiencyTest` — реальный намеренный +1 от sidebar-badge fallback, не регрессия. Вердикт: 0 MUST-FIX находок.
- Тесты: `tests/Feature/ManagerCabinetE3RedesignTest.php` (14 новых); существующий `ManagerClientListQueryEfficiencyTest` обновлён под реальный (не регрессивный) рост числа запросов.
- Перенесено дальше в E3-A6/E4 (non-blocking polish, без доказанного дефекта): дублирующийся sidebar pending-badge запрос можно переиспользовать вместо повторного вычисления; `attentionBookings` eager-load неиспользуемого `tour`-отношения; несколько test-coverage пробелов (multi-year группировка статистики, zero-data график, sender-side исключение сообщений).

#### E3-A5 — Admin Cabinet
✅ COMPLETE — `9fee7dfb990c7a6c18fc9dcf9205e3db3dca24e6` (`feat: modernize admin cabinet (E3-A5)`) — application HEAD на закрытии E3-A5 (заменён E3-A6-A/B)

Финальный redesign-slice E3: Admin Dashboard, Bookings (+ booking detail), Chat, Finance,
Users, Roles, Profile, System, Logs, Bonus, Content, article creation, общий
sidebar/mobile shell. Browser QA пройдено на desktop и responsive/mobile для
всех перечисленных поверхностей.

Ключевые продуктовые/security/UX-контракты, закреплённые этим closure:

- **Admin chat: read vs write.** Admin может читать чат любой брони. Писать
  может только Admin, лично назначенный `booking.manager_id`; наблюдающий
  (не назначенный) Admin остаётся строго read-only — попытка записи от
  ненаначенного Admin отклоняется. Контракты назначенного Manager и
  Tourist-участника сохранены без изменений.
- **Семантика назначения брони.** Цели назначения используют единый источник
  истины `User::assignableToBookings()` (query-scope `scopeAssignableToBookings`
  в `app/Models/User.php`): активные Manager и активные Admin назначаемы;
  Tourist исключены; неактивные сотрудники не могут быть назначены заново;
  исторически назначенный, но с тех пор деактивированный сотрудник остаётся
  видимым в UI как inactive (не скрывается и не подменяется).
- **Dashboard.** Использует пять канонических статусов брони по отдельности
  (не агрегирует их в укрупнённые категории); честный label для завершённой
  выручки (не путается с «общим доходом»/незавершёнными суммами).
- **Finance.** Разбивка по ответственному сотруднику включает и Manager, и
  Admin (не только Manager) — отражает то, что Admin тоже может лично вести
  брони.
- **Admin Profile/System IA split.** Личные настройки Admin консолидированы
  под «Мой профиль» (единая точка входа для персональных данных/пароля).
  «Система» содержит runtime/system-информацию и управление кэшем —
  операционный, не персональный раздел.
- **Logs safety.** Логи остаются Admin-only, ограниченными по объёму и
  read-only; без раскрытия абсолютных путей на standalone-странице.
- **N+1 correction.** Admin-страница bookings теперь eager-load'ит роли и
  читает уже загруженную коллекцию ролей вместо повторных вызовов `hasRole()`
  внутри циклов по broniям/сотрудникам.
- **Responsive closure.** Известные responsive-дефекты Dashboard и Profile
  закрыты (включая перенесённый из E3-A4 пункт про переполнение карточки
  «Доход» при ₽-переносе).
- Faker/apostrophe flakiness в `AdminCabinetE3RedesignTest`, найденная в ходе
  сессии, исправлена до финальной верификации.

Тесты: `tests/Feature/AdminCabinetE3RedesignTest.php` (45 тестов, основной
объём), плюс новые `tests/Feature/AdminLogsTest.php` (7),
`tests/Feature/AdminSettingsTest.php` (16), и точечные правки существующих
`CabinetHeaderRoleLinkConsistencyTest`, `CabinetSharedShellFoundationTest`,
`MessageParticipantAuthorizationTest` под новый Admin write-контракт.

#### E3-A6 — Cross-cabinet point-polish
✅ **CLOSED** — два application-slice (E3-A6-A, E3-A6-B); дополнительный application commit не требуется.

Закрывает точечные пункты, перенесённые из E3-A2 / E3-A3 / E3-A4 (не выдуманный новый E3-scope).

##### E3-A6-A — Manager dashboard / query polish
✅ COMPLETE — `8a5018bdf6a95658d195772c05adc3c4f557329d` (`perf: polish manager dashboard queries (E3-A6-A)`)

- Manager dashboard переиспользует уже посчитанные pending/unread значения для sidebar вместо дублирующих `COUNT`-запросов; sidebar fallback для остальных Manager-страниц сохранён;
- неиспользуемый eager-load `tour` убран только из dashboard-запроса `attentionBookings`;
- добавлено regression-покрытие: исключение из месячной статистики текущего года, zero-data dashboard/statistics, query-count.
- Тесты: `tests/Feature/ManagerCabinetE3RedesignTest.php`.

##### E3-A6-B — Cross-role chat UX polish
✅ COMPLETE — `ed550df8989b44e7305bdce6b6f5f063b82a2616` (`fix: polish cross-role chat switching (E3-A6-B)`) — текущий authoritative application HEAD

- общее AJAX-переключение chat thread (`public/js/cabinet-chat.js`) сохраняет `scrollTop` списка тредов; Tourist / Manager / Admin используют явные стабильные хуки `data-chat-thread-scroll`;
- browser Back/Forward остаётся на том же общем пути переключения;
- гонка stale-response в `refreshNavUnread` закрыта через уже существующую generation-модель;
- добавлено regression-покрытие sender-side unread;
- контракты Admin observer / assigned-Admin (security и UI) сохранены без изменений;
- у Tourist chat исправлен page-level пустой вертикальный overflow узким `.tc-chat__panel { contain: layout; }`; layouts Manager/Admin измерены и не затронуты.
- Browser QA PASS: Tourist, Manager, assigned Admin, observer Admin — сохранение scroll, быстрое переключение, Back/Forward, draft, polling, unread, read-only observer и композер assigned Admin.
- Тесты: `tests/Feature/CabinetChatContinuityTest.php`, `tests/Feature/MessageParticipantAuthorizationTest.php`.

##### E3-A6 closure

E3-A6 — **CLOSED**. **E3-A6-C application slice не нужен.** Два проаудированных «хвоста» намеренно не менялись:

- **Tourist «В работе».** Агрегатная метрика считает `NEW` + `PROGRESS`; опция фильтра с той же формулировкой соответствует только `PROGRESS`; каноническая формулировка `PROGRESS` в остальных местах — «В обработке». Семантика статусов/запросов не нарушена — это косметическая терминологическая консистентность. Отложено в E4 «remaining visual inconsistencies». Итоговая заменяющая формулировка **не** выбрана.
- **`/manager/knowledge`.** Legacy `/manager/knowledge` — GET-redirect; реальный `/cabinet/manager/knowledge` — alias на `ManagerController::content()`; текущий sidebar/навигация использует «Контент». Route рабочий и безвредный — **оставлен как есть**, не классифицируется как дефект, требующий удаления. Опциональная гигиена redirect/alias может быть пересмотрена в E4.

#### 9C.5 — E3 итоговый test baseline

**Финальный верифицированный baseline на закрытии E3-A6 (авторитетный):**

```text
PHP 8.3.32
PHPUnit 11.5.56
SQLite :memory:
full: 1242 tests / 8056 assertions, 0 failures, 0 errors
```

(На закрытии E3-A5 baseline был 1233 tests / 8023 assertions.)

Единственная PHPUnit deprecation — pre-existing XML schema deprecation; это не
функциональный/кодовый сбой. Финальный полный прогон потребовал прямого
вызова PHPUnit с временным CLI-override `-d memory_limit=1024M` (дефолтный
128M CLI memory_limit этой машины недостаточен для набора такого размера);
это не изменение `php.ini`/runtime-конфигурации проекта. PHPUnit против
canonical MySQL остаётся запрещён.

До E3 (после закрытия E2, `886bde98`): 1051 tests / 7180 assertions. Рост до
1233 / 8023 (E3-A5) и 1242 / 8056 (E3-A6) распределён по E3-A1…E3-A6
(foundation-контракты, tourist, shared booking, manager, admin, dashboard-query
и chat-polish regression-покрытие) — ожидаемый, не регрессия.

#### 9C.6 — Перенесённые пункты E3-A2…A4: итоговая disposition

- AJAX thread-switch UX полировка чата (E3-A2) — ✅ сделано в E3-A6-B;
- дублирующийся sidebar pending-badge запрос в Manager (E3-A4) — ✅ сделано в E3-A6-A;
- неиспользуемый eager-load `tour` в `attentionBookings` (E3-A4) — ✅ сделано в E3-A6-A;
- тестовые пробелы (месячная группировка статистики Manager, zero-data, sender-side исключение сообщений; E3-A4) — ✅ покрыто в E3-A6-A / E3-A6-B;
- tourist «В работе» — косметика, **отложено в E4** (итоговая формулировка не выбрана);
- `/manager/knowledge` — **оставлен как есть**; опциональная alias-гигиена может быть пересмотрена в E4.

### 9.3 Personal cabinet UX/UI/design pass (E3) — ✅ CLOSED (E3-A1…E3-A6)

Полное содержание — §9C. Кабинеты tourist / manager / admin пройдены: information
architecture, navigation/sidebars/headers, dashboard priorities, action
placement, cards/tables/forms, icons, status presentation/color system,
spacing/typography/hierarchy, mobile/tablet/desktop behavior, визуальная
консистентность с публичной E2-системой там, где уместно, consistency между
ролями без стирания role-specific UX. Design-решения следовали из findings, а
не из blanket-restyling.

**S13-R2 — Manager review cache parity relevance check — закрыт.** См. §5.7:
живого дефекта нет, parity-реализация не требовалась, это завершённая
historical relevance check.

Точечная полировка E3-A6 (A + B) закрыта; оставшиеся «хвосты» — §9C.6 (перенесены в E4 / оставлены как есть), не блокируют закрытие E3.

### 9.4 Post-redesign stabilization / resilience (E4) — ✅ CLOSED

E4 продолжил закрытый E3-A6 (application HEAD на входе — `ed550df8`, docs
checkpoint входа — `c89e923f`). E4 полностью закрыт на уровне приложения этой
серией slices, завершается настоящей документационной правкой (E4-E2).

**Итоговый application HEAD E4: `55a9fcaf6371ef0c749bb668c9b27783d1df358c`
(`fix: close final E4 application polish`).**

#### E4-A — baseline confirmation / QA matrix
✅ CLOSED — планирование, без отдельного application-коммита.

Подтверждён full-regression baseline на входе в E4 (1242 / 8056, checkpoint
`c89e923f`) и определена матрица browser/device/keyboard/accessibility QA,
использованная в E4-C.

#### E4-B — branded system error pages
✅ CLOSED — `511282e38f05b63871d4e1d9fcb154a8fa63df56` (`feat: add branded system error pages (E4-B)`)

Добавлены недостающие брендированные системные error-страницы
(403/419/429/500/503; 404 уже была переведена на E2-презентацию в
E2-A6-I2) — закрывает пункт, перенесённый из E2-A6-I2/E3.

#### E4-C — Browser / Device / Keyboard / Accessibility QA
✅ CLOSED — QA-проход без отдельного application-коммита; findings закрыты в E4-D1…E4-D3.

Большой QA-проход по браузерам/устройствам/клавиатуре/accessibility.
Evidence: `C:\Avilona_private\E4\E4-C_Browser_Device_Accessibility_QA\20260920-150303\`
(включая persistent QA SQLite `qa.sqlite`) — сохраняется, не удаляется/не
сбрасывается.

Найденные и впоследствии закрытые дефекты (F-01…F-16 — все
**FIXED_VERIFIED**) устранены в E4-D1/E4-D2/E4-D3. Итоговые P-классификации
(P-01…P-13) — см. §9.4.5 ниже.

#### E4-D1 — shared shell and auth UX stabilization
✅ CLOSED / PUSHED — `16b71c6a51064737007b0645214c919462e40f17` (`fix: stabilize shared shell and auth UX (E4-D1)`)

#### E4-D2 — cabinet responsive layout stabilization
✅ CLOSED / PUSHED — `46a97f3d241ab1f53663651f7b5e9147d00f9ec7` (`fix: stabilize cabinet responsive layouts (E4-D2)`)

#### E4-D3 — stabilization findings closure
✅ CLOSED / PUSHED / VERIFIED — `c1ad29cb5127536577545778fa8b8a79e9ddd24e` (`fix: close E4-D3 stabilization findings`)

Reconciliation-статус: `REPORTING_COUNT_ERROR_ONLY` — расхождение было
исключительно в отчётном подсчёте находок, не в фактическом application-
поведении.

Evidence: `C:\Avilona_private\E4\E4-D3_Browser_QA\20260922-121234\`.

#### E4-E1 — final technical closure
✅ TECHNICALLY CLOSED / PUSHED — `55a9fcaf6371ef0c749bb668c9b27783d1df358c` (`fix: close final E4 application polish`)

Финальный полный PHPUnit: **1286 tests / 8628 assertions, 0 failures, 0
errors** (SQLite `:memory:`; canonical MySQL не затронут). Локальный
`php artisan test --compact` упёрся в дефолтный 128M CLI memory_limit ближе к
концу набора — это ограничение локального PHP CLI runner'а, **не** дефект
приложения и **не** провал теста; полный исторический прогон с
`memory_limit=512M` прошёл целиком с тем же результатом (1286 / 8628, 0 / 0).

Evidence: `C:\Avilona_private\E4\E4-E1_Final_Technical_Closure\20260923-015901\`.

Результат: `READY_FOR_E4_DOCUMENTATION_CLOSURE`. Блокеров релиза уровня
приложения не осталось.

#### 9.4.5 — Итоговые находки E4 (F / P)

Все **F-01…F-16 — FIXED_VERIFIED**.

Итоговые P-классификации:

- **P-01** FIXED_VERIFIED — public focus indication исправлен и верифицирован кросс-браузерно.
- **P-02** FIXED_VERIFIED — public skip link добавлен и верифицирован.
- **P-03** FIXED_VERIFIED на уровне шаблона — у изображений CAPTCHA теперь есть accessible alt-текст. **Остаточное ограничение (не блокер релиза, non-blocking accessibility debt):** визуальная image CAPTCHA сама по себе остаётся принципиально сложной/недоступной для части пользователей assistive technology без нетекстовой/невизуальной альтернативы вызова; alt-текст **не делает** CAPTCHA универсально доступной — это ограничение сохраняется как известный backlog, не как решённая проблема.
- **P-04** FIXED_VERIFIED — ошибки логина теперь раскрываются через alert-семантику.
- **P-05** Общего release-blocking дефекта заголовков не найдено. Единственный реальный оставшийся экземпляр — **`/tours`**: временная страница поиска туров не имеет желаемой структуры H1/main. Это **не** общий public accessibility debt — переносится в E5 исключительно потому, что именно эта страница целенаправленно перестраивается/заменяется в рамках E5 Tour Search.
- **P-06** FIXED_VERIFIED — public mobile toggler: accessible name/state/Esc-поведение.
- **P-07** FIXED_VERIFIED — reduced motion.
- **P-08** FIXED_VERIFIED — фокус после Accept на cookie-баннере.
- **P-09** FIXED_VERIFIED — read-only уведомление Admin observer.
- **P-10** Не блокер релиза. Целевое text/reflow-тестирование не выявило page-level горизонтального overflow. Внутренний скролл `.table-responsive` — ожидаемое поведение. Сохраняется в backlog только как non-blocking polish-заметка (без обязательного немедленного действия).
- **P-11** NOT_REPRODUCED — 320px page-level overflow Admin-чата не воспроизведён.
- **P-12** FIXED_VERIFIED — password autocomplete-семантика.
- **P-13** **KNOWN_POLISH_BACKLOG** — responsive table wrappers не имеют контекстных accessible-имён; сами таблицы сохраняют собственную `<th>`-семантику и остаются пригодны для использования. Правильное решение — осмысленный per-table label, а не слепое массовое добавление generic-подписей. **Не реализовывать P-13 в E4-E2** (документационная задача); остаётся в non-blocking polish backlog для последующей отдельной slice.

#### 9.4.6 — E4 QA evidence (сохранить, не трогать)

- `C:\Avilona_private\E4\E4-C_Browser_Device_Accessibility_QA\20260920-150303\` (включая persistent QA SQLite `qa.sqlite`);
- `C:\Avilona_private\E4\E4-D3_Browser_QA\20260922-121234\`;
- `C:\Avilona_private\E4\E4-E1_Final_Technical_Closure\20260923-015901\`.

Эти директории и QA SQLite — не удалять/не сбрасывать/не пересеивать. QA-сервер, если он ещё запущен, не останавливать только ради документационного закрытия.

#### 9.4.7 — non-blocking polish backlog (перенесено дальше E4, не E5)

Ниже — общий accessibility/UX polish backlog, явно **не** относящийся к E5
(так как не связан с заменой `/tours`):

- P-13 — responsive table wrapper accessible naming (см. выше);
- CAPTCHA residual accessibility limitation (см. P-03 выше) — известное
  ограничение image-CAPTCHA для части assistive-technology пользователей;
- P-10 cosmetic/internal table-tightness — только как non-blocking заметка, не отдельная обязательная задача;
- tourist «В работе» терминологическая консистентность (перенесено из E3-A6, §9C.6) — итоговая формулировка всё ещё не выбрана;
- опциональная `/manager/knowledge` redirect/alias-гигиена (перенесено из E3-A6) — route рабочий и безвредный.

Опциональная гигиена, ранее упомянутая для E4: legacy-redirect `/manager/knowledge` (рабочий и безвредный, не дефект) — осталась нетронутой, может быть пересмотрена в будущей non-blocking polish-slice.

#### E4 closure

E4 объявляется **CLOSED** этой документационной правкой (E4-E2) поверх
application-checkpoint `55a9fcaf`. Технический closure (E4-E1) уже был PASS
до этой правки; настоящая правка фиксирует это на уровне документации и не
меняет код приложения.

## 9A. Канонические факты компании

Точные проектные факты (не менять при рефакторинге контента):

- Официальный публичный e-mail: `avilonatur@bk.ru`.
- Получатель входящей публичной формы: `straus97@mail.ru` — это намеренный
  внутренний submission recipient; **не** заменять его автоматически на
  публичный e-mail.
- Текущий фактический офис / публичный адрес:
  `198261, Санкт-Петербург, ул. Генерала Симоняка, д. 10`.
- Официальный юридический (регистрационный) адрес с 2026-10-12 (запись ЕГРЮЛ
  2267802693431, выписка от 2026-10-25): `198302, г. Санкт-Петербург, вн. тер. г.
  муниципальный округ Красненькая речка, ул. Морской Пехоты, д. 10, к. 1, литера А,
  кв. 22`. ООО «Авилона», ИНН 7805502454, КПП 780501001, ОГРН 1097847289803. Это
  **не** офис для клиентов: выводится только как «Юридический адрес» (контакты и
  тексты согласий), без карты/маршрута/метки. Прежний адрес на Звенигородской
  (`191119 … д. 22, литера А, офис 053, пом. 7Н`) больше нигде не актуален и не
  является ни юридическим, ни фактическим адресом.
- Реестры оператора (**сообщены владельцем, `OWNER_PROVIDED_EVIDENCE`; актуальность записи в реестре Роскомнадзора не подтверждена**): регистрационный номер оператора персональных данных `78-20-007148`; номер в реестре турагентов `РТА 0013440`. Подтверждено владельцем 2026-11-24 (под его ответственностью; независимо не проверено; справка об уничтожении, подтверждение провайдера и техническая проверка не получались): Авилона полностью прекратила использование MAG.Travel (Master Agent), все деловые и обработочные отношения завершены, исторических персональных данных туристов Авилоны у MAG.Travel нет, дальнейшие контакты не требуются — **вопрос MAG.Travel ЗАКРЫТ**. Авилона организует отдельные авиабилеты, проживание и трансферы, трансферы выполняют сторонние перевозчики. ОСТАЁТСЯ ОТКРЫТЫМ: изменение записи в реестре Роскомнадзора (ORG-RKN-01), лицо, ответственное за организацию обработки ПДн, и приказ о назначении (назначение генерального директора — лишь рекомендация), прочие требования по ПДн и праву. Подробности — [реестр расхождений RKN](NOV-PUBLIC-LEGAL-01-s0-rkn-registry-discrepancy-register-2026-11-24.md); уведомление не подавалось и не готовилось.
- Оплата: наличные; интернет-эквайринг; оплата по QR на расчётный счёт
  организации; эквайринговый терминал в офисе.
- Возвраты: на банковскую карту клиента; итоговая сумма зависит от условий/
  решения туроператора; при, например, неподтверждённом отеле возможен полный
  возврат; отмена по инициативе клиента может быть ограничена условиями
  оператора.
- Передача документов: Авилона публично **не** рекламирует отдельную общую
  курьерскую доставку. По индивидуальной договорённости сотрудники могут
  распечатать документы (страховку/ваучер/билеты) и организовать их передачу.
  Каноническая публичная формулировка — `«Передача документов по договорённости»`.
- Рассрочка/кредит на поездки сейчас предлагаются, но допустима только общая
  формулировка — не выдумывать банки, ставки, партнёров, финансовые условия.
- Часы работы: `PENDING_BUSINESS_DECISION_OPENING_HOURS` — *исторически* конфликт публичной
  копии (home: «будни 10:00–20:00» vs contacts: «будни 11:00–20:00, по
  предварительной записи»); **решено 2026-11-22, см. ниже**.
  **Обновление 2026-11-15 (владелец):** офис — не walk-in; фиксированные часы **не**
  публикуются и не выдумываются; бизнес работает преимущественно онлайн, визит в офис — по
  предварительной договорённости (офис — в основном для оплаты и получения готовых
  документов). Рекомендуемая формулировка: «Работаем преимущественно онлайн. Посещение
  офиса — по предварительной договорённости.» *(Исторически — рекомендация 2026-11-15.)*
  **Обновление 2026-11-22: формулировка утверждена владельцем и реализована в NOV-PUBLIC-OFFICE-01 —
  ✅ CLOSED AND PUSHED, application commit `59d9c2299f6428c1bd2c16ff59c79df93570ec71`
  (`fix: unify public office operating information`); общий partial `includes.office-operating-mode`
  (home, contacts, неиспользуемый legacy `profile.dashboard`); фиксированные часы и
  `openingHours` удалены/не добавлены; R-P1 закрыт для локальной разработки.** Подтверждение на
  развёрнутом сайте — приёмка E6; сайт не развёрнут (`roadmap.md` §A10.G.4, R-P1).

## 10. Поиск туров — E5 ✅ CLOSED на уровне приложения

**E5 закрыт на уровне приложения** (E5-A1 … E5-A4, все коммиты запушены; финальный
application checkpoint `c56e3306`). **Production НЕ развёрнут** — закрытие E5 не
означает production-readiness (см. §12 — E6).

Старое временное локальное решение поиска туров (форма фильтров на home, локальный
поиск по таблице `tours`, Sletat public API) **больше не является ни текущей
реализацией, ни активным планом** — оно удалено (см. §10.7).

`docs/E5-tour-search-research-2026-09-23.md` — исторический research-отчёт
**до** реализации (в нём E5 ещё «NEXT»); сохранён как запись обоснования выбора, не
как описание текущего состояния. Авторитетны текущее дерево, `git log`, тесты и
миграции.

### 10.1 Хронология E5 (из Git, полные SHA)

| Slice | Полный SHA | Subject |
|---|---|---|
| E5 research docs | `1476c1cc87fa83aa3d191d215a8f210f21120799` | `docs: record E5 tour search research` |
| E5-A1 | `9005457a2bde7a5592b152ac7e601f7c22d9b61f` | `feat: add Tourvisor search module PoC (E5-A1)` |
| E5-A2A | `c0e16ae3dc86703c019ca7fd138ab4fa658481c5` | `feat: establish Tourvisor inquiry integration foundation (E5-A2A)` |
| E5-A2A.1 | `d59d211e518169297869dff103d87b85da0e5ea8` | `fix: harden Tourvisor webhook callback (E5-A2A.1)` |
| E5-A2B | `0399d21fb10a9b5f69c3f2c8940a96777197bf67` | `fix: secure Tourvisor webhook registration (E5-A2B)` |
| E5-A3 | `137f109ba46263a20af7d521a9dc32677493a031` | `feat: complete incoming inquiry booking workflow (E5-A3)` |
| E5-A3.1 | `00ea2f0440f0a25b6ecd161aadedb804ce9e8ac2` | `fix: remove plaintext staff client credentials (E5-A3.1)` |
| **E5-A4 (финальный application checkpoint)** | `c56e330685ffa8953b22c803d6dce5334c69e81b` | `fix: complete final tour search polish (E5-A4)` |

Все — линейная история `a1d72a40..c56e3306` на ветке `db-rebuild-stage3`
(восемь коммитов, сверено `git log` в этом docs-slice). E5-A2B в Git содержит
только `TourvisorWebhookRegistrar` (+ exception и тест); живой PoC (§10.4)
выполнялся вне репозитория, его evidence — приватные артефакты.

### 10.2 Финальная архитектура E5

**Публичная часть:**

```text
Avilona /tours
  -> Tourvisor Standard search module
  -> обычная заявка (inquiry)
  -> Tourvisor получает данные обращения/контакта
  -> Tourvisor webhook-уведомление
  -> Avilona проверяет callback (токен в пути, fail-closed)
  -> авторитетный server-side запрос Export API
  -> IncomingInquiry
```

**Сотрудники (Manager / Admin):**

```text
IncomingInquiry
  -> явное взятие в работу (claim) / назначение
  -> явный выбор клиента ИЛИ безопасное создание клиента
  -> менеджер проверяет цену и наличие
  -> явное создание нативной Booking Avilona
  -> существующий жизненный цикл Booking
```

**Внешнее исполнение:** менеджер Avilona позже бронирует тур вручную на сайте
туроператора под учётными данными агентства.

**Явно НЕТ (инварианты E5):**

- НЕТ автоматического бронирования у туроператора;
- НЕТ автоматической оплаты;
- НЕТ автоматического создания Booking при импорте;
- НЕТ автоматического определения владельца (User) по e-mail/телефону/имени;
- НЕТ фиктивной локальной записи `Tour` при конвертации обращения Tourvisor.

CRM Tourvisor не является авторитетным источником: рабочий процесс остаётся в
Avilona (Tourist / Manager / Admin, чат, документы, уведомления, жизненный цикл).

Ключевые компоненты (для ориентира; точные сигнатуры — в исходниках):
`app/Services/Tourvisor/*` (`TourvisorExportClient`, `TourvisorInquiryImporter`,
`TourvisorInquiryIntake`, `TourvisorWebhookRegistrar`),
`app/Http/Controllers/Api/TourvisorWebhookController.php` + middleware
`VerifyTourvisorWebhookToken` (маршрут `GET /api/webhooks/tourvisor/inquiries/{webhookToken}`,
throttle `tourvisor-webhook`), `app/Jobs/ImportTourvisorInquiry.php`,
`app/Models/IncomingInquiry.php`, `app/Services/IncomingInquiries/*`,
`app/Policies/IncomingInquiryPolicy.php`, `app/Services/Accounts/StaffClientAccounts.php`,
staff-экраны `manager/inquiries/*` (маршруты `/manager/inquiries…`).

### 10.3 Факты провайдера Tourvisor (только подтверждённые)

- Tourvisor — выбранный провайдерский путь для E5.
- Используется существующий аккаунт Avilona в Tourvisor; домен `avilona.ru`
  связан с аккаунтом.
- Модуль: **Standard**. ID модуля **9981450** — публичная, **не секретная**
  конфигурация встраивания.
- Для заявок используется **Export API**; для уведомлений — **WebHook**.
- Живой PoC успешно подтвердил точное поведение Export + webhook (§10.4).
- Коммерческие данные, ранее зафиксированные в
  `docs/E5-tour-search-research-2026-09-23.md` (addendum 2026-09-25: пробный
  период тарифа Standard до 2026-10-04, ориентир бюджета до ~2 000 ₽/мес.,
  окончательное коммерческое решение на тот момент не принято), **не
  обновлялись** в этом slice; цены не пересматривались. Актуальное коммерческое
  решение (продление/оплата тарифа) — действие владельца вне репозитория и
  должно быть подтверждено до production.
- Условия провайдера сверх перечисленного здесь не утверждаются.
- Секреты (`TOURVISOR_EXPORT_API_KEY`, `TOURVISOR_WEBHOOK_TOKEN`) — только в
  server-side `.env`; в репозитории — лишь пустые ключи в `.env.example.generated`;
  в браузер/Blade не попадают.

### 10.4 E5-A2B — запись живого PoC (без секретов и персональных данных)

Живой PoC доказал:

- защищённый Export API-запрос работает;
- реальная live-структура обычной заявки совместима с текущей нормализацией;
- регистрация webhook работает;
- неверный callback-токен отвергается (fail-closed);
- второй синтетический inquiry прошёл полную реальную цепочку;
- создана ровно одна запись IncomingInquiry;
- повтор webhook идемпотентен;
- лишнего второго Export-запроса после состояния imported нет;
- видимость для Manager/Admin подтверждена;
- Tourist получает отказ;
- webhook безопасно удалён;
- туннель после PoC остановлен.

В документацию **не** включены: API-ключ, webhook-токен, полный callback URL,
реальные/синтетические контактные значения. Приватные артефакты PoC:
`C:\Avilona_private\E5\E5-A2B_Live_PoC\` (не в репозитории, не в Project Sources).

### 10.5 E5-A3 — рабочий процесс входящего обращения

У IncomingInquiry есть **бизнес-workflow, независимый от технического состояния
импорта** (`state`: pending/importing/imported/failed/unsupported — техническое;
`workflow_state` — бизнес):

```text
new -> in_progress -> converted
                  \-> closed
```

- явное взятие в работу сотрудником (claim; Manager или Admin);
- Admin может переназначить ответственного (reassign — только Admin); чужой
  менеджер не обрабатывает обращение, взятое коллегой;
- подсказки клиентов (по совпадению данных) — **не** автоматическое владение;
- явный выбор существующего клиента из активных туристов;
- безопасное создание клиента (см. §10.6);
- одно обращение → не более одной Booking (`incoming_inquiries.booking_id` UNIQUE);
- конвертация транзакционна, с блокировкой строки и перепроверкой состояния;
- фиктивный Tour **не** создаётся; `bookings.tour_id` может оставаться null для
  внешнего обращения;
- итоговая цена — подтверждённая менеджером сумма (`bookings.total_price`);
  импортированная цена Tourvisor — только справочная; сумма **не**
  умножается на число пассажиров;
- переиспользуется нативный начальный статус Booking;
- закрытие без бронирования поддержано (close, с причиной);
- происхождение (provenance) сохраняется.

Миграция: `2026_10_01_000000_add_workflow_to_incoming_inquiries_table.php`.

### 10.6 E5-A3.1 — исправление безопасности (plaintext credentials)

Прежний staff-путь создания клиента в Booking: генерировал пароль, хранил его
открытым текстом в `users.temp_password` и отправлял по e-mail. **E5-A3.1 убрал
это активное поведение.** Текущий контракт:

- общий сервис `StaffClientAccounts` (и для обращений, и для ручного оформления);
- случайный пароль (64 символа) нигде не раскрывается; хранится только хеш;
- `temp_password` остаётся `null` для новых аккаунтов; открытый пароль не
  отправляется, не отображается, не логируется;
- явное действие «ссылка установки пароля» — стандартная ссылка сброса Laravel
  (Password broker), только для клиента без подтверждённого e-mail и без входа;
- импортированный/введённый сотрудником e-mail **не** считается подтверждённым
  (`email_verified_at = null`);
- защита от дубликатов e-mail без учёта регистра;
- технические адреса `.invalid` (`temp_<uuid>@no-email.avilona.invalid`) не
  получают внешних писем со ссылкой установки.

Миграция очистки: `2026_10_02_000000_clear_legacy_temp_passwords_from_users_table.php`
(обнуляет накопленные значения `users.temp_password`; колонка остаётся, nullable;
`down()` пустой). **Эта миграция НЕ применена к canonical MySQL.**

### 10.7 E5-A4 — финальное публичное состояние

**HOME:** устаревшая фиктивная форма фильтров удалена; на home — честный CTA на
`/tours`; без имитации сохранения параметров.

**TOURS:** модуль Tourvisor остаётся на `/tours`; один загрузчик (HTTPS); секретов в
браузере нет; публичное пояснение: поиск работает через Tourvisor; цена и
наличие могут измениться; обращение — не бронирование и не оплата; менеджер
проверяет предложение. Страница имеет H1/main (закрывает перенесённый в E5 пункт
P-05 для `/tours`).

**РАСКРЫТИЕ ПЕРСОНАЛЬНЫХ ДАННЫХ:** `/tours` сообщает, что информация, введённая в
модуле Tourvisor, обрабатывается через Tourvisor и затем передаётся Avilona;
страница cookies фиксирует поведение внешнего модуля.

**LEGACY:** публичный Sletat API удалён; неиспользуемый локальный `/api/tours`
поиск удалён; неиспользуемые Sletat service/controller/command/config удалены.
Структуры БД Tour/локального каталога **сохранены**, пока от них зависит нативная
Booking. Более глубокая очистка (Coral / sync / seed / TourOperator) — отложена
(§10.10).

### 10.8 Ручные настройки провайдера и приватность

**Подтверждено владельцем вручную (кабинет Tourvisor → Настройки → Модули):**
«Иконка избранного для туристов» (Favorites icon for tourists) — **ВЫКЛЮЧЕНА (OFF)**.
Ранее наблюдавшееся пересечение Favorites с cookie-баннером решено **настройкой
провайдера, а не CSS приложения**. CSS-обходов для Favorites Tourvisor **не**
добавлять.

**Текущая видимая конфигурация приватности в аккаунте провайдера:** чекбокс
согласия на обработку персональных данных Tourvisor — **OFF**; поля URL политик
согласия — **пусты**. Это **не** принимается молча как финальная production-
конфигурация. Классификация: **`PRIVACY_LEGAL_FACT_REQUIRED` / E6 PRE-PRODUCTION
ACTION.** URL и юридические тексты не выдумываются.

**Неразрешённые факты приватности до production** (решает владелец/юрист; не
реоткрывают реализацию E5 — это pre-production требования):

1. корректная идентификация оператора/провайдера Tourvisor для публичного показа;
2. корректный URL политики конфиденциальности провайдера, если требуется;
3. какие cookies/хранилища реально использует встроенный модуль;
4. нужен ли addendum к существующей политике/согласию Avilona на персональные
   данные для потока Tourvisor;
5. семантика хранения данных (retention) у Tourvisor;
6. должен ли модуль Tourvisor загружаться только после согласия на cookies;
7. корректный URL для поля «согласие на обработку персональных данных» в Tourvisor;
8. корректный URL для поля политики конфиденциальности в Tourvisor;
9. нужно ли включить чекбокс согласия Tourvisor до production.

Юридических выводов без проверенных фактов не делается.

### 10.9 Тестовый baseline E5

**1393 tests / 9759 assertions, 0 failures, 0 errors** (SQLite `:memory:`;
canonical MySQL тестами не затрагивается). Одна PHPUnit deprecation — XML-схема
`phpunit.xml` (подтверждено выводом PHPUnit), функциональным сбоем не является.
Ход: E5-A3 → 1383 / 9682 → E5-A3.1/E5-A4 → 1393 / 9759.

### 10.10 Non-blocking backlog (не блокеры E5)

Проверено на `c56e3306`; решённое не переносится:

- **Остаточные legacy-структуры:** `CoralTravelService` / `app/Services/TourOperators/*`,
  sync/seed-команды (`SyncToursCommand`, `UpdateToursCommand`, `SeedTourOperatorsCommand`),
  `TourOperator` — всё ещё существует; более глубокая очистка отложена.
- **`Tour::scopeSearch`** (`app/Models/Tour.php`) — неиспользуемый scope, всё ещё существует.
- **P-13** — contextual accessible names для responsive table wrappers (актуален).
- **CAPTCHA** — остаточное ограничение визуальной image-CAPTCHA для assistive
  technology (актуально, не решено).
- **P-10** — косметическая/внутренняя плотность таблиц (info-only).
- **Tourist «В работе»** — терминологическая консистентность (итоговая формулировка
  по-прежнему не выбрана; актуально).
- **`/manager/knowledge`** — redirect/alias-гигиена (route `/manager/knowledge`
  всё ещё существует как редирект; безвредно).

Решено и больше не переносится: P-05 для `/tours` (H1/main — E5-A4); временное
tour-search решение (заменено).

### 10.11 После E5, до E6 (утверждённый порядок)

```text
E5 documentation closure (этот slice)
  -> свежий Project Sources
  -> Screenshot Audit Pack
  -> независимый полный аудит Astra / ChatGPT Work
  -> утверждённые исправления по аудиту (если есть)
  -> E6 production / operations
```

> **ИСТОРИЧЕСКИЙ блок** (порядок, утверждённый в E5 closure). Screenshot Audit Pack выполнен, независимый анализ Astra получен, принято архитектурное решение E5.5 (§10.12). Актуальный порядок работ — `docs/roadmap.md` §A9.

Объём независимого аудита (не выполняется в этом slice): architecture; security;
performance; database; queries; maintainability; technical debt; modernization;
UX; accessibility; SEO; public structure; функции для добавления/удаления;
Tourist workflow; Manager workflow; Admin workflow; operations; design.

### 10.12 E5.5 — Agency Operations Automation (AOA): справка

Статус E5.5 — 🟢 **ACTIVE**; **канонические** статус, одобренные решения владельца
(доступ Manager/Admin, назначение и переназначение обращений, финансовые правила),
implementation gaps, план AOA-01…AOA-18, статус AO-находок и NEXT ведутся **только** в
[`docs/roadmap.md`](roadmap.md) (Part A). Техническая архитектура и инварианты —
[`docs/E5.5-agency-operations-automation-architecture-2026-10-19.md`](E5.5-agency-operations-automation-architecture-2026-10-19.md)
(справочный документ, не roadmap). E5 остаётся ✅ CLOSED и не переоткрывается.

Кратко (подробности — только по ссылкам выше): `IncomingInquiry` остаётся техническим
приёмом Tourvisor и provenance; планируется независимая от провайдера бизнес-сущность
`Inquiry`, отдельный домен `OperatorBooking`, раздельные ledger'ы — **ничего из этого
не реализовано**. Реализовано в рамках E5.5 только: архитектурный checkpoint E5.5-A0
(docs) и малые исправления AO-FIX-01…06 (см. roadmap §A7). *(Историческая формулировка периода E5.5-старта; актуальный статус AOA-01…05 — `roadmap.md` §A1/§A10.C, актуальная инфраструктура — §13.)* Production остаётся на REG.RU; Timeweb предзаказан, не
production; canonical MySQL не затрагивается.
## 11. Запреты без отдельного operational plan

- `composer update`, `npm update`, `npm audit fix`;
- migrations/seed/import/reset/refresh/wipe;
- direct writes to canonical MySQL;
- PHPUnit against canonical MySQL;
- `legacy:import-v4 --execute`;
- real RSS/provider/email/SMS/Telegram external calls;
- deletion of recovery/rollback artifacts;
- destructive Git operations;
- broad refactor mixed with functional/DB/docs/dependency work.

## 12. E6 — финальный production / operations stage (чеклист)

⬜ **PENDING.** E6 начинается только после: E5 documentation closure → свежий
Project Sources → Screenshot Audit Pack → независимый полный аудит → утверждённые
исправления по аудиту → реализованные слайсы E5.5, одобренные владельцем (`docs/roadmap.md` §A6) → AOA-18 QA → финальный независимый аудит. Закрытие E5 ≠ production-ready.

### 12.1 Production platform

- *(обновление 2026-11-15)* целевая площадка — общий AdminVPS `web-prod-01` под управлением инфраструктурной команды (§13; прежний пункт про Timeweb — исторический);
- bootstrap Ubuntu-сервера;
- SSH hardening; firewall;
- Nginx; PHP-FPM; СУБД; TLS;
- права на storage; deployment user;
- backups; logging/rotation; monitoring.

### 12.2 Runtime / dependency refresh (явное требование владельца проекта)

**Перед финальным production-релизом — ОТДЕЛЬНЫЙ guarded modernization pass:**
проверить и, где уместно, обновить НЕОБХОДИМЫЕ системные/прикладные компоненты до
последних **СТАБИЛЬНЫХ ПОДДЕРЖИВАЕМЫХ** версий, совместимых с проектом.

Аудит минимум: пакеты ОС; PHP; Composer; Laravel / PHP-зависимости; Node.js; npm;
frontend-зависимости; сервер БД; Nginx; любые queue/scheduler/runtime-сервисы,
которые реально используются.

«Latest» **не** означает слепой major-upgrade. Требования:

- поддерживаемые stable-релизы;
- сначала совместимость;
- обзор release notes / breaking changes;
- один контролируемый слой за раз;
- полные тесты после соответствующих изменений;
- путь отката (rollback);
- dependency modernization отделена от функциональной работы.

В этом (E5 closure) docs-slice зависимости **не** обновлялись.

### 12.3 Production migrations

- применять все pending E5-миграции только по guarded production-плану миграций
  (`2026_09_26_000000_create_incoming_inquiries_table`,
  `2026_10_01_000000_add_workflow_to_incoming_inquiries_table`,
  `2026_10_02_000000_clear_legacy_temp_passwords_from_users_table`); фактический
  применённый статус на canonical MySQL сверить с таблицей `migrations`
  (известно: `2026_10_01…` и `2026_10_02…` НЕ применены);
- перед миграцией очистки `temp_password` — аудит legacy-пользователей;
- решить вопрос об инвалидации старых «принудительных» паролей до применения.

### 12.4 Tourvisor (production)

- настроить production-секреты (`TOURVISOR_EXPORT_API_KEY`, `TOURVISOR_WEBHOOK_TOKEN`);
- настроить webhook на production-домен; проверить Export API;
- Favorites — OFF (подтверждено, перепроверить);
- решить privacy/consent-настройки провайдера (§10.8);
- подтвердить коммерческий тариф/продление (§10.3);
- production-domain smoke Tourvisor.

### 12.5 Production-domain smoke (перепроверить)

Поиск Tourvisor; Санкт-Петербург / Москва; запросы провайдера в Firefox;
предупреждение провайдера Yandex Maps; поведение отложенного loader'а;
мобильный fullscreen; dropdown на узком desktop; отправка заявки; webhook;
импорт и workflow сотрудников Avilona.

### 12.6 Security / ops

`APP_ENV` / `APP_DEBUG`; HTTPS; trusted proxies / `X-Forwarded-Proto`; security
headers / CSP (по необходимости); mail; cron/scheduler; RSS scheduling; backups;
restore test; безопасность логов; права файлов/storage.

### 12.7 Business

~~Решить `PENDING_BUSINESS_DECISION_OPENING_HOURS` (§9A)~~ — решено владельцем 2026-11-22 (NOV-PUBLIC-OFFICE-01, `59d9c229`); подтвердить формулировку на развёрнутом сайте при приёмке E6.

## 13. Инфраструктура / хостинг — текущее состояние

**Актуально на 2026-11-20 (OWNER_CONSOLE — со слов владельца по дословным выводам консоли; независимо не проверено; детали — [`NOV-PUBLIC-03B-B52`](NOV-PUBLIC-03B-B52-stage-backup-restore-checkpoint-2026-11-20.md), статусы — `roadmap.md`):** P5, P7, P8 — CLOSED/PASS (не повторять); B5.2-BK-1/2/3 — PASS; BK-4A — STOP (причина: `set -C` + заранее созданный пустой файл вывода); BK4A-D1 и BK4A-D2 — PASS (пустой файл удалён, каталог сохранён и пуст). **Валидного дампа `avilona_stage` нет; новый `mysqldump` НЕ одобрен до проверки полной исправленной команды; передача дампа и локальное восстановление — не выполнены; миграции B5.2, публичная активация и финансовые операции — NO-GO.** Тикет `880372` — restore не подтверждён; R-V2, R-V3, R-V6 (частичный DDL) — OPEN. Git: до docs-коммита local = tracking = origin = `801746f1…` (OWNER_CONSOLE); хэш нового documentation commit и новый набор Project Sources — ещё не созданы.

**Актуально на 2026-11-21 (OWNER_REPORTED / INFRASTRUCTURE_REPORT — со слов владельца и инфраструктурного чата; независимо не проверено; детали — [`NOV-PUBLIC-03B-B52` §11](NOV-PUBLIC-03B-B52-stage-backup-restore-checkpoint-2026-11-20.md), статусы — `roadmap.md`; абзац 2026-11-20 выше — исторический):** операции на VPS **временно приостановлены**. BK-4A — OPEN / BLOCKED / TEMPORARILY PAUSED; валидного дампа Stage нет; выполнение R2-EVIDENCE и любая новая попытка бэкапа — NOT_AUTHORIZED; B1–B4 открыты (B3/B4 окончательно не одобрены); единственная разрешённая preflight-проверка B1/B2 завершилась `PREFLIGHT=STOP`, разрешение израсходовано, повтор и обход привилегий не разрешены (политика sudo не выведена, вывод о причине сделан не был). Сценарий BK-4A Revision 2 принят инфраструктурным ревью условно (R2 — OPEN/BLOCKER), на VPS не запускался. Тикет `880372`: провайдер сообщает об активных автоматических бэкапах и снимке от 2026-11-15 (полный диск) — это только доступность бэкапа, **восстановление не продемонстрировано**; RPO/RTO/согласованность не установлены; владелец отказался от доп. VPS и платного тестового восстановления (это не принятие остаточных рисков). Пустота `avilona_stage` — историческое сообщение, актуального подтверждения нет. SCP/изолированное восстановление и migration-доказательства на VPS — NOT_DONE; R-V2, R-V3, R-V6 — OPEN; публичная активация и финансовые операции — NO-GO. Пока инфраструктура на паузе, предлагается локальный порядок (только подготовка, не разрешение на deploy): уточнение режима работы и условий посещения офиса → юридические документы → решения D-1…D-7/O-1…O-8 → офлайн SEO и сверка исторических URL без выдуманных редиректов → локальный контракт trusted proxies → отдельное планирование восстановления при частичном DDL; AOA-06…18 не начинаются; подробности — `roadmap.md` §A10.O.

**Актуально на 2026-11-15 (со слов владельца / инфраструктурного чата; независимо не проверено; подробности и запреты — `roadmap.md` §A10.I):** хостинг REG.RU **не продлевается**; публичный сайт планируется на **общем AdminVPS `web-prod-01`** (Hokki-Garant, Avilona, Teacher Portal), управляемом центральной командой: Ubuntu 26.04.1 LTS, Nginx 1.28.3, PHP 8.5.4, Composer 2.9.5, MySQL 8.4.13, 4 vCPU / 8 GB / 80 GB NVMe. Подготовлены пользователь `avilonaapp`, `/var/www/avilona/{releases,shared}`, изолированный PHP-FPM pool, localhost-only Nginx preview на порту 8081 и **пустая** БД `avilona_stage`. **MySQL для Avilona не мигрирован, Laravel не развёрнут.** Дата-центр — Москва (со слов владельца, не подтверждено). Backup-тикет `880372` — статус **не проверен**. Любые действия на VPS — только через явную координацию и разрешение; здесь доступа к VPS нет.

*Ниже — ИСТОРИЧЕСКАЯ запись (до 2026-11-15):*

- **Текущий production-хостинг оставался: REG.RU.** Миграции production не было.
- **Сервер Timeweb Cloud заказан (предзаказ): `web-prod-spb-01`** —
  2 vCPU, 4 GB RAM, 50 GB NVMe, Санкт-Петербург. Состояние: **PREORDERED / ожидание
  мощностей провайдера**. Это **НЕ production** (актуальный статус предзаказа — не указан; владельцу подтвердить).
- Владелец создал отдельный SSH-публичный ключ для этого будущего сервера.
  Пути к приватным ключам и секреты в документацию репозитория **не** записываются.
- **DNS не менялся; домены остаются у REG.RU.**
