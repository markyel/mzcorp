<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| --------------------------------------------------------------------------
| MyLift scheduled tasks
| --------------------------------------------------------------------------
*/

// Foundation §1: «Старт — polling каждые 1-2 минуты».
//
// Входящие — каждую минуту, отправленные — раз в шесть минут. Раньше оба
// ящика синхронизировались вместе каждые две минуты, и этого едва хватало:
// один проход — 13 ящиков × 2 папки × ~17 с ≈ 440 с работы, а на четырёх
// воркерах это почти две минуты. Письмо ждало очереди дольше, чем самого
// IMAP. «Отправленные» такой спешки не требуют — их пишем мы сами, и в
// списке они появляются сразу из базы.
Schedule::command('mail:sync --folder=inbox')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

Schedule::command('mail:sync --folder=sent')
    ->cron('*/6 * * * *')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Зеркало истории личных ящиков менеджеров (MailHistoryMirrorService): письма
// пользовательских папок Яндекса, которых конвейер не видит (фильтры сервера,
// ручной перенос), заводятся шапками — тело при открытии. Первичный проход по
// миллиону писем делается вручную командой без лимитов; здесь — поддержка.
Schedule::command('mail:history-mirror --seconds=120 --budget=3000')
    ->everyTenMinutes()
    ->withoutOverlapping(60)
    ->onOneServer()
    ->runInBackground();

// Phase 1.10 (Foundation §5.4): возобновление paused-заявок чьи
// paused_until <= now(). Один раз утром — оператор увидит «оттаявшие»
// заявки в начале рабочего дня.
Schedule::command('requests:resume-paused')
    ->dailyAt('06:00')
    ->onOneServer();

// Phase 1.11 (Foundation §5.3): денормализованный sweep `attention_level`
// для overdue-подсветки в Pool. Каждые 15 минут — компромисс между
// точностью и нагрузкой; для просрочек в часах/днях этого достаточно.
Schedule::command('requests:check-attention')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Foundation Фаза 2: применение запланированных отсутствий — open
// активные заявки коллегам в момент наступления unavailable_from
// (если РОП поставил флаг auto_delegate). Hourly даёт max 1 час
// отставания от момента «с».
Schedule::command('users:apply-planned-unavailability')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Симметрично: снять делегации у менеджеров, вернувшихся ПО ВРЕМЕНИ
// (unavailable_until истёк). Раньше делегации закрывались только ручным
// markAvailable («Сделать доступным») — если дата отсутствия просто прошла,
// делегации коллегам зависали (кейс Румянцев: 194 висячих). Hourly.
Schedule::command('users:revoke-returned-delegations')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Recovery нераспределённых заявок. Если в окне деплоя AssignmentService
// pipeline persist() упал между сохранением items и autoAssign'ом — Request
// остаётся Pending+unassigned, в пулах не виден. Hourly прогон находит такие
// зомби и: (a) запускает autoAssign если items есть, (b) закрывает как
// ParserNoContent если пусто >2ч. См. RequestsRecoverUnassignedCommand.
Schedule::command('requests:recover-unassigned')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

// Регулярный pull MDB-каталога с public URL (mylift.ru/getxfile.php).
// С 23.12.2026 — каждый час (решение заказчика; раньше каждые 4 часа с 11:00 MSK):
// новая позиция из 1С доходит за час, а не за четыре.
// Команда сама HEAD-checks Last-Modified + SHA-256 — при unchanged-snapshot
// выходит rapid'но без import'а, не нагружает БД на каждый прогон.
Schedule::command('catalog:sync-from-url')
    ->hourly()
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Embeddings новых/изменившихся каталожных позиций. Инкрементально —
// проверяет hash против catalog_item_embeddings и эмбеддит только дельту.
// Запускаем через 5 минут после каждого (ежечасного) catalog:sync-from-url,
// чтобы только что импортированные SKU оказывались в vector-индексе.
// Без этого vector-поиск на свежих позициях не работает (см. 2026-05-21
// кейс M33763: добавлен вчера, embedding ОТСУТСТВУЕТ, найти можно было
// только через code/trgm, не через семантику).
Schedule::command('catalog:embed')
    ->hourlyAt(5)
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Phase 4: ежедневно в 07:00 проверяем просроченные счета. По истечении
// expires_at счёт → expired, Request возвращается в AwaitingInvoice
// (если у него нет других pending invoices — для re-issue). См.
// InvoicesCheckExpiryCommand + Services/Invoices/InvoiceService::expire.
Schedule::command('invoices:check-expiry')
    ->dailyAt('07:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer();

// Self-healing: добить boost для AiDecision'ов, чьи OutboundQuote
// успешно сматчили позиции, но boost не сработал (race-condition с
// recordSuggestion, OpenAI-fail во время ParseOutboundQuoteJob и т.п.).
// См. App\Console\Commands\QuotesReboostStuckDecisionsCommand —
// кейс M-2026-1558.
Schedule::command('quotes:reboost-stuck-decisions --apply --limit=50')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Self-healing: переразбор упавших исходящих КП/счетов. Кейс 15.06.2026:
// OpenAI insufficient_quota (429) уронил серию счетов (6190/6191/6192/6195/
// 6198…) — OutboundQuote'ы зависли в status=failed навсегда, счета не попали
// в /dashboard/invoices. Команда повторно дёргает ParseOutboundQuoteJob, когда
// квота восстановилась. Сама пропускает прогон, если circuit-breaker открыт;
// троттлинг/age-window/attempt-cap — в config('services.quotes.reparse_failed').
// См. App\Console\Commands\QuotesReparseFailedCommand.
Schedule::command('quotes:reparse-failed --apply')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Маршруты к OpenAI: бесплатный опрос в журнал доступности — запросы идут по живым, самый быстрый первым
// (ТЗ 12.11.2026, см. App\Services\AI\OpenAIRouteJournal). Журнал старше 45 минут — очередь по конфигу.
Schedule::command('llm:probe-routes')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Формулировки клиентов к карточкам каталога (подбор по названию): новые подтверждённые позиции — в словарь.
Schedule::command('catalog:client-phrases-sync')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Обозначения карточек каталога для подбора: загрузка каталога обновляет изменившиеся сама, ночью — сверка всего каталога.
Schedule::command('catalog:terms-sync')
    ->dailyAt('04:40')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Точность автоподбора карточек против КП по неделям — «Аудит матчинга».
Schedule::command('catalog:match-quality')
    ->dailyAt('05:10')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Справочник опознания деталей учится на письмах-уточнениях менеджеров (вопрос в 3 письмах — подсказка).
Schedule::command('identification:learn')
    ->dailyAt('04:40')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Цели новых вопросов справочника (какие данные вопрос должен дать) — после обучения.
Schedule::command('identification:goals')
    ->dailyAt('05:40')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Что для опознания у непривязанных позиций открытых заявок уже есть — «✓ получено / ❔ нужно» в карточке.
Schedule::command('identification:assess')
    ->everyTwoMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Картина заявки поддерживается по событиям; ночью — досборка пропустивших событие и картин старой версии.
Schedule::command('requests:picture --stale')
    ->dailyAt('03:20')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Сверка тени и боевой картины с реальностью: утром — снимок «чей ход», следом — реальность по снимкам с закрытым окном.
// См. ShadowRealityCheck, итог — requests:shadow-check.
Schedule::command('requests:shadow-check --snapshot')
    ->dailyAt('08:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();
Schedule::command('requests:shadow-check --resolve')
    ->dailyAt('08:40')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// «Мой план»: шаги по открытым заявкам пересчитываются по событиям (картина), а раз в час — по прошедшим дням
// («ждать клиента» становится «напомнить»).
Schedule::command('plan:refresh')
    ->hourlyAt(10)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Баланс RouterAI: на нуле все задачи ИИ уходили в OpenAI (18.11 и 23.11.2026) — предупреждаем заранее.
Schedule::command('llm:routerai-balance')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Self-healing: подобрать письма, у которых категоризатор упал
// (OpenAI 503/timeout / invalid JSON). Без этого письмо застревает
// без category и не превращается в Request — кейс 25.05.2026 #3681.
// Limit=50 покрывает обычный пик после простоя OpenAI;
// идемпотентно по categorized_at IS NULL.
Schedule::command('mail:categorize --all --limit=50 --include-orphans')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Self-healing: повторная привязка inbound reply'ев, которые в момент
// route() оказались без parent'а (parent застрял в категоризации).
// Кейс 25.05 #3684: пришёл «Re: 901» когда «901» #3681 ещё не имел
// related_request_id из-за упавшей категоризации → linker fallback
// «from_email_open_request» приклеил reply к ЧУЖОЙ открытой заявке.
// Команда берёт категоризованные reply'и без request_id с in_reply_to
// или references и повторяет tryLink — на этот раз parent уже обработан
// предыдущим mail:categorize, level-1 матчит корректно.
Schedule::command('mail:relink-deferred --limit=50')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Self-healing (исходящий близнец предыдущего): перепривязать ИСХОДЯЩИЕ письма
// со счётом/КП, зависшие без заявки из-за гонки отложенной привязки (счёт ушёл
// раньше, чем родитель треда получил related_request_id — кейс 6197). Линкует
// только по детерминированным заголовкам/коду (без fuzzy L4) и дёргает разбор
// → Invoice. Что НЕ перепривязалось (родителя нет в БД) — оператор разбирает
// руками на /dashboard/invoices/unlinked. См. MailRelinkDeferredOutboundCommand.
Schedule::command('mail:relink-deferred-outbound --apply --limit=50')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Self-healing: backfill пропущенных IMAP APPEND в личные ящики менеджеров.
// DeliverToManagerInboxJob иногда теряется (queue:restart в-флайт, worker
// crash, manual processIfRequest пропускающий auto-assign-chain). Каждые
// 30 минут команда находит активные Request без artifact'а inbox_delivery
// и вызывает MailDeliverToManagerService::deliver напрямую. Идемпотентно.
Schedule::command('mail:backfill-manager-deliveries --apply')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Email-дайджест ответов по support-тикетам: письма не уходят на каждый
// комментарий (кейс тикета #70 — 3 почти одинаковых письма за 15 минут),
// а копятся (emailed_at IS NULL) и раз в прогон уходят одним письмом на
// пачку, после «тихого окна» support.digest_quiet_minutes (по умолч. 5 мин).
// In-app уведомления (bell, жирный в «Моих обращениях») — по-прежнему сразу.
Schedule::command('support:email-pending-replies')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Phase 6: автоматические уведомления клиенту (clarification reminder /
// quote followup / invoice expiring soon / invoice expired). Каждый тип
// проверяет is_enabled — по умолчанию все выключены, admin включает через
// UI Admin/Notifications. Cron работает раз в час — обновляет статус
// заявок, ничего не шлёт без явного включения.
Schedule::command('notifications:dispatch-client')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Авто-закрытие заявок по молчанию клиента (уточнение / КП / счёт). Пороги
// (календарные дни) — в настройках auto_close.*_days, 0 = выкл. Раз в сутки,
// после ежечасных напоминаний (ремайндеры идут раньше закрытия). Закрывает
// через systemCloseLost с причиной no_client_response_to_* / invoice_unpaid;
// восстановление — ручное «↻ Реанимировать». См. RequestsAutoCloseInactiveCommand.
Schedule::command('requests:auto-close-inactive')
    ->dailyAt('08:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// LLM-переоценка застрявших заявок (менеджерские статусы, тишина ≥ N дн): если
// ход за клиентом — перевод в waiting-on-client → дальше auto-close по таймауту.
// Раньше auto-close (07:30) — чтобы переоценённые попадали в тот же цикл закрытия.
// См. RequestsReassessStalledCommand + RequestStatusReassessor.
Schedule::command('requests:reassess-stalled --apply')
    ->dailyAt('07:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Еженедельные персональные отчёты менеджеров: генерация за ПРОШЛУЮ неделю
// (пн–вс) + рассылка на почту менеджеров. Понедельник 08:00 МСК. Отчёт —
// замороженный снимок метрик (weekly_reports.data), доступен в
// /dashboard/reports/weekly (менеджер — свои, РОП/директор — все).
// См. GenerateWeeklyReportsCommand + WeeklyManagerReportService.
Schedule::command('reports:weekly-generate --send')
    ->weeklyOn(1, '08:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Высвобождение хранилища: обнуление raw_source (сырой RFC822, ~464 КБ/письмо)
// у писем ЗАКРЫТЫХ заявок, не-заявок (irrelevant) и писем без заявки старше 3 дней. raw_source
// открытых заявок сохраняется. email_messages раздувалась до 16 ГБ (94% БД) —
// это бесконечный рост; крон ограничивает его по мере закрытия заявок.
// autovacuum переиспользует освобождённое место. См. MailPruneRawSourceCommand.
Schedule::command('mail:prune-raw-source --apply --days=3')
    ->dailyAt('04:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// IQOT (анализ цен конкурентов): новые позиции отправляем ТОЛЬКО в рабочее окно
// 8–18 MSK, каждые 2 часа → 6 заходов/день (8,10,12,14,16,18). За один заход
// уходит порция = daily_limit / runs_per_day (см. IqotDispatchService) — лимит
// не тратится сразу. No-op, если iqot.enabled выключено или ключ не задан.
// ВАЖНО: число заходов должно совпадать с настройкой iqot.runs_per_day (=6).
Schedule::command('iqot:dispatch')
    ->cron('0 8-18/2 * * *')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// IQOT: сайты-близнецы — пары сайтов с одинаковыми ценами в подсказки (объединяют руками на странице «Сайты-близнецы»).
Schedule::command('iqot:seller-twins')
    ->dailyAt('07:40')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Чем кончились советы «следующий шаг» — и очередь кураторов на день из них (StepOutcomeService, PictureReviewQueue).
Schedule::command('plan:step-outcomes --show=0')
    ->dailyAt('07:35')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();
Schedule::command('picture:review-queue')
    ->dailyAt('07:55')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Аналитика «Потери без КП»: разбор заявок, закрытых потерей без КП и 1С, за 30 дней (правки руководителя остаются).
Schedule::command('analytics:losses --days=30')
    ->dailyAt('07:50')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// IQOT: мониторинг цен «Гибрид» — «К актуализации» (с OEM) на мониторинг, цены к нам.
// IQOT просит забирать цены не чаще раза в час. No-op, если iqot.mode ≠ monitoring.
Schedule::command('iqot:monitoring')
    ->hourlyAt(20)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// IQOT: smart-поллинг submissions (только те, у кого X-Next-Check-After прошёл)
// + раскладка готовых отчётов по позициям каталога. Ежечасно.
Schedule::command('iqot:poll')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// IQOT: ежедневное обновление курсов валют (USD/EUR/CNY) из ЦБ РФ для
// конвертации инвалютных офферов в рубли. ЦБ публикует курс на текущую дату
// накануне вечером — берём утром (07:30 MSK). Уважает тумблер
// iqot.fx_auto_update (выключив, оператор пинит ручные курсы). No-op без сети
// — старые значения сохраняются. См. IqotUpdateFxRatesCommand.
Schedule::command('iqot:update-fx-rates')
    ->dailyAt('07:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Автоповтор писем, не ушедших из-за недоступного SMTP (сбой smtp.yandex.ru
// 2026-10-11). Расписание попыток — на черновике (OutgoingSendRetryService),
// здесь только ставим наступившие в очередь.
// Доступность SMTP ящиков знаем заранее: «Отправить» не ждёт минуту таймаута,
// а при недоступном Яндексе письмо сразу идёт резервным каналом.
Schedule::command('mail:smtp-health')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

Schedule::command('mail:send-queued')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Foundation §7.2: догоняющая классификация интента входящих, пролетевших в
// окно сбоя AI (OpenAI 429/quota). Каждые 15 минут — транзиентные сбои
// само-залечиваются, заявка не зависает в Quoted при ответе «на согласовании»
// и т.п. См. MailClassifyIntentPendingCommand (только свежие, без бэкфилла).
Schedule::command('mail:classify-intent-pending')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Фаза 4.3: плановый перезапрос цен по мониторингам, у которых подошёл срок.
// Раз в час, а не раз в сутки: кнопка «Запросить сейчас» в разделе «Снабжение»
// ставит next_due_at в прошлое и ждёт ближайшего прогона.
Schedule::command('procurement:price-monitors')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Фаза 3.5: авто-напоминания поставщикам по открытым RFQ без ответа.
// Раз в день утром — поставщик увидит нудж в начале рабочего дня; интервал и
// лимит напоминаний — config services.suppliers.reminder.* (no-op при enabled=false).
Schedule::command('suppliers:remind')
    ->dailyAt('09:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Прунинг heartbeat-присутствия (раздел «Использование системы»): удаление
// строк user_activity_minutes старше года. Таблица узкая, но без прунинга
// растёт бесконечно. См. PruneUserActivityMinutesCommand.
Schedule::command('usage:prune-activity-minutes --days=365')
    ->dailyAt('05:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Self-healing: догоняющий детект исходящих КП/счетов, пропущенных из-за
// гонки «КП ушёл из почтового клиента раньше создания заявки» — детектор
// гейтится на related_request_id, а на момент синка заявки ещё не было.
// Ежечасно по свежему окну (заявка ещё открыта, статус занижен).
// Идемпотентно (NOT EXISTS ai_decision). См. QuotesDetectMissedOutboundCommand.
Schedule::command('quotes:detect-missed-outbound --apply --days=3')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Сторож очередей: невзятая задача ждёт дольше порога (config queue.watchdog)
// → warning в лог + bell/mail админам. Инцидент 2026-09-08: очередь default
// (маршрутизация писем в папки менеджеров, доставка, парсинг) стояла 1.5 часа.
Schedule::command('queue:watchdog')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Реклама по складу: выключить объявления позиций, которых не стало в наличии,
// и вернуть те, что вернулись. Ежечасно — остаток меняется импортом пару раз в
// сутки, час отставания погоды не делает. Прогон уважает выключатель раздела
// («direct.sync_enabled») и по умолчанию только предлагает: автомат в рекламном
// кабинете тратит деньги, поэтому заводится осторожно. См. DirectSyncService.
Schedule::command('direct:sync')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Досылка полного КП по заявкам с частичным. Цены на отложенные позиции
// приходят из 1С в течение дня, поэтому смотрим раз в час: как только цена
// появилась у всех — клиент получает полное предложение сразу, а по частям
// дополняем не чаще раза в два дня (решение заказчика 23.09.2026).
Schedule::command('quotes:complete-partial')
    ->hourlyAt(35)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// «Частичное КП»: страховочный пересчёт «КП отправлено» ↔ «Частичное КП» — строки КП и позиции меняются и в обход
// событий (перематч, правки каталога), MZ2026-01220 (20.11.2026). Перед напоминанием о ценах.
Schedule::command('requests:sync-quote-coverage')
    ->hourlyAt(33)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// «Частичное КП», этап 3: у позиции без КП появилась цена (1С / ответ поставщика) — менеджеру «можно дослать КП».
Schedule::command('quotes:partial-price-ready')
    ->hourlyAt(37)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Строки КП/счетов с M-артикулом, чья карточка пришла в каталог после разбора документа, — карточку строке, КП —
// карточку позиции (иначе позиция навсегда на старой карточке, MZ2026-03007).
Schedule::command('quotes:link-new-cards')
    ->hourlyAt(35)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Сторож цены «закупка + наценка»: документы со строками на неактуальной цене
// каталога ждут импорта из 1С и перепроверяются здесь (CostPlusPriceGuard).
Schedule::command('quotes:cost-plus-recheck')
    ->hourlyAt(40)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Разрезы статистики Директа: что принесло показы — наши фразы или подбор
// Яндекса, и по каким реальным запросам пришли люди. Живой счётчик кампании
// этого не говорит, а сервис отчётов отстаёт на часы и уточняет данные задним
// числом, поэтому тянем каждый час и переписываем окно целиком.
Schedule::command('direct:stats')
    ->hourlyAt(20)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Метрика: визиты и цели по кампаниям Директа — наши и агентские в одном
// счётчике, поэтому сравнивать их можно по одним и тем же целям. Отчёт
// уточняется задним числом, окно переписывается целиком.
Schedule::command('metrika:pull')
    ->hourlyAt(35)
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Разбор поисковых запросов моделью: автотаргетинг приводит чужой мир (блоки
// питания, поручни для ванной), и правилами это не отсечь — «поручень» есть и
// у нас. Раз в день; минус-фразы применяются сами только если в разделе
// включён автоматический режим, иначе ждут кнопки.
Schedule::command('direct:negatives')
    ->dailyAt('07:40')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Реквизиты покупателя из наших же исходящих КП и счетов: ИНН и название в
// PDF есть всегда, и по ним клиент опознаётся — заявка привязывается к
// организации, а та к своей скидке. Команда существовала, но стояла без
// расписания, и к 21.09.2026 накопилось 12 690 неразобранных документов:
// постоянные клиенты с двумя выписанными счетами числились неизвестными, и
// авто-КП давало им розницу. Раз в час, по свежим документам.
Schedule::command('clients:extract-requisites --apply --limit=200')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Реестр «Клиенты» из переписки: контакт заводится по адресу заявки, даже если
// организацию опознать нечем. КП покупательского ИНН не содержит (он только в
// счёте), поэтому по клиентам, которым мы слали лишь КП, реквизитов нет — но
// человек с именем и почтой в реестре быть обязан, иначе менеджер не может
// привязать его к организации руками. Раз в сутки ночью.
Schedule::command('clients:backfill --apply')
    ->dailyAt('04:30')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Сверка реестра клиентов с ЕГРЮЛ/ЕГРИП (DaData). Новые организации из
// документов сверяются сразу при разборе; ночной прогон догоняет те, что
// заведены, пока реестр не отвечал, и раз в 30 дней обновляет остальные —
// ликвидации и смена адреса видны отсюда. После бэкфилла, чтобы сверить и то,
// что он завёл этой ночью. Лимит DaData — 10 000 в сутки, реестр — ~1 000.
Schedule::command('clients:registry-sync --limit=1500')
    ->dailyAt('05:00')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Снимок решения авто-КП по свежим заявкам. Пока выдача холостая, это
// единственный способ честно измерить правило: цена, скидка и набор проверок
// фиксируются такими, какими были в момент заявки, и через неделю не
// пересчитываются задним числом. Каждые 15 минут, догоняя окно в трое суток.
Schedule::command('auto-quote:snapshot --hours=72')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Лента новостей отрасли держит только 30 последних новостей (4–5 дней) —
// копим у себя, чтобы недельный дайджест видел всю неделю.
Schedule::command('media:news-fetch')
    ->everyThreeHours()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Медиаплан: темам с регулярностью раз в сутки пишутся черновики, и там, где
// канал разрешил автопубликацию, материал сразу уходит на площадку. Утро
// рабочего дня: если материал лёг в «Черновик», у маркетинга есть день, чтобы
// его выпустить руками. См. MediaAutopilotService.
Schedule::command('media:autopilot')
    ->dailyAt((string) config('services.marketing.autopilot_at', '09:15'))
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Посты на дату («Согласовано» + дата публикации): выходят в этот день с planned_at, потом каждый час до вечера —
// на случай сбоя площадки (опубликованный повторно не отправляется). См. MediaPublishPlannedCommand.
Schedule::command('media:publish-planned')
    ->hourlyAt(0)
    ->between((string) config('services.marketing.planned_at', '11:00'), \App\Services\Marketing\MediaAutopilotService::retryUntil())
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Автопубликация, не ушедшая утром из-за связи с площадкой (27.10: Telegram с
// сервера не отвечал), повторяется каждый час до вечера. Очередь пуста — команда
// ничего не делает. См. MediaAutopilotService::retryFailed.
Schedule::command('media:autopilot --retry')
    ->hourlyAt(45)
    ->between((string) config('services.marketing.autopilot_at', '09:15'), \App\Services\Marketing\MediaAutopilotService::retryUntil())
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Сообщения клиентов в Telegram/MAX, которые менеджер не открыл за 10 минут, —
// одним письмом-сводкой, не чаще раза в 15 минут. Сразу менеджер видит тост в
// mzCorp (сигнал почты). См. BotChatDigestService.
Schedule::command('bot:chat-digest')
    ->everyTwoMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// «Результаты» раздела QuoteParts: доля позиций прайса с актуальной ценой — снимок раз в сутки после последней
// загрузки каталога (PriceDynamicsService).
Schedule::command('catalog:price-metrics-snapshot')
    ->dailyAt('23:55')
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Живой чат с клиентом бота: тишина вышла — чат обратно боту, клиенту — что разговор закончен (BotLiveChatService).
Schedule::command('bot:release-idle-chats')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Бот спросил «новая заявка или к этой?», клиент не ответил — сообщение уходит менеджеру заявки (BotNewNeed).
Schedule::command('bot:forward-unanswered')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// «Календарь в подарок»: записался и отписался от канала — заявка отменяется, получателю пишет бот (решение заказчика
// 03.12.2026). Днём, чтобы сообщение не пришло ночью. См. RecheckCalendarGiftSubscriptionsJob.
Schedule::job(new \App\Jobs\CalendarGift\RecheckCalendarGiftSubscriptionsJob((string) config('services.calendar_gift.campaign')))
    ->dailyAt('11:00')
    ->timezone('Europe/Moscow')
    ->onOneServer();

// QuoteParts: досылка пула после загрузок каталога (ежечасных) — только позиции,
// у которых изменилась передаваемая часть карточки или закупки; заодно подтягиваются
// статусы позиций, по которым в QuoteParts приняли решение. Без ключа API — пропуск.
Schedule::job(new \App\Jobs\QuoteParts\SyncQuotePartsPoolJob)
    ->hourlyAt(25)
    ->onOneServer();

// QuoteParts: ответы поставщиков (офферы, отказы, вопросы) по запросам, отправленным через
// платформу, — в заявки каждые 10 минут. Без ключа API — пропуск.
Schedule::job(new \App\Jobs\QuoteParts\SyncQuotePartsRfqsJob)
    ->everyTenMinutes()
    ->onOneServer();

// Выключатель задач расписания (перезапуск после аварии 05.11.2026): задачи из SCHEDULE_DISABLED
// (имена команд — «suppliers:remind», задач-классов — «SyncQuotePartsRfqsJob», через запятую)
// cron пропускает. Так выключены автоматические письма и напоминания и команды, закрывающие
// заявки; включать по одной — убрать имя из списка и обновить config:cache.
// Проверить: php artisan schedule:list (у выключенных пометка в описании).
$disabledTasks = array_filter(array_map('trim', explode(',', (string) config('app.schedule_disabled', ''))));
if ($disabledTasks !== []) {
    foreach (app(\Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
        $name = \App\Support\ScheduledTaskName::of($event);
        if (in_array($name, $disabledTasks, true)) {
            $event->skip(fn () => true)->description('ВЫКЛЮЧЕНО (SCHEDULE_DISABLED): '.$name);
        }
    }
}
