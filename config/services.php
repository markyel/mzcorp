<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | Yandex 360 OAuth (XOAUTH2 для IMAP/SMTP).
    | Регистрируем приложение на https://oauth.yandex.ru.
    | Скоупы для MyLift: mail:imap_full + mail:smtp.
    */
    'yandex' => [
        'client_id' => env('YANDEX_OAUTH_CLIENT_ID'),
        'client_secret' => env('YANDEX_OAUTH_CLIENT_SECRET'),
        'redirect_uri' => env(
            'YANDEX_OAUTH_REDIRECT_URI',
            rtrim((string) env('APP_URL', 'http://localhost'), '/').'/oauth/yandex/callback'
        ),
        'scope' => env('YANDEX_OAUTH_SCOPE', 'mail:imap_full mail:smtp'),
    ],

    /*
    | OpenAI (для AI-классификации писем, KB-обработки, эмбеддингов).
    | OPENAI_BASE_URL по умолчанию api.openai.com, но для России может быть
    | reverse-proxy (тогда задаётся вместе с OPENAI_PROXY_KEY).
    */
    /*
    | Foundation §6.2 Phase E.3 — auto-apply enrichment suggestions.
    | Когда LLM-матчер создаёт suggestion с confidence >= порога И у
    | вопроса был target_slot_key (точно знаем куда писать), мы можем
    | сразу применить его без участия менеджера. Порог 0.95 = очень
    | высокая уверенность.
    | Если 0 — auto-apply выключен, все ручные.
    */
    'clarifications' => [
        'auto_apply_threshold' => (float) env('CLARIFICATIONS_AUTO_APPLY_THRESHOLD', 0.95),
        'auto_apply_require_target_slot' => (bool) env('CLARIFICATIONS_AUTO_APPLY_REQUIRE_TARGET', true),
    ],

    // RouterAI (routerai.ru, OpenAI-совместимый, оплата в рублях) — основной канал моделей, когда включён:
    // запрос уходит туда, модель — по замене «наша → у RouterAI»; не ответил или ошибка доступности —
    // тот же запрос напрямую в OpenAI (services.openai), дальше — резерв. См. App\Services\AI\RouterAiGateway.
    'routerai' => [
        'enabled' => (bool) env('ROUTERAI_ENABLED', false),
        'api_key' => env('ROUTERAI_API_KEY'),
        'base_url' => env('ROUTERAI_BASE_URL', 'https://routerai.ru/api/v1'),
        // Замены JSON по задаче (класс, вызвавший модель): {"RequestItemParsingService":"google/gemini-3.1-flash-lite"}.
        'by_caller' => env('ROUTERAI_BY_CALLER', '{}'),
        // Замены по задаче по умолчанию (ROUTERAI_BY_CALLER их перекрывает). Посты медиаплана — модель,
        // которой их писал шлюз Beget (решение 2026-10-22: связнее и не путает факты).
        'caller_defaults' => [
            'MediaMaterialService' => env('ROUTERAI_MEDIA_MODEL', 'openai/gpt-6.1-sol'),
        ],
        // Эмбеддинги через RouterAI (та же openai/text-embedding-3-small — векторы совпадают с OpenAI); false — напрямую.
        'embeddings' => filter_var(env('ROUTERAI_EMBEDDINGS', true), FILTER_VALIDATE_BOOLEAN),
        // Остаток на счёте ниже порога (₽) — уведомление админам (llm:routerai-balance, раз в час, не чаще раза в 12 ч).
        'balance_alert_rub' => (float) env('ROUTERAI_BALANCE_ALERT_RUB', 1500),
        // Замены JSON по нашей модели {"gpt-4o-mini":"…"}; дальше default_model, пустой — та же модель OpenAI.
        'models' => env('ROUTERAI_MODELS', '{}'),
        'default_model' => env('ROUTERAI_DEFAULT_MODEL', ''),
        // Запросы с фото (чтение маркировки, классификация фото, ответы поставщиков с картинками) — своя модель; пусто — общие правила.
        // Пусто — общие правила (default_model, Qwen 3.6). DeepSeek здесь по умолчанию стоял 25.11.2026 и
        // ломал разбор КП: треть PDF без позиций (48 за день) → КП не подтверждалось, заявки висли «В работе».
        // DeepSeek остаётся второй моделью сверки позиций заявки (vision_cross_check).
        'vision_model' => env('ROUTERAI_VISION_MODEL', ''),
        // Позиции заявки по фото — две модели через запятую (первая — основная): артикул, прочитанный
        // с фото, сохраняется, только если обе прочитали его одинаково (MZ2026-03100: DeepSeek выдумал
        // KONE-код KM8534910 вместо FCU0735FI10 с этикетки). Одна модель или пусто — без сверки.
        'vision_cross_check' => env('ROUTERAI_VISION_CROSS_CHECK', 'qwen/qwen3.6-27b,deepseek/deepseek-v4.1-flash'),
        // Картинки обложек медиаплана (OpenAIImageService): модель у RouterAI; пусто — картинки напрямую в OpenAI.
        // gpt-image-1.5 у RouterAI нет (24.11.2026); gpt-image-2 держит форму деталей без input_fidelity.
        'image_model' => env('ROUTERAI_IMAGE_MODEL', 'openai/gpt-image-2'),
        'timeout' => (int) env('ROUTERAI_TIMEOUT', 120),
        // Сколько секунд ждать первого провайдера по задаче (класс, вызвавший модель); не ответил — та же модель у другого
        // провайдера. Обычный короткий ответ — 2–7 с (17.12.2026, 40 писем: медиана 2,7, дольше всех 6,8), а зависший
        // стоял все 120. Нет в списке или больше трёх фото — timeout_first: КП на 20 строк пишется около 40 с, длиннее —
        // 18 из 4 864 за месяц; письмо с 8 фото другой провайдер разбирает за 10–15 с.
        'timeout_first' => (int) env('ROUTERAI_TIMEOUT_FIRST', 75),
        'timeouts' => [
            'LetterEssenceService' => 40, 'RequestPictureDialog' => 40, 'RequestPictureDialogSteps' => 40,
            'RequestDialogService' => 40, 'RequestNextStepService' => 40, 'RequestStoryService' => 40,
            'IdentificationCoverageService' => 40, 'PhotoSlotClassifierService' => 40, 'MailCategoryClassifier' => 40,
            'CatalogEmbeddingService' => 40, 'FreeTextReplyEnricher' => 40, 'CategoryRefinementService' => 40,
            'InboundIntentClassifier' => 40, 'OutboundDocumentClassifier' => 40, 'RequestContextAnalysisService' => 40,
            'OutboundQuoteItemMatcher' => 40, 'RequestStatusReassessor' => 40, 'SupplierRfqClassifier' => 40,
            'ThreadClarificationAi' => 40, 'InheritanceCandidateChecker' => 40,
            // Список на полсотни позиций — до минуты.
            'RequestItemParsingService' => 60,
        ],
        // Основной провайдер модели (решение заказчика 17.12.2026): письма с фото DeepInfra разбирала за 9–15 с, 8 из 8,
        // Alibaba — за 26–62 с и только 4 из 8. ROUTERAI_MAIN_PROVIDER пусто — выбирает RouterAI, как раньше (Alibaba).
        'main_provider' => [
            'qwen/qwen3.6-27b' => env('ROUTERAI_MAIN_PROVIDER', 'deepinfra'),
        ],
        // Другой провайдер той же модели (поле provider запроса): завис основной или ответил не JSON-объектом.
        'other_provider' => [
            'qwen/qwen3.6-27b' => ['order' => ['reka', 'siliconflow'], 'ignore' => ['deepinfra', 'chutes']],
        ],
        // Соединение дольше — RouterAI лежит; затем пауза предохранителя (минуты) — сразу в OpenAI.
        'connect_timeout' => (int) env('ROUTERAI_CONNECT_TIMEOUT', 5),
        'down_minutes' => (int) env('ROUTERAI_DOWN_MINUTES', 5),
        'min_max_tokens' => (int) env('ROUTERAI_MIN_MAX_TOKENS', 1500),
        // false — запросы с reasoning: {enabled: false} (Qwen без рассуждений в 10 раз быстрее).
        'reasoning' => (bool) env('ROUTERAI_REASONING', false),
        // Только для llm:compare-parsing: сбой кандидата — сбой, без OpenAI.
        'no_fallback' => false,
        // Запись живых запросов задач (через запятую, класс-вызыватель) для llm:compare-captured.
        'capture' => env('ROUTERAI_CAPTURE', ''),
        'capture_limit' => (int) env('ROUTERAI_CAPTURE_LIMIT', 40),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com'),
        // Маршруты к OpenAI по приоритету: прокси через запятую (ключ прокси общий; пусто — только base_url),
        // затем прямые выходы на api.openai.com через HTTP-прокси (http://user:pass@host:port через запятую).
        // Очередь — по журналу доступности (llm:probe-routes). См. App\Services\AI\OpenAIProxyPool.
        'base_urls' => env('OPENAI_BASE_URLS', ''),
        'direct_proxies' => env('OPENAI_DIRECT_PROXIES', ''),
        'proxy_key' => env('OPENAI_PROXY_KEY', ''),
        // Прямые маршруты к OpenAI (прокси выше) — выключены (решение заказчика 03.12.2026): всё через RouterAI, его
        // отказ — сразу резервный шлюз Reg.cloud. 03.12 у RouterAI кончились деньги, и 643 запроса ушли в прокси ai3
        // с лимитом 20 запросов — почти все получили отказ. Включить обратно — OPENAI_DIRECT_ENABLED=true.
        'direct' => (bool) env('OPENAI_DIRECT_ENABLED', false),
        // Цены для учёта расхода (ai:usage), $ за 1 млн токенов: [вход, выход, кэшированный вход].
        // Модели шлюза Beget — его рублёвые цены, переведённые по ~81 ₽/$ (21.10.2026).
        'prices' => [
            'gpt-4o-mini' => [0.15, 0.60, 0.075],
            'gpt-4o' => [2.50, 10.00, 1.25],
            'gpt-4.1' => [2.00, 8.00, 0.50],
            'gpt-4.1-mini' => [0.40, 1.60, 0.10],
            'gpt-4.1-nano' => [0.10, 0.40, 0.025],
            'text-embedding-3-small' => [0.02, 0, 0.02],
            'text-embedding-3-large' => [0.13, 0, 0.13],
            'gpt-6-luna' => [0.15, 0.73, 0.15],
            'gpt-6.1-sol' => [2.89, 14.44, 2.89],
            'gpt-5.6-sol' => [5.78, 28.89, 5.78],
            // Reg.cloud «ИИ-модели» (резерв с 06.11.2026): рублёвые цены за 1 млн токенов по 81,79 ₽/$.
            'deepseek-v4.1-flash' => [0.73, 1.28, 0.73],
            'qwen-3.8-27b' => [0.24, 2.57, 0.24],
            'qwen-3.8-flash-next' => [0.37, 1.10, 0.37],
            'glm-5.3' => [2.81, 5.39, 2.81],
            // RouterAI (основной канал с 16.11.2026): ₽ за токен из их /models по 81,79 ₽/$.
            'qwen/qwen3.6-27b' => [0.33, 2.61, 0.33],
            'google/gemini-3.1-flash-lite' => [0.33, 1.96, 0.33],
            'openai/gpt-4o' => [3.26, 13.06, 3.26],
            'openai/gpt-4o-mini' => [0.20, 0.78, 0.20],
            'openai/gpt-4.1' => [2.61, 10.45, 2.61],
            'deepseek/deepseek-v4.1-flash' => [0.073, 0.29, 0.073],
            'google/gemini-3.5-flash-lite' => [0.39, 3.26, 0.39],
            'google/gemini-3.8-flash' => [0.98, 4.90, 0.98],
        ],
        // Резервный шлюз (Beget AI Gateway, OpenAI-совместимый): основной канал недоступен —
        // запрос уходит туда. Пустой ключ — резерва нет. См. App\Services\AI\OpenAIFallbackGateway.
        'fallback' => [
            'api_key' => env('OPENAI_FALLBACK_API_KEY'),
            'base_url' => env('OPENAI_FALLBACK_BASE_URL', 'https://api-llm.beget.com'),
            // Названия моделей у шлюза: префикс провайдера и/или явные замены JSON {"gpt-4o":"…"}.
            'model_prefix' => env('OPENAI_FALLBACK_MODEL_PREFIX', ''),
            'default_model' => env('OPENAI_FALLBACK_DEFAULT_MODEL'),
            'models' => env('OPENAI_FALLBACK_MODELS', '{}'),
            // Эмбеддинги через резерв — только если там та же модель (иначе векторы несовместимы).
            'embeddings' => (bool) env('OPENAI_FALLBACK_EMBEDDINGS', false),
            // Нижняя граница лимита ответа в резерве: рассуждающие модели Reg.cloud тратят часть лимита
            // на скрытое рассуждение, при малом лимите ответ пустой (Reg.cloud: безопасный минимум 1500).
            'min_max_tokens' => (int) env('OPENAI_FALLBACK_MIN_MAX_TOKENS', 1000),
            // Сколько картинок резерв принимает в одном запросе (Reg.cloud — 1); больше — шлём по одной.
            'max_images' => (int) env('OPENAI_FALLBACK_MAX_IMAGES', 1),
        ],
        // Первый резерв — polza.ai (решение заказчика 04.12.2026; OpenAI-совместимый, https://polza.ai/api/v1 — путь /v1
        // дописывает шлюз, поэтому адрес без него). Модели — «провайдер/модель». Без ключа не используется.
        'polza' => [
            'api_key' => env('POLZA_AI_API_KEY'),
            'base_url' => env('POLZA_AI_BASE_URL', 'https://polza.ai/api'),
            'model_prefix' => env('POLZA_AI_MODEL_PREFIX', ''),
            'default_model' => env('POLZA_AI_DEFAULT_MODEL'),
            'models' => env('POLZA_AI_MODELS', '{}'),
            'embeddings' => (bool) env('POLZA_AI_EMBEDDINGS', false),
            'min_max_tokens' => (int) env('POLZA_AI_MIN_MAX_TOKENS', 1000),
            // Восемь фото одним запросом polza разбирает за 10–20 с и нумерует верно (проба 17.12.2026); при 4 письмо с 5–8 фото
            // шло по одной картинке, и номера фото терялись.
            'max_images' => (int) env('POLZA_AI_MAX_IMAGES', 10),
            // Рассуждения выключены: Qwen 3.6 на polza.ai без этого думал 5,6 с на простой ответ, с ним — 0,5 с.
            'reasoning_off' => (bool) env('POLZA_AI_REASONING_OFF', true),
        ],
        // Затем ИИ-шлюз Beget (решение заказчика 04.12.2026), за ним Reg.cloud (fallback выше): у Reg.cloud
        // лимит 20 запросов в минуту, и при сбое RouterAI 04.12 резерв отвечал 429. Без ключа — резерв только Reg.cloud.
        // Настройки — как у fallback; модель по умолчанию — из списка моделей шлюза.
        'beget' => [
            'api_key' => env('BEGET_AI_API_KEY'),
            'base_url' => env('BEGET_AI_BASE_URL', 'https://api-llm.beget.com'),
            'model_prefix' => env('BEGET_AI_MODEL_PREFIX', ''),
            'default_model' => env('BEGET_AI_DEFAULT_MODEL'),
            'models' => env('BEGET_AI_MODELS', '{}'),
            'embeddings' => (bool) env('BEGET_AI_EMBEDDINGS', false),
            'min_max_tokens' => (int) env('BEGET_AI_MIN_MAX_TOKENS', 1000),
            'max_images' => (int) env('BEGET_AI_MAX_IMAGES', 1),
        ],
        'embedding_model' => env('OPENAI_EMBEDDING_MODEL', 'text-embedding-3-small'),
        'mail_classifier_model' => env('OPENAI_MAIL_CLASSIFIER_MODEL', 'gpt-4o-mini'),
        // Английские названия позиций для иностранных поставщиков (SupplierItemTranslator):
        // термины отрасли, а не дословно — мини переводила «КВШ» как «KVS».
        'item_translation_model' => env('OPENAI_ITEM_TRANSLATION_MODEL', 'gpt-4.1'),
        // Проверка писем менеджеров на образ компании (mail:tone-audit): отсев
        // дешёвой моделью, отмеченное перепроверяет сильная — мини шумит.
        'tone_audit_model' => env('OPENAI_TONE_AUDIT_MODEL', 'gpt-4o-mini'),
        // Анонсовая обложка ассортиментного поста медиаплана (MediaCoverService):
        // одна сгенерированная картинка вместо фото позиций. Путь
        // /v1/images/generations открыт на прокси 12.10.2026. С 26.10.2026 нашему ключу
        // gpt-image-1 отвечает «The model 'gpt-image-1' does not exist» — посты шли без обложек.
        'media_cover' => [
            'enabled' => (bool) env('MEDIA_COVER_ENABLED', true),
            'model' => env('MEDIA_COVER_MODEL', 'gpt-image-1.5'),
            'quality' => env('MEDIA_COVER_QUALITY', 'medium'),
            // Перерисовка деталей по каталожным фото и общая сцена (images/edits):
            // high держит мелкие детали — разъёмы, спицы, клеммы.
            'edit_quality' => env('MEDIA_COVER_EDIT_QUALITY', 'high'),
            'scene_model' => env('MEDIA_COVER_SCENE_MODEL', 'gpt-4o-mini'),
            'timeout' => (int) env('MEDIA_COVER_TIMEOUT', 240),
            // Модель месяца из календаря с деталями поста (CalendarModelCoverService). Переключатель — в «Настройках»
            // (media.cover.calendar_model), здесь значение по умолчанию. Фото месяцев и перечень models.json — на
            // диске local в calendar_dir.
            'calendar_model' => (bool) env('MEDIA_COVER_CALENDAR_MODEL', false),
            'calendar_dir' => env('MEDIA_COVER_CALENDAR_DIR', 'media-covers/calendar'),
        ],
        'tone_audit_verify_model' => env('OPENAI_TONE_AUDIT_VERIFY_MODEL', 'gpt-4o'),
        // Заказчики, переписку с которыми проверка не смотрит (решение 29.09:
        // Liftway — маркетплейс-партнёр, а не клиент в обычном смысле).
        'tone_audit_excluded_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('OPENAI_TONE_AUDIT_EXCLUDED_DOMAINS', 'liftway.store,liftway.ru'))))),
        // Парсинг позиций заявки (RequestItemParsingService).
        // parsing_model — текстовый чат, vision_model — image_url-чат с detail:high.
        'parsing_model' => env('OPENAI_PARSING_MODEL', 'gpt-4.1'),
        'vision_model' => env('OPENAI_VISION_MODEL', 'gpt-4o'),
        // Phase 1.8c: расширенный классификатор (LazyLift drop-in). Сложный
        // промпт с reasoning — gpt-4o, не -mini.
        'category_model' => env('OPENAI_CATEGORY_MODEL', 'gpt-4o'),
        // Phase 1.9: 5-й уровень thread linking (ThreadClarificationAi).
        // Простая задача multi-choice над списком из 2-5 заявок — mini хватает.
        'clarification_model' => env('OPENAI_CLARIFICATION_MODEL', 'gpt-4o-mini'),
        // Классификация интента ответа клиента, RFQ поставщику, матчинг ответов
        // на уточнения, разбор офферов поставщиков — короткие структурные
        // задачи, mini. Ключ читался в 7 местах с inline-дефолтом, а в конфиге
        // отсутствовал (разбор 2026-09-09) — env не работал.
        'intent_model' => env('OPENAI_INTENT_MODEL', 'gpt-4o-mini'),
        // Phase 4 outbound LLM-classifier (fallback после rule-based детектора).
        // Простая 4-way классификация — mini достаточно.
        'outbound_classifier_model' => env('OPENAI_OUTBOUND_CLASSIFIER_MODEL', 'gpt-4o-mini'),
        // Парсер исходящих КП/счетов (OutboundQuoteParsingService). Vision+text,
        // сложный длинный промпт со схемой JSON — gpt-4o, не -mini.
        'quote_parser_model' => env('OPENAI_QUOTE_PARSER_MODEL', 'gpt-4o'),
        // Matcher позиций КП → RequestItem fallback (OutboundQuoteItemMatcher).
        // Применяется только на unmatched после детерминированных шагов — mini.
        'quote_matcher_model' => env('OPENAI_QUOTE_MATCHER_MODEL', 'gpt-4o-mini'),
        // Extra-info extractor (AttachmentMetaExtractionService): извлекает
        // из текста вложений серийник лифта, модель, серию, объект, договор,
        // желаемую дату, контактное лицо. Короткий focused-промпт, mini хватает.
        'attachment_meta_model' => env('OPENAI_ATTACHMENT_META_MODEL', 'gpt-4o-mini'),
        // Killswitch если LLM-расходы нежелательны.
        'attachment_meta_enabled' => filter_var(env('OPENAI_ATTACHMENT_META_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Классификатор релевантности тяжёлых вложений (pdf/xls): несёт ли файл
        // товарную номенклатуру или это служебный документ (реквизиты, счёт на
        // оплату, договор). Не-номенклатурные не рубят unified-путь разбора.
        // Короткая yes/no задача — mini. См. RequestItemParsingService.
        'attachment_relevance_model' => env('OPENAI_ATTACHMENT_RELEVANCE_MODEL', 'gpt-4o-mini'),
        // Разбор поисковых запросов Директа: наш мир или чужой. Задача на
        // здравый смысл, не на знание каталога — хватает младшей модели.
        'direct_query_model' => env('OPENAI_DIRECT_QUERY_MODEL', 'gpt-4o-mini'),
        // Сверка маркетинговых материалов с медиапрофилем: нужна работа с
        // длинным текстом и аккуратная правка — младшая модель здесь врёт
        // цитатами и переписывает смысл, поэтому старшая.
        'media_profile_model' => env('OPENAI_MEDIA_PROFILE_MODEL', 'gpt-4o'),
        // Посты медиаплана — модель шлюза Beget (решение 2026-10-22: связнее gpt-4o, ~2 ₽ за пост);
        // шлюз не ответил — пишет media_profile_model через основной канал. Пусто — только основной.
        'media_gateway_model' => env('OPENAI_MEDIA_GATEWAY_MODEL', 'gpt-6.1-sol'),
        'attachment_relevance_enabled' => filter_var(env('OPENAI_ATTACHMENT_RELEVANCE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Финальный LLM-консолидатор позиций split-пути (собирает один набор из
        // выдач разных парсеров одной заявки, склеивая дубли photo-vs-text).
        // Модель — parsing_model. Killswitch — fallback на механический дедуп.
        'consolidation_enabled' => filter_var(env('OPENAI_CONSOLIDATION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Phase 2 use-case C: размер батча на /v1/embeddings (OpenAI лимит 2048).
        // 100 — компромисс между latency на запрос и количеством HTTP-вызовов.
        'embedding_batch_size' => (int) env('OPENAI_EMBEDDING_BATCH_SIZE', 100),
        // Phase 2.1 inheritance: финальный валидатор гипотезы «новая Request —
        // продолжение архивной closed_lost». Бинарная задача yes/no — mini.
        'inheritance_check_model' => env('OPENAI_INHERITANCE_CHECK_MODEL', 'gpt-4o-mini'),

        // Circuit-breaker для OpenAI вызовов. При N подряд transient-ошибок
        // (429 insufficient_quota / 503 / timeout) категоризатор отключается
        // на K минут — не жечь лишние списания у прокси-провайдера + bell-
        // нотификация админу с ссылкой на billing. См. App\Services\AI\
        // OpenAiCircuitBreaker.
        'circuit_breaker' => [
            'fail_threshold' => (int) env('OPENAI_CB_FAIL_THRESHOLD', 3),
            'cooldown_minutes' => (int) env('OPENAI_CB_COOLDOWN_MINUTES', 15),
            'notify_cooldown_minutes' => (int) env('OPENAI_CB_NOTIFY_COOLDOWN_MINUTES', 60),
        ],
    ],

    /*
    | Phase 2.1 — наследование заявок от архивных closed_lost.
    */
    'inheritance' => [
        // Минимальная LLM-уверенность для авто-link'а child→parent.
        // Ниже — оставляем как отдельную заявку без наследования.
        'confidence_threshold' => (float) env('INHERITANCE_CONFIDENCE_THRESHOLD', 0.7),
        // Гибрид: до скольких дней после «тихого» закрытия (нет ответа)
        // РЕАНИМИРУЕМ СТАРУЮ заявку (переоткрываем под тем же номером) вместо
        // создания связанной новой — но только если позиции РОВНО те же
        // (все совпали по артикулу). Старше окна или иные позиции → наследование.
        'reanimate_max_days' => (int) env('INHERITANCE_REANIMATE_MAX_DAYS', 45),
        // Гард постпродажи: ответ в закрытый тред про документооборот/отгрузку
        // (реквизиты, УПД, закрывающие, комплектация) при наличии у клиента
        // оплаченного/выигранного заказа не старше N дней → переписка уходит
        // на заказ (post_sale), заявка-наследник не создаётся. Кейс M-2026-7877.
        'post_sale_reroute_max_days' => (int) env('INHERITANCE_POST_SALE_REROUTE_MAX_DAYS', 60),
    ],

    /*
    | Hybrid-search в каталог (CatalogEmbeddingService::topNByQueryText).
    | Все ключи опциональные — defaults задаются в коде.
    */
    'catalog' => [
        'search' => [
            // Отсекать vector-only кандидатов ниже порога (false-positives).
            'min_vector_only' => (float) env('CATALOG_SEARCH_MIN_VECTOR_ONLY', 0.50),
            // Cap количества id'шников для backfill cosine: больше = шире
            // покрытие, но медленнее SQL (JOIN с 35K embeddings). 30 — баланс.
            'backfill_cap' => (int) env('CATALOG_SEARCH_BACKFILL_CAP', 30),
            // Cap токенов для trigramTopN: больше токенов в WHERE OR-ветке =
            // больше matching строк (popular слова раздувают bitmap), каждый
            // re-check word_similarity складывается в секунды. На проде 10-15
            // токенов давали t_trgm_ms = 5-7 сек, top-5 — десятки/сотни мс.
            'trgm_token_cap' => (int) env('CATALOG_SEARCH_TRGM_TOKEN_CAP', 5),
        ],
    ],

    /*
    | Парсер исходящих КП/счетов (Foundation §7, расширение DocumentDetector'а).
    | См. app/Services/Quotes/OutboundQuoteParsingService.php + OutboundQuoteItemMatcher.
    */
    'quotes' => [
        // Порог при котором LLM-fallback matcher'а считает позицию сматченной
        // (см. LLM_CONFIDENCE_SCORES в OutboundQuoteItemMatcher). Ниже — игнор.
        'match_score_threshold' => (float) env('QUOTE_MATCH_SCORE_THRESHOLD', 0.6),
        // quotes:link-new-cards — карточки из КП только заявкам не раньше этой даты (решение заказчика 29.11.2026:
        // переставлять карточки живых заявок — с 09.11).
        'link_new_cards_since' => env('QUOTES_LINK_NEW_CARDS_SINCE', '2026-11-09'),
        // Максимальный размер вложения для парсинга (PDF/XLSX/DOCX).
        'max_attachment_bytes' => (int) env('QUOTE_MAX_ATTACHMENT_BYTES', 15 * 1024 * 1024),
        // Расширения, на которых триггерится ParseOutboundQuoteJob.
        'parseable_extensions' => ['pdf', 'xlsx', 'xls', 'docx'],
        // Сколько минут прятать AI-плашку «отправлено КП/счёт» от менеджера,
        // пока ParseOutboundQuoteJob разбирает вложение (страховка от потерянной
        // job'ы: по истечении плашка появится сама). См. AiDecision::PAYLOAD_AWAITING_PARSE_UNTIL.
        'awaiting_parse_minutes' => (int) env('QUOTE_AWAITING_PARSE_MINUTES', 15),
        // Сколько символов текстового слоя PDF отдавать в базовый промпт парсера.
        // Раньше было захардкожено 8000 → длинные сводные КП (24 позиции, ~19500
        // символов) обрезались, и хвостовые строки не доходили до модели
        // (кейс M-2026-4755). Поднято до 24000 (как в retry-промпте); gpt-4o 128k
        // легко вмещает. См. OutboundQuoteParsingService::buildParsingPrompt.
        'parser_text_limit' => (int) env('QUOTE_PARSER_TEXT_LIMIT', 24000),
        // Порог «похоже, распарсены не все позиции»: если Σ строк.total МЕНЬШЕ
        // итога документа сильнее этого %, помечаем КП как неполный (warning
        // likely_missing_rows + error-лог + повторный проход с указанием искать
        // пропущенные строки). Кейс M-2026-4755: спарсено 5 из 24 строк,
        // Σ=312350 при итоге 472668 (−33.9%). См. validateLineTotals/shouldRetry.
        'missing_rows_pct' => (float) env('QUOTE_MISSING_ROWS_PCT', 10),
        // Детерминированная коррекция «двух колонок Кол-во» (заказано/ожидается vs
        // к отгрузке). Если Σ строк завышена из-за выбора большей колонки, и
        // печатная «Сумма» строки = unit_price × меньшее Кол-во — правим qty/total
        // по тексту PDF. Кейс M-2026-4755 (quote 3122, поз.13 M24157). Откат если
        // Σ не сошлась. См. OutboundQuoteParsingService::reconcileDualQuantityColumns.
        'dual_qty_reconcile' => (bool) env('QUOTE_DUAL_QTY_RECONCILE', true),

        /*
        | Self-healing переразбор упавших исходящих КП/счетов
        | (`quotes:reparse-failed`, крон каждые 30 мин). Кейс M-2026-XXXX:
        | 15.06.2026 OpenAI вернул insufficient_quota (429) на серию счетов —
        | OutboundQuote'ы зависли в status=failed без авто-восстановления,
        | счета не попали в /dashboard/invoices. Команда повторно дёргает
        | ParseOutboundQuoteJob, когда квота восстановилась.
        */
        'reparse_failed' => [
            // Максимум quote'ов за один прогон (защита от лавины вызовов).
            'limit' => (int) env('QUOTE_REPARSE_LIMIT', 50),
            // Брать только failed-quote'ы не старше N дней (старые не воскрешаем —
            // их заявки уже могли уйти дальше по воронке).
            'max_age_days' => (int) env('QUOTE_REPARSE_MAX_AGE_DAYS', 14),
            // Не повторять переразбор одного quote чаще, чем раз в N часов —
            // чтобы при длительном простое OpenAI не жечь cap за один час.
            'min_interval_hours' => (int) env('QUOTE_REPARSE_MIN_INTERVAL_HOURS', 2),
            // Cap авто-переразборов на quote: после N безуспешных попыток
            // считаем документ непарсимым (битый PDF и т.п.) и больше не трогаем.
            'max_attempts' => (int) env('QUOTE_REPARSE_MAX_ATTEMPTS', 6),
        ],
    ],

    /*
    | Веб-фетч URL'ов из входящих писем (RequestItemParsingService).
    | См. app/Services/Web/InboundUrlFetcherService.php и таблицу
    | `inbound_url_fetches`.
    */
    'web_fetch' => [
        'enabled' => (bool) env('WEB_FETCH_ENABLED', true),
        'max_urls_per_email' => (int) env('WEB_FETCH_MAX_URLS_PER_EMAIL', 10),
        'url_timeout' => (int) env('WEB_FETCH_URL_TIMEOUT', 10),
        'budget_seconds' => (int) env('WEB_FETCH_BUDGET_SECONDS', 60),
        'max_size_bytes' => (int) env('WEB_FETCH_MAX_SIZE_BYTES', 2 * 1024 * 1024),
        'max_text_chars' => (int) env('WEB_FETCH_MAX_TEXT_CHARS', 8000),
        'cache_ttl_days' => (int) env('WEB_FETCH_CACHE_TTL_DAYS', 7),
        'allowed_content_types' => array_filter(array_map(
            'trim',
            explode(',', (string) env('WEB_FETCH_ALLOWED_CONTENT_TYPES', 'text/html,application/xhtml+xml,text/plain')),
        )),
        'user_agent' => env('WEB_FETCH_USER_AGENT', 'MyLift-Bot/1.0 (+https://mzcorp.ru)'),
    ],

    /*
    | Phase 2: приём snapshot'ов корпоративного каталога (MDB → push API).
    | См. app/Services/Catalog/CatalogImportService.php и
    | app/Http/Controllers/Api/CatalogImportController.php.
    | Пустой токен → endpoint отдаёт 503 (security default).
    */
    'catalog_import' => [
        'token' => env('CATALOG_IMPORT_TOKEN', ''),
        'max_rows' => (int) env('CATALOG_IMPORT_MAX_ROWS', 50000),
        // Серверный гард от обнуления каталога: mode=full snapshot с rows < этого
        // значения отклоняется до записи в БД. Дефолт 1 (только пустой payload
        // запрещён). На рабочем каталоге ставь, скажем, 500 — чтобы битая
        // частичная выгрузка не снесла строки в is_active=false soft-delete'ом.
        'min_full_rows' => (int) env('CATALOG_IMPORT_MIN_FULL_ROWS', 1),
    ],

    /*
    | Phase 2 use-case C: семантический матчинг позиций заявок по name
    | через pgvector-эмбеддинги каталога. См.
    | app/Services/Catalog/CatalogEmbeddingService.php и таблицу
    | `catalog_item_embeddings`.
    |
    | Threshold 0.75 — компромисс «recall vs precision» по cosine similarity.
    | Меньше → больше ложно-положительных, больше → теряем валидные матчи.
    | Будет переехать в UI «Настройки» в отдельном коммите.
    */
    'catalog_name_match' => [
        'enabled' => (bool) env('CATALOG_NAME_MATCH_ENABLED', true),
        // Минимальный cosine similarity для попадания в C-step.
        'threshold' => (float) env('CATALOG_NAME_MATCH_THRESHOLD', 0.75),
        // High-confidence порог: similarity >= hc_threshold → LLM-валидацию
        // не делаем (вектор и так уверен, экономим API-вызовы).
        // Диапазон [threshold, hc_threshold) → обязательная LLM-проверка
        // «один ли это товар» через gpt-4o-mini.
        'hc_threshold' => (float) env('CATALOG_NAME_MATCH_HC_THRESHOLD', 0.90),
        // Killswitch для LLM-валидации (на случай OpenAI rate limit).
        // false → принимаем все vector-match'и выше threshold без LLM.
        'llm_validation_enabled' => (bool) env('CATALOG_NAME_MATCH_LLM_VALIDATION_ENABLED', true),
        // Что делать, если LLM-вызов упал (прокси 503 серией / выход за timeout):
        //   'reject' (default) — match отклоняем, vector без подтверждения LLM
        //                        не доверяем; precision приоритет;
        //   'accept'           — принимаем match без проверки; recall приоритет.
        'llm_fail_action' => env('CATALOG_NAME_MATCH_LLM_FAIL_ACTION', 'reject'),
        // Ambiguity gate: если top-1 и top-2 кандидата по blended score
        // расходятся меньше чем на это значение — матч «монетка» между
        // близкими вариантами → уводим в ручную (pending) вместо угадывания.
        // 0.0 = выключено. Управляется через app_setting того же ключа.
        'ambiguity_gate_margin' => (float) env('CATALOG_NAME_MATCH_AMBIGUITY_GATE_MARGIN', 0.0),
        // Raw-name retrieval: доп. trigram-проход по голому parsed_name (без
        // бренд/категория-префикса). Возвращает верный каталог, вытесненный
        // из пула отравленным префиксом при неверной KB-категории. Аддитивно.
        'raw_name_retrieval' => (bool) env('CATALOG_NAME_MATCH_RAW_NAME_RETRIEVAL', true),
        // Подавать ли авто-категорию из KB в промпт LLM-реранка. На части
        // позиций категория неверна и уводит выбор LLM к неверному кандидату.
        // false → реранк судит по названию+артикулу.
        'rerank_use_category' => (bool) env('CATALOG_NAME_MATCH_RERANK_USE_CATEGORY', true),
        // Гейт согласованности категории: подавлять категорию в retrieval/rerank,
        // если головное существительное названия клиента не встречается в
        // названии/синонимах категории (неверная категория активно вредит,
        // пустая — нейтральна). Прототип за флагом.
        'category_headnoun_gate' => (bool) env('CATALOG_NAME_MATCH_CATEGORY_HEADNOUN_GATE', false),
        // Жёсткий пре-фильтр по бренду (isBrandSafe отбрасывает кандидата при
        // несовпадении брендов). Переусердствует на мис-парсе/дистрибьюторских
        // брендах — выбрасывает верный каталог. false → бренд только мягкий
        // сигнал у LLM-реранка.
        'brand_hard_filter' => (bool) env('CATALOG_NAME_MATCH_BRAND_HARD_FILTER', true),
        // brand-relevance гейт: не подавать бренд клиента ни в query, ни в
        // фильтр, если он ненадёжен (нет в брендовом пространстве каталога или
        // встречается в названии — бренд лифта/дистрибьютора, не производитель
        // детали). Деталь матчится по имени+спеке.
        'brand_relevance_gate' => (bool) env('CATALOG_NAME_MATCH_BRAND_RELEVANCE_GATE', false),
        // Кандидаты из прошлых формулировок клиентов (catalog_client_phrases): до N карточек, чья
        // подтверждённая формулировка похожа на запрос не меньше порога. Проверка 27.11.2026: верных 9 → 21.
        'client_phrases_enabled' => (bool) env('CATALOG_NAME_MATCH_CLIENT_PHRASES', true),
        'client_phrases_min_similarity' => (float) env('CATALOG_NAME_MATCH_CLIENT_PHRASES_MIN_SIM', 0.80),
        'client_phrases_limit' => (int) env('CATALOG_NAME_MATCH_CLIENT_PHRASES_LIMIT', 5),
        // Модели-реранку у каждого кандидата — до 3 формулировок клиентов, по которым его уже выдавали.
        'rerank_client_examples' => (bool) env('CATALOG_NAME_MATCH_RERANK_CLIENT_EXAMPLES', true),
        // Варианты одной модели (CatalogSiblingService): соседнюю карточку выбирают признаки из текста клиента
        // (символ кнопки, сторона, цвет, «с/без»); не названный признак — «не хватает: …» вместо догадки.
        'variants_enabled' => (bool) env('CATALOG_NAME_MATCH_VARIANTS', true),
        // Подбор по обозначениям (CatalogDesignationMatcher): код в названии карточки, прошлые КП, надпись кнопки,
        // напряжение, размеры — до поиска по похожести.
        'designations_enabled' => (bool) env('CATALOG_NAME_MATCH_DESIGNATIONS', true),
        // Второй взгляд: ничего не подошло — модель смотрит карточки, у которых не сошёлся бренд или артикул; подсказка
        // менеджеру, сама не привязывает.
        'second_look_enabled' => (bool) env('CATALOG_NAME_MATCH_SECOND_LOOK', true),
        // Сомнительную карточку не привязывать, а предлагать менеджеру на подтверждение: один артикул у нескольких карточек
        // или в каталоге есть не менее похожая. gap — на сколько выбранная должна опережать соседнюю по счёту
        // CatalogDesignationMatcher::rank. Сверка с КП за 10–24.12.2026: ниже 0,05 — 62 верных и 32 чужих, выше — 122 и 12.
        'confirm_doubtful' => (bool) env('CATALOG_NAME_MATCH_CONFIRM_DOUBTFUL', true),
        'confirm_gap' => (float) env('CATALOG_NAME_MATCH_CONFIRM_GAP', 0.05),
        // Только для проверки на истории (catalog:name-match-eval): формулировки с request_item_id < N.
        'phrases_before_item_id' => null,
    ],

    /*
    | Ящик rfq@mzcorp.ru — копии ВНЕШНЕЙ переписки с поставщиками. Входящие на
    | него не создают клиентских заявок: по номеру M-YYYY-NNNN в теме/теле
    | письмо привязывается к заявке (category=supplier_reply) и ответственному
    | менеджеру уходит уведомление С ЭТОГО ЖЕ ящика. См. SupplierCcInboxService.
    */
    'supplier_cc' => [
        'inbox_email' => env('RFQ_INBOX_EMAIL', 'rfq@mzcorp.ru'),
    ],

    /*
    | Phase 1.9: UI-переписка. Конфиг для исходящих писем из карточки заявки.
    | См. app/Services/Mail/OutgoingMailboxResolver.php и OutgoingMailSender.
    */
    // Рекламные блоки в письмах клиентам (MarketingBlockService). Позиция
    // относительно подписи менеджера: 'above' — над подписью, 'below' — под.
    // Override в Настройках приложения (app_setting 'marketing.block_position').
    /*
     * DaData — официальные реквизиты организаций по ИНН (ЕГРЮЛ/ЕГРИП).
     * Бесплатный тариф: 10 000 запросов в сутки. Ключ — в .env сервера.
     */
    // Сомнительные привязки контрагента к адресу заказчика — см. OrganizationLinkGuard.
    // trust_same_domain: адрес на корпоративном домене, где у контрагента уже
    // есть адреса, привязывается без подтверждения (новый сотрудник клиента).
    'client_links' => [
        'trust_same_domain' => (bool) env('CLIENT_LINKS_TRUST_SAME_DOMAIN', true),
    ],

    'dadata' => [
        'api_key' => env('DADATA_API_KEY'),
        'party_url' => env('DADATA_PARTY_URL', 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/findById/party'),
        // Компании Беларуси по УНП (9 цифр) — у нас есть клиенты из Минска и Гомеля.
        'party_by_url' => env('DADATA_PARTY_BY_URL', 'https://suggestions.dadata.ru/suggestions/api/4_1/rs/findById/party_by'),
        'timeout' => (int) env('DADATA_TIMEOUT', 10),
    ],

    /*
    | Яндекс Метрика — визиты и цели по кампаниям Директа (наши и агентские в
    | одном счётчике). Токен тот же, что у Директа: приложение mzDirect с
    | правами metrika:read (28.09.2026), логин mz-marketing — гостевой доступ.
    */
    'yandex_metrika' => [
        'token' => env('YANDEX_METRIKA_TOKEN', env('YANDEX_DIRECT_TOKEN')),
        'endpoint' => env('YANDEX_METRIKA_ENDPOINT', 'https://api-metrika.yandex.net/'),
        // Через запятую. 107254483 — «Мой Лифт_общий» (myzip.ru, mylift.ru,
        // handrails.ru). 38099855 не используем (решение заказчика 28.09.2026).
        'counters' => array_values(array_filter(array_map('intval', explode(',', (string) env('YANDEX_METRIKA_COUNTERS', '107254483'))))),
        // Отчёт Метрики уточняется задним числом — переписываем окно целиком.
        'window_days' => (int) env('YANDEX_METRIKA_WINDOW_DAYS', 14),
        // Какие цели в отчёте что означают. Номера — из справочника счётчика
        // 107254483; «Переход из спецразмещения» (557405298) — не заявка, а
        // факт клика с верхнего блока, показываем отдельно, чтобы его не
        // путали с результатом. Цели Calltouch («Целевые звонки» 548759791,
        // «Email (Calltouch)» 555786539) убраны 28.10.2026: Calltouch на сайте
        // отключён, нули по ним читались как «реклама не приносит звонков».
        'goal_groups' => [
            'forms' => ['label' => 'Формы', 'ids' => [541694338]],
            'email_clicks' => ['label' => 'Клик по email', 'ids' => [530350742]],
            'phone_clicks' => ['label' => 'Клик по телефону', 'ids' => [540595690]],
            'premium' => ['label' => 'Из спецразмещения', 'ids' => [557405298]],
        ],
    ],

    // Мессенджер MAX (VK): публикация медиаплана в канал ботом. Токен бота и
    // id канала — в доступах канала раздела «Маркетинг» (зашифрованы в БД);
    // здесь только адрес Bot API (менялся: platform-api → platform-api2).
    // Медиаплан, ВКонтакте: вход администратора сообщества через VK ID —
    // его ключом грузим фото на стену (ключ сообщества этого не умеет).
    // client_id — «ID приложения» из кабинета VK ID; адрес возврата
    // https://mzcorp.ru/dashboard/marketing/vk/callback должен стоять там в
    // «Доверенных Redirect URL». См. VkAdminTokenService.
    'vk_id' => [
        'client_id' => env('VK_ID_CLIENT_ID', ''),
        'base' => env('VK_ID_BASE', 'https://id.vk.ru'),
        'scope' => env('VK_ID_SCOPE', 'wall photos groups'),
    ],

    // Плашка «Закрыт на реконструкцию» поверх интерфейса (App\Http\Middleware\ReconstructionPlaque).
    // Пропускает администраторов и адреса из списка; обходная ссылка ?mz_pass=<ключ> открывает вход.
    'reconstruction' => [
        'enabled' => (bool) env('RECONSTRUCTION_PLAQUE', false),
        'allow_emails' => array_values(array_filter(array_map(
            fn ($e) => mb_strtolower(trim($e)),
            explode(',', (string) env('RECONSTRUCTION_ALLOW_EMAILS', '')),
        ))),
        'bypass_key' => (string) env('RECONSTRUCTION_BYPASS_KEY', ''),
    ],

    // Опрос «Фото для календаря» (App\Services\CalendarPoll): каждый выбирает picks фото, по рейтингу берём winners.
    // Сотрудникам вне системы — личная одноразовая ссылка; после входа устройство помнится cookie_days дней.
    'calendar_poll' => [
        'picks' => (int) env('CALENDAR_POLL_PICKS', 6),
        'winners' => (int) env('CALENDAR_POLL_WINNERS', 12),
        'link_ttl_days' => (int) env('CALENDAR_POLL_LINK_TTL_DAYS', 14),
        'cookie_days' => (int) env('CALENDAR_POLL_COOKIE_DAYS', 30),
        'from_name' => env('CALENDAR_POLL_FROM_NAME', 'Мой ЗиП'),
        // Размеры копий для страницы голосования (длинная сторона, px).
        'thumb_edge' => 640,
        'preview_edge' => 2000,
    ],

    // Календарь в подарок подписчикам каналов (App\Services\CalendarGift): ссылка на бота ?start=calendar, бот проверяет
    // подписку на канал и спрашивает данные для доставки. campaign — год календаря (одна запись на человека в кампании),
    // until — до какого дня (Y-m-d) принимаем, пусто — без срока. Лимита на организацию нет (решение заказчика 18.11.2026).
    'calendar_gift' => [
        'campaign' => (string) env('CALENDAR_GIFT_CAMPAIGN', '2027'),
        'until' => env('CALENDAR_GIFT_UNTIL') ?: null,
        // Способы получения — самовывоз или с очередным заказом (решение заказчика 30.11.2026). Адрес самовывоза; пусто —
        // адрес офиса из services.company.brand_address.
        'pickup_address' => env('CALENDAR_GIFT_PICKUP_ADDRESS') ?: null,
        // Часы выдачи словами для сообщений бота («пн–пт с 9 до 18»); пусто — не пишем. После pickup_until_hour бот не
        // предлагает «сегодня». Дни — по производственному календарю (russian_calendar).
        'pickup_hours' => env('CALENDAR_GIFT_PICKUP_HOURS') ?: null,
        'pickup_until_hour' => (int) env('CALENDAR_GIFT_PICKUP_UNTIL_HOUR', 18),
        // Страница календаря для клиентов; анкета — <адрес>/anketa.
        'site_url' => env('CALENDAR_GIFT_SITE_URL', 'https://myzipcalendar.ru'),
        // Раздел «Календари» в левом меню — на время раздачи.
        'in_menu' => (bool) env('CALENDAR_GIFT_IN_MENU', true),
    ],

    // Сайт mylift.ru: страница товара по M-артикулу (?code=M…&fn=view). Товар там появляется сразу после заведения в 1С —
    // раньше, чем в каталоге mzCorp (App\Services\Catalog\MyliftArticleLookup).
    'mylift' => [
        'url' => env('MYLIFT_URL', 'https://mylift.ru'),
    ],

    // Telegram Bot API (боты заявок, медиаплан): прокси, если сервер не достаёт
    // до api.telegram.org напрямую. См. App\Support\TelegramHttp.
    'telegram' => [
        'proxy' => env('TELEGRAM_PROXY', ''),
        // Адрес вебхука бота заявок, если Telegram не достаёт до нашего домена
        // (посредник передаёт запрос в /api/bot/telegram). Пусто — свой маршрут.
        'webhook_url' => env('TELEGRAM_WEBHOOK_URL', ''),
        // Откуда Telegram берёт обложку для превью поста: адрес посредника вместо нашего домена
        // перед /media/cover/… (Telegram сам качает картинку, а до mzcorp.ru не достаёт). Пусто — как есть.
        'media_relay' => env('TELEGRAM_MEDIA_RELAY', ''),
    ],

    'max' => [
        'api_base' => env('MAX_API_BASE', 'https://platform-api2.max.ru'),
        // Корневой сертификат Минцифры: им подписаны сервера MAX. Доверие — только в запросах к MAX.
        'extra_ca' => env('MAX_EXTRA_CA', resource_path('certs/russian_trusted_root_ca.pem')),
    ],

    // Письмо-сводка менеджеру о непрочитанных сообщениях клиентов в Telegram/MAX
    // (bot:chat-digest): через сколько минут без прочтения писать и как часто.
    'bot_chat_digest' => [
        'delay_minutes' => (int) env('BOT_CHAT_DIGEST_DELAY_MINUTES', 10),
        'min_interval_minutes' => (int) env('BOT_CHAT_DIGEST_MIN_INTERVAL_MINUTES', 15),
    ],

    'marketing' => [
        'block_position' => env('MARKETING_BLOCK_POSITION', 'below'),
        // Карточка товара для ссылок в публикациях медиаплана. По умолчанию —
        // тот же адрес, что отдаётся в товарный фид Директа, чтобы читатель из
        // ленты и из рекламы попадал на одну и ту же страницу.
        'product_url' => env('MARKETING_PRODUCT_URL'),
        // Время ежедневного прогона медиаплана (МСК): по нему же раздел
        // показывает, когда выйдут ближайшие материалы.
        'autopilot_at' => env('MEDIA_AUTOPILOT_AT', '09:15'),
        // Посты на дату («Согласовано» + дата публикации) выходят в этот день с этого часа (МСК), media:publish-planned.
        'planned_at' => env('MEDIA_PLANNED_AT', '11:00'),
        // До скольких (МСК) каждый час повторяется автопубликация, не ушедшая утром
        // из-за связи с площадкой (27.10.2026: Telegram с сервера не отвечал).
        'autopilot_retry_until' => env('MEDIA_AUTOPILOT_RETRY_UNTIL', '19:00'),
        // Сколько тем автопилот выпускает за рабочий день. Остальные ждут
        // следующего рабочего дня, в выходные не публикуем: 29.09 в Telegram
        // разом вышли три темы (заказчик: «растянуть на рабочую неделю»).
        'autopilot_topics_per_day' => (int) env('MEDIA_AUTOPILOT_TOPICS_PER_DAY', 1),
        // Хэштеги в конце постов (Telegram, ВКонтакте, MAX): общие + по типу темы. Свои у темы —
        // поле «Хэштеги» в медиаплане, они заменяют тематические (общие остаются).
        'hashtags' => [
            'common' => ['#MyZip', '#запчастидлялифтов'],
            'by_source' => [
                'catalog_new' => ['#новинки', '#лифты', '#эскалаторы'],
                'catalog_price' => ['#снижениецен', '#лифты'],
                'stock_arrivals' => ['#вналичии', '#поступления', '#лифты'],
                'request_tips' => ['#советы', '#заявка', '#лифты'],
                'news' => ['#новости', '#лифты'],
                'industry_digest' => ['#лифтоваяотрасль', '#новостиотрасли', '#лифты'],
                'manual' => ['#лифты'],
            ],
        ],
        // Публичная лента обзоров недели (mzcorp.ru/news + RSS для отраслевых
        // порталов): бренд, сайт и почта в шапке, подвале и описании ленты.
        'news' => [
            'brand' => env('MEDIA_NEWS_BRAND', 'MyZip'),
            'site_url' => env('MEDIA_NEWS_SITE_URL', 'https://www.mylift.ru'),
            'email' => env('MEDIA_NEWS_EMAIL', 'info@myzip.ru'),
            'feed_title' => env('MEDIA_NEWS_FEED_TITLE', 'MyZip — склад запчастей для лифтов и эскалаторов: обзор недели'),
            'feed_description' => env('MEDIA_NEWS_FEED_DESCRIPTION', 'Раз в неделю: новые позиции, снижение цен и поступления на склад запчастей для лифтов и эскалаторов MyZip.'),
        ],
        // Лента новостей отрасли для еженедельного дайджеста.
        'news_digest_feed' => env('MEDIA_NEWS_DIGEST_FEED', 'https://liftpages.ru/rss.xml'),
        // Ящики маркетинга: входящая в них — не клиентские заявки (MarketingMailboxHandler).
        'mailbox_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('MARKETING_MAILBOX_EMAILS', 'marketing@myzip.ru'))))),
        // Пресс-релизы (медиаплан → «Пресс-релизы»): рассылка по базе СМИ.
        'press' => [
            // Ящик-отправитель по умолчанию (адрес Mailbox.email). Ответы редакций
            // приходят в него же и привязываются к релизу (PressReplyHandler).
            'mailbox_email' => env('PRESS_MAILBOX_EMAIL', 'marketing@myzip.ru'),
            // Подпись писем из ящиков маркетинга (OutgoingMailMimeBuilder::signatureAuthor).
            'signature_name' => env('PRESS_SIGNATURE_NAME', 'Пресс-служба „Мой ЗиП“'),
            'signature_name_en' => env('PRESS_SIGNATURE_NAME_EN', 'MyZip Press Office'),
            // Пауза между письмами рассылки, секунд: по письму в редакцию, а не
            // пачкой — пачка с одного адреса читается почтовиками как спам.
            'send_interval_seconds' => (int) env('PRESS_SEND_INTERVAL_SECONDS', 45),
            // Не больше стольких писем в рабочий день, ровно по окну (PressSendSchedule): 03.12.2026 78 писем за час
            // с нового ящика — с 22-го Яндекс отклонял их как спам. Решение заказчика 04.12 — малыми пачками.
            'daily_limit' => (int) env('PRESS_DAILY_LIMIT', 12),
            'window_from' => env('PRESS_WINDOW_FROM', '10:00'),
            'window_to' => env('PRESS_WINDOW_TO', '17:00'),
            'model' => env('PRESS_RELEASE_MODEL', 'gpt-4o'),
        ],
        // Поручения соседним отделам: модель, которая пишет инструкцию по постановке.
        'assignment_model' => env('MARKETING_ASSIGNMENT_MODEL', 'gpt-4o'),
    ],

    'mail_outbound' => [
        // Shared-ящик для fallback'а, когда у assigned менеджера нет своего
        // OAuth-подключённого personal mailbox'а. Резолвится по точному email'у.
        'shared_email' => env('MAIL_OUTBOUND_SHARED_EMAIL', 'mail@myzip.ru'),
        // Автоматические служебные письма (SystemNotificationMailer): делегирование, копии rfq@,
        // заявки из бота, cost-plus, привязки организаций, QuoteParts, дайджесты. false — не уходят
        // (колокольчик на сайте остаётся); письма по действию человека из списка ниже уходят всегда.
        // Перезапуск после аварии 05.11.2026: выключены, включать по решению заказчика.
        'system_notifications' => (bool) env('MAIL_SYSTEM_NOTIFICATIONS', true),
        'system_notifications_by_person' => [
            \App\Mail\ManagerAnnouncementMail::class,
            \App\Mail\AccessLinkMail::class,
            \App\Mail\SupportTicketCreatedMail::class,
            \App\Mail\SupportTicketResolvedMail::class,
            \App\Mail\BotVerificationCodeMail::class,
            // Приглашение в опрос «Фото для календаря»: рассылку запускает человек кнопкой, повтор — по запросу сотрудника.
            \App\Mail\CalendarPollInviteMail::class,
        ],
        // Список наших mailbox-адресов в lowercase (для Reply-all фильтра —
        // не отправлять на самих себя). Пусто = берём все Mailbox.email из БД.
        'our_emails' => array_filter(array_map(
            'strtolower',
            array_map('trim', explode(',', (string) env('MAIL_OUTBOUND_OUR_EMAILS', '')))
        )),
        // Лимит attachments на одно письмо (MB). Livewire WithFileUploads
        // ограничивает каждый файл; на агрегат тоже нужен guard.
        'max_attachment_mb' => (int) env('MAIL_OUTBOUND_MAX_ATTACHMENT_MB', 25),
        // Автоповтор отправки при сетевом сбое SMTP (OutgoingSendRetryService).
        // Паузы между попытками в минутах; после конца списка повторяется
        // последняя. max_attempts — всего попыток, включая первую (ручную):
        // 1+5+15+30+60×7 ≈ 8 ч, дальше — «Не отправлено» + колокольчик автору.
        'retry_backoff_minutes' => array_values(array_filter(array_map(
            'intval',
            explode(',', (string) env('MAIL_OUTBOUND_RETRY_BACKOFF_MINUTES', '1,5,15,30,60'))
        ))),
        'retry_max_attempts' => (int) env('MAIL_OUTBOUND_RETRY_MAX_ATTEMPTS', 12),
        // Сколько ждать TCP-соединения с SMTP ящика до отправки
        // (SmtpReachabilityProbe): не ответил — письмо сразу в очередь повторов.
        'connect_probe_seconds' => (int) env('MAIL_OUTBOUND_CONNECT_PROBE_SECONDS', 8),
        // Резервный канал: SMTP-сервис доставки (Unisender Go, потом Postbox),
        // если SMTP Яндекса не отвечает. Письмо уходит от того же менеджера,
        // ответ клиента приходит в его ящик. Пустой dsn — резерв выключен.
        // Провайдер меняется только этими переменными, код один.
        'fallback' => [
            // Symfony Mailer DSN, спецсимволы логина/пароля — urlencode:
            // smtp://USER_ID:API_KEY@smtp.go1.unisender.ru:587
            'dsn' => env('MAIL_OUTBOUND_FALLBACK_DSN'),
            'name' => env('MAIL_OUTBOUND_FALLBACK_NAME', 'резервный канал'),
            // Через сколько неудачных попыток основного SMTP переходить на резерв.
            'after_attempts' => (int) env('MAIL_OUTBOUND_FALLBACK_AFTER_ATTEMPTS', 3),
            // Служебные заголовки провайдеру, JSON-объект {"Header": "value"}.
            // Unisender Go: {"X-UNISENDER-GO": "{\"track_links\":0,\"track_read\":0}"} —
            // не переписывать ссылки и не вставлять пиксель в письма менеджеров.
            'headers' => json_decode((string) env('MAIL_OUTBOUND_FALLBACK_HEADERS', '{}'), true) ?: [],
        ],
    ],

    /*
    | Внешние маркеры заявок (Phase pool-event +1).
    |
    | Используются InboundReplyLinker::matchByExternalCode (Level 3.5) и
    | аналогом в OutgoingMailLinker. Каждый regex ищется в subject + body_plain
    | входящего/исходящего письма; найденный маркер ведёт к Request через
    | самое раннее EmailMessage с тем же маркером (parent lookup).
    |
    | Решает: (1) дубль-привязку напоминаний партнёрской системы к
    | случайной open Request клиента (Level 4 fallback), (2) дедупликацию
    | копий одного письма, рассылаемого на несколько внутренних адресов.
    */
    'mail' => [
        // Письмо старше N дней, появившееся в папке сейчас (архив переложили в «Отправленные»), — история ящика:
        // без привязки к заявкам и детекторов (SyncMailboxFolderJob, 24.11.2026). 0 — выключено.
        'stale_letter_days' => (int) env('MAIL_STALE_LETTER_DAYS', 14),

        /*
        | Внутренние домены (наши). Используются InternalSenderDetector
        | в MailCategoryClassifier — если from_email относится к нам,
        | категория принудительно `irrelevant` без LLM-вызова. Кейс
        | M-2026-0161: наш сотрудник прислал короткий комментарий
        | в общий ящик, gpt-4o посчитал его за client_request.
        |
        | Список через запятую: MAIL_INTERNAL_DOMAINS=myzip.ru,mzcorp.ru
        | Дополнительно проверяются совпадения с Mailbox.email и User.email.
        */
        'internal_domains' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_INTERNAL_DOMAINS', 'myzip.ru'))
        )),

        /*
        | Allowlist для InternalSenderDetector. Адреса в этом списке
        | НЕ считаются «внутренними сотрудниками», даже если их домен
        | в internal_domains. Типовой кейс: order@myzip.ru — технический
        | ящик сайта, который шлёт заявки клиентов через нашу почту;
        | без allowlist domain match банил его как внутреннего.
        |
        | Список через запятую:
        |   MAIL_INTERNAL_SENDER_ALLOWLIST=order@myzip.ru,web@myzip.ru
        */
        'internal_sender_allowlist' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_INTERNAL_SENDER_ALLOWLIST', 'order@myzip.ru'))
        )),

        /*
        | Публичные почтовые домены: у разных контрагентов домен общий,
        | поэтому совпадение по домену на них ничего не значит.
        */
        'free_mail_domains' => [
            'mail.ru', 'inbox.ru', 'list.ru', 'bk.ru', 'internet.ru',
            'gmail.com', 'yandex.ru', 'ya.ru', 'yandex.com',
            'rambler.ru', 'lenta.ru', 'autorambler.ru', 'myrambler.ru',
            'outlook.com', 'hotmail.com', 'live.com', 'icloud.com', 'me.com',
            'proton.me', 'protonmail.com', 'gmx.com', 'gmx.de',
        ],

        /*
        | Публичные почтовые домены (бесплатные почтовики). Для них
        | «получатель на том же домене, что и заказчик» НЕ означает «коллега
        | заказчика» — InternalSenderDetector::isAddressedToClient считает
        | адресацию клиенту только по точному совпадению e-mail.
        |
        | Список через запятую: MAIL_PUBLIC_MAIL_DOMAINS=gmail.com,mail.ru,…
        */
        /*
        | Синхронизация пользовательских папок почтового клиента с IMAP-сервером
        | (ImapFolderSyncService): только ЛИЧНЫЕ ящики с владельцем. Папки
        | mzCorp ↔ папки Яндекса, перенос письма ↔ UID MOVE.
        |
        |  folder_sync_enabled      — общий выключатель (MAIL_FOLDER_SYNC=false).
        |  folder_sync_delimiter    — разделитель иерархии по умолчанию (Yandex: '|').
        |  folder_sync_system_roots — корневые папки сервера, которые НЕ являются
        |                             пользовательскими (вместе с потомками).
        |  folder_sync_excluded_prefixes — служебные деревья MyLift (MZ|<Фамилия>
        |                             от MailFolderRouter/MailReassignArchiver).
        */
        'folder_sync_enabled' => (bool) env('MAIL_FOLDER_SYNC', true),
        // Режим наблюдения (ImapWriteGuard): false — система ничего не пишет в почтовые ящики
        // (перемещение в папки менеджеров, копии в личные ящики, архив при переназначении,
        // метки, копии в «Отправленные», отметки «прочитано»), только читает и решает.
        'imap_writes' => (bool) env('MAIL_IMAP_WRITES', true),
        // Как часто (минуты) тянуть папки/расположение писем с сервера на ящик.
        // Флаги \Seen тянутся каждый цикл mail:sync независимо от этого.
        'folder_sync_interval_minutes' => (int) env('MAIL_FOLDER_SYNC_INTERVAL_MINUTES', 10),
        'folder_sync_delimiter' => (string) env('MAIL_FOLDER_SYNC_DELIMITER', '|'),
        'folder_sync_system_roots' => array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'MAIL_FOLDER_SYNC_SYSTEM_ROOTS',
                'INBOX,Sent,Drafts,Outbox,Spam,Junk,Trash,Templates,Отправленные,Черновики,Исходящие,Спам,Удалённые,Удаленные,Шаблоны'
            ))
        )),
        'folder_sync_excluded_prefixes' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_FOLDER_SYNC_EXCLUDED_PREFIXES', 'MZ,MyLift'))
        )),

        'public_mail_domains' => array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'MAIL_PUBLIC_MAIL_DOMAINS',
                'mail.ru,inbox.ru,list.ru,bk.ru,internet.ru,gmail.com,yandex.ru,ya.ru,yandex.com,'
                .'rambler.ru,lenta.ru,autorambler.ru,myrambler.ru,outlook.com,hotmail.com,live.com,'
                .'icloud.com,me.com,proton.me,protonmail.com,gmx.com,gmx.de'
            ))
        )),

        /*
        | Релей-ящики веб-формы сайта. Письма с этих адресов — заявки с сайта:
        | реальный клиент указан в теле (Организация/Контактное лицо/Телефон/
        | E-mail), а не в From. WebFormSubmissionParser извлекает контакты,
        | IncomingMailProcessor пишет их в Request.client_*, а createReply
        | направляет ручные ответы на client_email, а не на сам релей.
        |
        | Список через запятую: MAIL_WEB_FORM_SENDERS=order@myzip.ru,web@myzip.ru
        */
        'web_form_senders' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_WEB_FORM_SENDERS', 'order@myzip.ru'))
        )),

        /*
        | Маркеры ВТОРОЙ веб-формы «Вопрос с сайта MyZip»: приходит НЕ с
        | отдельного relay-ящика, а с info@ (наш общий ящик) с display-name
        | «Веб сайт» и темой «Вопрос с сайта…». По from_email не отличить (info@
        | в relay-список добавлять нельзя — вся почта стала бы «веб-формой»),
        | поэтому детектим по display-name (точное совпадение) + теме. Реальный
        | клиент — в теле (имя + голый e-mail построчно, без меток).
        */
        'web_form_name_markers' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_WEB_FORM_NAME_MARKERS', 'Веб сайт'))
        )),
        'web_form_subject_markers' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_WEB_FORM_SUBJECT_MARKERS', 'с сайта MyZip,Вопрос с сайта'))
        )),

        /*
        | Ящики-форвардеры. С них клиентские заявки ПЕРЕСЫЛАЮТСЯ на info@
        | (вручную/автопереслом), поэтому from_email = технический ящик, а
        | реальный отправитель — в блоке пересылки в теле («От: Имя <e-mail>»).
        | ForwardedRequestParser достаёт его, IncomingMailProcessor /
        | EmailToRequestPromoter пишут в Request.client_*, createReply шлёт
        | ответ клиенту, а не на форвардер. Отличие от web_form_senders:
        | произвольное письмо-пересылка, а не фиксированная HTML-форма сайта.
        |
        | Список через запятую: MAIL_FORWARDER_SENDERS=noreply@myzip.ru
        */
        'forwarder_senders' => array_filter(array_map(
            'trim',
            explode(',', (string) env('MAIL_FORWARDER_SENDERS', 'noreply@myzip.ru'))
        )),

        /*
        | Отправители «не отвечайте на это письмо»: письмо клиента приходит через
        | CRM/рассылку (Битрикс24 и т.п.) с адреса no-reply@…, а настоящий адрес
        | клиента — в заголовке Reply-To. NoReplySenderResolver берёт его как
        | адрес клиента заявки и адрес ответа (кейс MZ2026-06560, 22.12.2026:
        | ответ ушёл бы на no-reply@b24-…bitrix24.ru). Сравнивается локальная
        | часть адреса до «@», без учёта регистра.
        |
        | Список через запятую: MAIL_NO_REPLY_LOCAL_PARTS=noreply,no-reply
        */
        'no_reply_local_parts' => array_filter(array_map(
            fn ($v) => mb_strtolower(trim($v)),
            explode(',', (string) env('MAIL_NO_REPLY_LOCAL_PARTS', 'noreply,no-reply,no_reply,donotreply,do-not-reply,do_not_reply'))
        )),

        /*
        | Повтор письма клиента (DuplicateLetterHandler): то же письмо от того же
        | отправителя — тот же текст и те же вложения — пока его заявка открыта,
        | идёт в эту заявку, а не создаёт вторую. Окно — сколько часов назад
        | могло прийти первое письмо (клиенты повторяют и через сутки, не
        | дождавшись ответа). 0 = выключено.
        */
        'duplicate_letter_window_hours' => (int) env('MAIL_DUPLICATE_LETTER_WINDOW_HOURS', 168),

        /*
        | Empty-content guard в IncomingMailProcessor. Если очищенное тело
        | inbound-письма короче порога И нет attachments — Request не
        | создаётся (письмо переписывается в category=irrelevant). Кейс:
        | «А вложения и не было )» от клиента в reply без header-threading
        | проскакивал как client_request → парсер 0 позиций → пустая
        | заявка назначена менеджеру.
        |
        | 0 = guard выключен.
        */
        'empty_body_guard_min_chars' => (int) env('MAIL_EMPTY_BODY_MIN_CHARS', 40),

        /*
        | OutgoingMailLinker, уровень L4 (fuzzy по получателю): минимальная
        | схожесть темы (Jaccard по токенам) с открытой заявкой клиента, ниже —
        | не привязываем. Ключ читался с inline-дефолтом 0.5, в конфиге не был.
        */
        'outbound_link_subject_similarity_threshold' => (float) env('MAIL_OUTBOUND_LINK_SUBJECT_SIMILARITY', 0.5),

        'external_codes' => [
            // Liftway-saas: LZ-REQ-NNNN — общий маркер запроса в их системе.
            '/\bLZ-REQ-\d+\b/u',
        ],

        /*
        | Парсер позиций при reply'ях клиента (Phase 1.9 force-parse).
        |
        | Когда клиент пишет в существующую заявку, MailRouter запускает
        | `ParseRequestItemsJob` с force=true для извлечения дополнительных
        | позиций. Чтобы Vision не плодил ложные дубликаты на «спасибо,
        | фото прилагаю», ReplyParseGate проверяет наличие СИГНАЛОВ позиции
        | в очищенном теле. Если ни один regex не сработал — пропускаем.
        */
        'parser' => [
            // Phase reply-suggestion: пороги для reply-парсинга позиций.
            // confidence = vision_confidence * (1 - fuzzy_penalty_по_артикулу)
            // >= auto → активная позиция; >= suggest → pending; < suggest → skip.
            'reply_auto_apply_threshold' => (float) env('REPLY_AUTO_APPLY_THRESHOLD', 0.95),
            'reply_suggest_threshold' => (float) env('REPLY_SUGGEST_THRESHOLD', 0.70),
            'reply_signals' => [
                // M-SKU (внутренний код каталога).
                '/\bm\d{4,}\b/u',
                // Артикул-подобные «ABC-123», «KM12345», «ZAA-456».
                '/\b[a-z]{2,}-?\d{2,}\b/u',
                // Алфанумерик с цифрой посередине длиной 5+ (типа «KM602345»).
                '/\b[a-z0-9]*\d[a-z0-9-]{3,}[a-z]\b/u',
                // Количество.
                '/\b\d+\s*шт\.?\b/u',
                '/\b\d+\s*штук\b/u',
                // Слова-индикаторы новых позиций.
                '/\b(?:артикул|арт\.?|позиция|позиции|комплект|комплектация|нужн[оы]?|требу[ею]тся|прош[уй]|пришлите|добавьте)\b/u',
            ],
        ],

        /*
        | Trusted partners: партнёрские системы, чьи входящие письма мы
        | хотим принудительно квалифицировать как client_request, минуя
        | LLM-категоризатор. Категоризатор формально прав («это запрос
        | от маркетплейса, не клиент»), но бизнес-логика: каждая такая
        | заявка — полноценный client_request для MyLift (менеджер по
        | ней пишет КП).
        |
        | Match: sender_pattern AND marker_pattern (оба должны совпасть).
        | Action: category=client_request, confidence=1.0, intent=null,
        |         reasoning="Trusted partner override: <name>".
        */
        'trusted_partners' => [
            [
                'name' => 'Liftway-saas',
                'sender_pattern' => '/@(liftway\.store|liftway\.ru)$/i',
                // Liftway — бизнес-канал клиентских запросов: клиенты пишут
                // нам ЧЕРЕЗ их систему («Прошу счёт M08977 — 1шт»,
                // «Запрос на подтверждение — ЗК-2026-0288» и т.п.).
                // Достаточно ОДНОГО совпадения из списка (OR-match):
                //  - LZ-REQ-NNNN: исторический код Liftway-saas.
                //  - ЗК-YYYY-NNNN: новый формат «заказ» (наблюдается с 2026-05-22).
                //  - M\d{4,}: упоминание нашего внутреннего M-SKU (M08977,
                //    M02016 и т.п.) — клиент указывает позицию из нашего каталога.
                //  - «прошу/просим/выставить … счёт»: явная просьба
                //    клиента на выставление счёта по позициям.
                //
                // Если придёт сервисное письмо от Liftway (нам выставленный
                // счёт за их SaaS-подписку) — маркеров не будет, остаётся
                // обычная LLM-классификация (там вероятнее всего irrelevant).
                'marker_patterns' => [
                    '/\b(LZ-REQ-\d+|ЗК-\d{4}-\d+)\b/u',
                    '/\bM\d{4,}\b/u',
                    '/(?:прошу|просим|выставить)[^.\n]{0,30}счё?т/iu',
                ],
            ],
        ],
    ],

    /*
    | Phase 4: настройки отправки КП (Quotation) клиенту через ComposeForm.
    | См. App\Livewire\Requests\Quotations\Editor::sendQuotation.
    */
    'quotations' => [
        /*
        | Шаблон тела письма при отправке КП. Plain-text. Placeholders:
        |   {client_name}     — имя клиента, если похоже на человека (ClientText::personName);
        |                       иначе «Здравствуйте, {client_name}!» → «Здравствуйте!»
        |   {internal_code}   — код заявки M-YYYY-NNNN
        |   {quotation_code}  — Quotation.internal_code + версия (vN)
        |   {total}           — total ₽: «125 400,00»
        |   {valid_until}     — дата действия КП DD.MM.YYYY
        |   {sender_name}     — имя менеджера-отправителя
        | Подпись («С уважением» + имя) в шаблон не пишем: её добавляет
        | OutgoingMailMimeBuilder ко всем письмам — иначе в письме две подписи.
        */
        'email_body_template' => env('QUOTATION_EMAIL_BODY_TEMPLATE')
            ?: "Здравствуйте, {client_name}!\n\nВысылаем коммерческое предложение по запросу {internal_code} (КП {quotation_code}).\n\nИтого: {total} ₽ (вкл. НДС).\nСрок действия: {valid_until}.",
    ],

    /*
    | Phase 4: настройки счетов.
    | См. App\Services\Invoices\InvoiceService и InvoicesCheckExpiryCommand.
    */
    'invoices' => [
        /*
        | Срок действия счёта по умолчанию (рабочих дней с учётом
        | российского производственного календаря — см. config/russian_calendar.php).
        | Менеджер может изменить в диалоге выставления.
        */
        'default_validity_business_days' => (int) env('INVOICE_DEFAULT_VALIDITY_BUSINESS_DAYS', 5),
    ],

    /*
    | Автоматические уведомления клиенту (Phase 6). Пороги для «оживляющего»
    | письма по падению цены (ClientNotificationType::RevivalOffer). Значения —
    | дефолты для SettingsService (ключи notifications.revival.*), которые
    | admin может переопределить в Настройках без правки кода.
    */
    'notifications' => [
        'revival' => [
            // За сколько дней назад берём проигранные (closed_lost) заявки.
            'period_days' => (int) env('REVIVAL_PERIOD_DAYS', 14),
            // Минимальное падение цены позиции (%), чтобы счесть КП устаревшим.
            'drop_threshold_pct' => (float) env('REVIVAL_DROP_THRESHOLD_PCT', 10),
            // Фраза-подсказка, которую просим написать клиента в ответ.
            'reply_keyword' => env('REVIVAL_REPLY_KEYWORD', 'прислать новое КП'),
        ],
    ],

    /*
    | Phase 1.10: state-machine заявок (Foundation §5.4).
    | См. RequestPauseService и `requests:resume-paused` cron.
    */
    'requests' => [
        // Максимальная длительность паузы (дней с сегодняшней даты).
        // Foundation §5.4: «по умолчанию 21 день (3 недели)».
        'max_pause_days' => (int) env('REQUESTS_MAX_PAUSE_DAYS', 21),
        // Другие открытые заявки клиента за столько дней — позиция из ответа, которая уже в одной из них, не
        // дописывается сама (App\Services\Request\ClientOtherRequests, MZ2026-04290).
        'other_open_days' => (int) env('REQUESTS_OTHER_OPEN_DAYS', 90),
    ],

    /*
    | Модуль поставщиков (Фаза 3.5): авто-напоминания молчащим поставщикам по
    | открытым запросам расценки (RFQ). См. SupplierReminderService +
    | `suppliers:remind` cron.
    */
    'suppliers' => [
        'reminder' => [
            'enabled' => (bool) env('SUPPLIER_REMINDER_ENABLED', true),
            // Через сколько дней тишины после RFQ слать первое напоминание.
            'first_after_days' => (int) env('SUPPLIER_REMINDER_FIRST_AFTER_DAYS', 3),
            // Интервал между напоминаниями (дней).
            'interval_days' => (int) env('SUPPLIER_REMINDER_INTERVAL_DAYS', 3),
            // Максимум напоминаний на один запрос.
            'max' => (int) env('SUPPLIER_REMINDER_MAX', 2),
        ],
    ],

    // YML-фид «Цены и наличие» для площадки LazyLift/Liftway (MyLift-поставщик).
    // Цена фида = purchase_price × markup. Дефолт 1.15 (закупка + 15%).
    'liftway_feed' => [
        'markup' => (float) env('LIFTWAY_FEED_MARKUP', 1.15),
        // Лимит позиций в ТЕСТОВОМ фиде полной карточки (full.yml). 0 = без лимита.
        'full_limit' => (int) env('LIFTWAY_FEED_FULL_LIMIT', 100),
        // Дефолтный срок поставки (РАБОЧИХ дней) для актуальных под-заказных
        // позиций (в наличии 0, цена актуальна), у которых в 1С срок не указан.
        // Отдаётся в фид как <param name="СрокПоставки">.
        'default_lead_work_days' => (int) env('LIFTWAY_FEED_DEFAULT_LEAD_WORK_DAYS', 50),
    ],

    /*
    | Налоговые ставки. Используются в UI карточки заявки для расчёта
    | итога по каталожным ценам. Меняем через env, если законодательство
    | сдвинет ставку — без правки кода.
    */
    'tax' => [
        // Стандартная ставка НДС в процентах (целое или дробное число).
        // 2019-2026: 20%; 2026+: 22%. Регулируется НК РФ ст. 164.
        'vat_percent' => (float) env('VAT_PERCENT', 22),
    ],

    /*
    | Ценообразование. Спец-режим «Себестоимость + наценка» для отдельных
    | покупателей (Organization::pricing_mode = cost_plus). Цена = закупочная
    | (catalog purchase_price) × (1 + markup/100), БЕЗ пола price_min.
    | См. QuotationService::recalcTotals и App\Enums\OrganizationPricingMode.
    */
    'pricing' => [
        // Глобальная наценка (%) для режима cost_plus. Фиксированная, одна на всех
        // cost_plus-покупателей. Меняем через env без правки кода.
        'cost_plus_markup' => (float) env('PRICING_COST_PLUS_MARKUP', 15),
        // Сторож цены для cost_plus-покупателей (CostPlusPriceGuard): письмо
        // менеджеру, если в его КП/счёте цена выше «закупка + наценка» больше
        // чем на этот допуск (доля). Проверяем только свежие документы.
        'cost_plus_guard_tolerance' => (float) env('PRICING_COST_PLUS_GUARD_TOLERANCE', 0.02),
        'cost_plus_guard_max_age_days' => (int) env('PRICING_COST_PLUS_GUARD_MAX_AGE_DAYS', 3),
        // Разница по документу меньше этой суммы (₽) — не пишем: 16 ₽ на строке это шум.
        'cost_plus_guard_min_rub' => (float) env('PRICING_COST_PLUS_GUARD_MIN_RUB', 500),
        // Строки с неактуальной ценой каталога ждут импорта из 1С (менеджер
        // обновил закупку в 1С, до нас ещё не дошло). Не стала актуальной за
        // столько дней — проверку снимаем без письма.
        'cost_plus_guard_pending_days' => (int) env('PRICING_COST_PLUS_GUARD_PENDING_DAYS', 7),
    ],

    /*
    | Распределение заявок. См. AssignmentService::pickWeightedLeastLoadedManager.
    | РОП может переопределить через UI «Настройки» — DB-override.
    */
    // Режим наблюдения раздачи (AssignmentService::commit): true — система только предлагает менеджера
    // (parsing_meta.assignment_suggestion + лог), заявка остаётся без ответственного. Перезапуск 05.11.2026.
    'assignment_observe' => (bool) env('ASSIGNMENT_OBSERVE', false),

    'assignment' => [
        // Адреса-агрегаторы (не конечный клиент): веб-форма сайта, маркетплейсы.
        // За одним таким From стоят РАЗНЫЕ конечные клиенты, поэтому client-
        // sticky «один клиент → один менеджер» по ним НЕ применяется (иначе все
        // заявки сваливаются одному). Round-robin распределяет их равномерно;
        // catalog/text sticky продолжают работать. Кейс: order@myzip.ru.
        'non_sticky_client_emails' => array_values(array_filter(array_map(
            fn ($e) => mb_strtolower(trim((string) $e)),
            explode(',', (string) env('ASSIGNMENT_NON_STICKY_CLIENT_EMAILS', 'order@myzip.ru')),
        ))),

        // Окно для sticky по НОРМАЛИЗОВАННЫМ артикулам (Level 3, ItemTokenizer):
        // парная заявка на ту же позицию приходит в пределах нескольких дней
        // (клиент напрямую + та же заявка с площадки). Открытая заявка
        // двухмесячной давности новую к себе притягивать не должна — иначе
        // популярная позиция навсегда закрепляется за одним менеджером.
        'text_sticky_window_days' => (int) env('ASSIGNMENT_TEXT_STICKY_WINDOW_DAYS', 30),

        // Коэффициент скорости догона для новичков / отстающих по нагрузке.
        // 1.0 = плоская раздача (все одинаково), 2.0 = новичок получает ×2
        // от самого загруженного, 5.0 = ×5. Чем больше — тем быстрее
        // новичок догонит. Формула: coef = 1 + (X-1) × (max-load)/(max-min).
        // Рекомендуемый диапазон 1.5..3.0.
        'newbie_boost' => (float) env('ASSIGNMENT_NEWBIE_BOOST', 2.0),

        // Вес статуса в подсчёте нагрузки для round-robin. Идея: чем дальше
        // заявка по воронке, тем меньше «живой» нагрузки на менеджера она
        // создаёт — основная работа по идентификации уже сделана, остаётся
        // контроль/общение. Иначе продуктивный менеджер, доведший много
        // сделок до КП/счёта, выглядит «перегруженным» и перестаёт получать
        // новые лиды (кейс Якубовича 2026-06-09). Не перечисленный open-статус
        // считается за 1.0. Закрытые/paused в нагрузку не входят вообще.
        // См. AssignmentService::pickWeightedLeastLoadedManager.
        'status_load_weights' => [
            'new' => 1.0,
            'assigned' => 1.0,
            'in_progress' => 1.0,
            'awaiting_client_clarification' => 1.0, // ещё уточняем — идентификация не завершена
            'postponed_until' => 0.5,
            'quoted' => 0.5,                         // КП выдано
            'under_review' => 0.5,                   // клиент согласует КП
            'awaiting_invoice' => 0.5,              // согласовано, ждёт счёт
            'invoiced' => 0.25,                      // счёт выставлен
            'paid' => 0.25,                          // оплачено (почти закрыто)
        ],

        // Гладкое распределение заявок по ПРОПУСКНОЙ СПОСОБНОСТИ менеджера
        // (anti «закрыл всё → получил лавину»). Идея: кормить тех, кто реально
        // быстрее разгребает. Каждому считаем «капасити-вес»:
        //   targetWeight = effCloseRate × quota / (liveLoad + K)
        // где effCloseRate — закрытые заявки (успех+потеря) за period_days
        // (ОСНОВНОЙ сигнал — темп работы за ощутимый период; для новичков с 0
        // закрытий берём base_close_rate), liveLoad — взвешенная текущая
        // нагрузка (демпфер: завалённого сейчас не перегружаем), quota =
        // load_weight/100. Раздача — пропорционально весу через
        // (получено_сегодня / targetWeight) → поток размазывается в течение
        // дня без всплесков, быстрый закрывальщик получает больше плавно.
        // См. AssignmentService::pickBalancedManager.
        'distribution' => [
            // Период подсчёта скорости закрытия (дней).
            'period_days' => (int) env('ASSIGNMENT_PERIOD_DAYS', 14),
            // Базовая скорость закрытия за период для тех, у кого 0 закрытий
            // (новичок / вышел из отпуска) — чтобы получали стартовый поток
            // и могли разогнаться. Масштабируется на quota.
            'base_close_rate' => (float) env('ASSIGNMENT_BASE_CLOSE_RATE', 10),
            // Сглаживающая константа K (демпфер деления при малой текущей
            // нагрузке; меньше K — сильнее приоритет недозагруженным).
            'smoothing_k' => (float) env('ASSIGNMENT_SMOOTHING_K', 30),
            // Микс трёх сигналов в итоговый капасити-вес (нормированные доли):
            //   weight — поровну по load_weight (база/floor, никто не в нуле);
            //   load   — по текущей нагрузке (недозагруженным больше);
            //   speed  — по скорости закрытия за период (быстрым больше).
            // Сумма ≈ 1.0. По ТЗ заказчика 0.2 / 0.4 / 0.4.
            'mix' => [
                'weight' => (float) env('ASSIGNMENT_MIX_WEIGHT', 0.2),
                'load' => (float) env('ASSIGNMENT_MIX_LOAD', 0.4),
                'speed' => (float) env('ASSIGNMENT_MIX_SPEED', 0.4),
            ],
        ],
    ],

    'dealer' => [
        // Порог авто-пометки «дилерского» email. Если у одного client_email
        // пришло столько заявок или больше за окно `auto_window_days` (любой
        // статус) — он автоматически помечается и client-sticky (1b) для него
        // отключается. Catalog/text-sticky продолжают работать. 0 — выключить
        // автопометку. Окно вместо «N одновременно открытых» ловит и
        // дистрибьюторов с быстрым оборотом (быстро закрывают сделки, поэтому
        // одновременно открытых мало, но общий поток большой).
        'auto_threshold' => (int) env('DEALER_AUTO_THRESHOLD', 8),
        // Скользящее окно в днях для подсчёта потока заявок. 0/отрицательное —
        // без окна (по всей истории).
        'auto_window_days' => (int) env('DEALER_AUTO_WINDOW_DAYS', 30),
    ],

    'company' => [
        // Реквизиты исполнителя в шапке КП и других исходящих документов.
        // Snapshot пишется в `quotations.snapshot_company` jsonb при отправке
        // — исторические КП immutable даже если потом config поменяется.
        'legal_name' => 'ООО "Мой Лифт"',
        'short_name' => 'Мой ЗиП',
        'inn' => '7715802492',
        /*
         * ВСЕ наши ИНН, от которых мы продаём. Разбор реквизитов покупателя
         * считает покупателем любой ИНН, кроме наших, — и счёт физлицу, где
         * продавцом стоит наше второе юрлицо (ИП Роденков), заводил это
         * юрлицо в реестр клиентов и цеплял к адресам заказчиков.
         * Задаётся через COMPANY_OWN_INNS (через запятую).
         */
        'own_inns' => array_values(array_filter(array_map(
            fn ($v) => preg_replace('/\D+/', '', trim((string) $v)),
            explode(',', (string) env('COMPANY_OWN_INNS', '7715802492,771519349487')),
        ))),
        'kpp' => '770101001',
        'postal_code' => '105082',
        'address' => 'Город Москва, вн.тер.г. муниципальный округ Басманный, ул. Большая Почтовая, д. № 26В, стр. 1, помещ. 1П',
        'phone' => '+7 (800) 333-64-72',
        'email' => 'info@mylift.ru',
        // Оператор ЭДО + идентификатор участника. Показывается в email-подписи
        // менеджеров (EmailSignatureService). Сменился 2026-08-05: Диадок →
        // Калуга.Астрал. Название оператора вынесено в edo_operator, чтобы
        // меняться в одном месте (не хардкодом в сервисе).
        'edo_operator' => 'Калуга.Астрал',
        'edo_id' => '2AEDA49A6C3-1F70-4E9B-8F17-2177F3F8BE7F',
        'director_name' => 'Боев А. И.',
        'director_title' => 'Генеральный директор',
        // Логотип/бренд-блок справа в шапке PDF.
        'brand_tagline' => 'Запасные части и принадлежности для лифтов и эскалаторов',
        'brand_address' => '127549, Москва, ул. Бибиревская, д.2, кор.1, офис 104',
        'brand_phone' => '+7 (495) 565 37 72',
        'brand_email' => 'info@myZiP.ru',

        // Поля для email-подписи (2026-05-21, EmailSignatureService).
        // Общая часть всех писем менеджеров; персональная часть берётся
        // из User (name, name_en, email, phone_extension, mobile_phone).
        'signature' => [
            'tagline_ru' => 'Мой ЗиП · Запчасти для лифтов и эскалаторов',
            'tagline_en' => 'Spare parts for elevators and escalators',
            'office_phone' => '+7 (495) 565-37-72',
            'free_phone' => '8 (800) 333-64-72',
            'general_email' => 'info@myzip.ru',
            'websites' => ['myzip.ru', 'mylift.ru'],
            // http(s) URL логотипа. Используется двояко:
            //  - как <img src> в HTML-подписи для CRM-превью в браузере;
            //  - его path резолвится в локальный public/-файл, который
            //    OutgoingMailMimeBuilder встраивает inline-вложением (CID).
            // В реальном письме src заменяется на cid:-ссылку — Gmail вырезает
            // data:image base64, а внешние картинки часть клиентов прячет.
            // ТОЛЬКО PNG: SVG почтовые клиенты не рендерят.
            'logo_url' => env('SIGNATURE_LOGO_URL', 'https://mzcorp.ru/assets/logo-myzip-email.png'),
            'brand_color' => '#D32027',
        ],
    ],

    /*
    | IQOT — анализ цен конкурентов (Public API v1, порт интеграции из LazyLift).
    | base_url/timeout — инфраструктура (env). Остальные ключи (enabled, api_key,
    | daily_limit, report_fresh_days, root_category) редактируются в UI «Настройки»
    | (app_settings, ключи iqot.*); значения ниже — fallback-дефолты.
    | См. app/Services/Iqot/IqotApiService.php.
    */
    // QuoteParts — отдельная платформа работы с поставщиками (quoteparts.ru). mzcorp — её
    // клиент через API: передаёт пул позиций (часть карточки + закупки 1С) и держит его
    // в актуальном состоянии. Ключ API выдаёт QuoteParts (qp:api-token:create).
    // Запросы поставщикам письмом из заявки (панель «Поставщики»).
    'supplier_dispatch' => [
        // Те же позиции заявки тому же поставщику за это окно (мин) повторно не уходят.
        'duplicate_window_min' => (int) env('SUPPLIER_DISPATCH_DUPLICATE_WINDOW_MIN', 30),
        // Рассылка уходит фоновой задачей (письмо — до минуты, страница ждёт 60 с).
        'queue' => env('SUPPLIER_DISPATCH_QUEUE', 'default'),
    ],

    // Очистка фона фото каталога (раздел «Фото»): Clipping Magic, HTTP Basic — id и секрет ключа API.
    // test=true — бесплатно, но результат с водяным знаком сервиса (в каталог такие не пишем).
    'clippingmagic' => [
        'url' => env('CLIPPINGMAGIC_URL', 'https://clippingmagic.com/api/v1'),
        'id' => env('CLIPPINGMAGIC_API_ID', ''),
        'secret' => env('CLIPPINGMAGIC_API_SECRET', ''),
        'test' => (bool) env('CLIPPINGMAGIC_TEST', false),
        'timeout' => (int) env('CLIPPINGMAGIC_TIMEOUT', 35),
        // Белый фон, JPEG (решение 23.10.2026).
        'background' => env('CLIPPINGMAGIC_BACKGROUND', '#FFFFFF'),
        'jpeg_quality' => (int) env('CLIPPINGMAGIC_JPEG_QUALITY', 90),
    ],

    'quoteparts' => [
        'url' => env('QUOTEPARTS_URL', 'https://quoteparts.ru'),
        // Ящик внесистемных поставщиков: запросы им QuoteParts шлёт с него; подключается входом через Яндекс
        // (вкладка «Пилот» раздела QuoteParts), токены — в QuoteParts, в почте mzCorp его нет.
        'offsystem_mailbox' => env('QUOTEPARTS_OFFSYSTEM_MAILBOX', 'orders@myzip.ru'),
        // Ящик, с которого QuoteParts шлёт свои письма системным поставщикам (принявшим приглашение) —
        // только для подписи в интерфейсе («системный / внесистемный» в карточке поставщика).
        'platform_mailbox' => env('QUOTEPARTS_PLATFORM_MAILBOX', 'myzip@quoteparts.net'),
        'token' => env('QUOTEPARTS_API_TOKEN', ''),
        'timeout' => (int) env('QUOTEPARTS_TIMEOUT', 30),
        // Создание запроса поставщикам (POST /rfqs): QuoteParts сразу рассылает письма, из orders@ — по одному, 30 с и дольше.
        // Ждём долго и НЕ повторяем: с 10.11 по 03.12.2026 повтор после 30 с создал 29 запросов-двойников — поставщики
        // получили письмо дважды, а ответы на первый в заявку не попадали (MZ2026-03813, QP-THANZ5).
        'create_timeout' => (int) env('QUOTEPARTS_CREATE_TIMEOUT', 180),
        // Фоновое обновление запросов (SyncQuotePartsRfqsJob): не больше стольких обращений в минуту — лимит API
        // QuoteParts общий на ключ, и подряд идущее обновление отнимало его у отправки менеджера (429).
        'refresh_per_minute' => (int) env('QUOTEPARTS_REFRESH_PER_MINUTE', 60),
        // Сколько позиций в одном запросе sync (лимит API — 500).
        // Позиций в одном items/sync: QuoteParts тратит ~0,15 с на позицию (удалённая БД), пачка
        // должна укладываться в sync_timeout с запасом.
        'batch' => (int) env('QUOTEPARTS_BATCH', 50),
        'sync_timeout' => (int) env('QUOTEPARTS_SYNC_TIMEOUT', 120),
        // Вложения запроса (фото позиций, файлы) — суммарно, до base64; лимит платформы 20 МБ.
        'attachments_max_bytes' => (int) env('QUOTEPARTS_ATTACHMENTS_MAX_BYTES', 15 * 1024 * 1024),
        // Главный выключатель канала «Запрос через QuoteParts» (переопределяется в Настройках).
        'rfq_enabled' => (bool) env('QUOTEPARTS_RFQ_ENABLED', false),
        // Подпись уведомлений QuoteParts (POST /api/quoteparts/webhook): HMAC-SHA256 «timestamp.body».
        'webhook_secret' => env('QUOTEPARTS_WEBHOOK_SECRET', ''),
        // Насколько старым может быть уведомление (защита от повтора перехваченного), секунд.
        'webhook_tolerance' => (int) env('QUOTEPARTS_WEBHOOK_TOLERANCE', 300),
    ],

    'iqot' => [
        'base_url' => env('IQOT_BASE_URL', 'https://iqot.ru/api/v1'),
        'timeout' => (int) env('IQOT_TIMEOUT', 30),
        // Поллинг submissions (iqot:poll): троттлим запросы и останавливаем
        // прогон при rate-limit, чтобы не выгребать лимит IQOT залпом и не
        // засорять лог сериями 429. retry_after_cap_s — потолок ожидания по
        // Retry-After внутри HTTP-ретраев.
        // Лимит IQOT — 60 запросов в минуту на ключ (все методы вместе): пауза > 1 с между
        // запросами, не больше 60 заявок за прогон (до двух запросов на заявку).
        'poll' => [
            'inter_request_ms' => (int) env('IQOT_POLL_INTER_REQUEST_MS', 1100),
            'max_per_run' => (int) env('IQOT_POLL_MAX_PER_RUN', 60),
            'retry_after_cap_s' => (int) env('IQOT_POLL_RETRY_AFTER_CAP_S', 8),
        ],
        'enabled' => (bool) env('IQOT_ENABLED', false),
        'api_key' => env('IQOT_API_KEY', ''),
        // Режим работы: monitoring — мониторинг цен «Гибрид» по «К актуализации»
        // (iqot:monitoring); submissions — прежние заявки на КП пачками (iqot:dispatch).
        'mode' => env('IQOT_MODE', 'monitoring'),
        'monitoring' => [
            'name' => env('IQOT_MONITORING_NAME', 'mzCorp — позиции к актуализации'),
            'target_freshness_days' => (int) env('IQOT_MONITORING_FRESHNESS_DAYS', 30),
            'site_refresh_days' => (int) env('IQOT_MONITORING_SITE_REFRESH_DAYS', 14),
            // IQOT просит забирать цены не чаще раза в час.
            'prices_min_interval_min' => (int) env('IQOT_MONITORING_PRICES_MIN_INTERVAL_MIN', 50),
            // «Позиция в рынке» (IqotMarketPositionService): «в рынке» — наша цена в пределах медианы ± столько %.
            'market_band_pct' => (float) env('IQOT_MARKET_BAND_PCT', 10),
            // Авто-«сомнительно» (IqotFeedbackService): наша цена в N раз дороже самой высокой цены рынка или в N раз
            // дешевле самой низкой — почти всегда сопоставлен не тот товар; позиция уходит в IQOT на перепроверку.
            // Повторно — только если цены рынка с тех пор менялись и не чаще раза в doubtful_repeat_days.
            'doubtful_ratio' => (float) env('IQOT_DOUBTFUL_RATIO', 3),
            'doubtful_repeat_days' => (int) env('IQOT_DOUBTFUL_REPEAT_DAYS', 14),
            // IQOT столько раз перепроверил позицию и ничего не снял и не поменял — больше автоматом не отправляем.
            // «Сомнительно» и по продажам: продали дороже максимума рынка в столько раз — рынок, похоже, не тот (10.12.2026).
            'sold_above_ratio' => (float) env('IQOT_DOUBTFUL_SOLD_ABOVE', 1.5),
            'sold_window_days' => (int) env('IQOT_DOUBTFUL_SOLD_DAYS', 365),
            'doubtful_max_fruitless' => (int) env('IQOT_DOUBTFUL_MAX_FRUITLESS', 2),
            // Лента «по ценам»: границы диапазонов цены каталога, ₽ (с НДС) — до 1 000, 1 000–4 000, … от 100 000.
            'price_ranges' => array_map('floatval', explode(',', (string) env('IQOT_MARKET_PRICE_RANGES', '1000,4000,25000,100000'))),
        ],
        // Дневной лимит позиций на анализ (защита баланса). 0 = не отправлять.
        'daily_limit' => (int) env('IQOT_DAILY_LIMIT', 50),
        // Число заходов крона в день (окно 8–18). daily_limit делится на это
        // число = порция за один заход (чтобы не израсходовать лимит сразу).
        // Должно соответствовать расписанию iqot:dispatch в routes/console.php.
        'runs_per_day' => (int) env('IQOT_RUNS_PER_DAY', 6),
        // Окно актуальности отчёта: позиция со свежим отчётом не пере-анализируется.
        'report_fresh_days' => (int) env('IQOT_REPORT_FRESH_DAYS', 90),
        // Корневая категория (client_category.path[0]) для каждой позиции.
        'root_category' => env('IQOT_ROOT_CATEGORY', 'Лифтовое оборудование'),
        // Приблизительные курсы валют → рубль для сравнения офферов IQOT.
        // Офферы приходят в разных валютах (currency: USD/EUR/CNY/RUB); без
        // конвертации «80 USD» ошибочно сравнивается как «80 ₽». Курс ручной
        // (не онлайн-котировка), редактируется в Настройках (iqot.fx_*).
        // См. app/Services/Iqot/IqotCurrencyConverter.php.
        'fx_rates' => [
            'USD' => (float) env('IQOT_FX_USD', 90),
            'EUR' => (float) env('IQOT_FX_EUR', 100),
            'CNY' => (float) env('IQOT_FX_CNY', 12.5),
        ],
        // Источник дневных курсов для команды iqot:update-fx-rates (ЦБ РФ,
        // без ключа). См. app/Services/Iqot/CbrFxRateProvider.php.
        'fx_source_url' => env('IQOT_FX_SOURCE_URL', 'https://www.cbr.ru/scripts/XML_daily.asp'),
        // Подсветка позиций, требующих пересмотра цены, в списке с готовым
        // отчётом. Флаг ставится, когда наша цена на min_rank-м месте ИЛИ ниже
        // И отклонение от лучшей цены IQOT (без НДС) больше min_deviation_pct %.
        // См. IqotPosition::pricingAttention().
        'attention' => [
            'min_rank' => (int) env('IQOT_ATTENTION_MIN_RANK', 3),
            'min_deviation_pct' => (float) env('IQOT_ATTENTION_MIN_DEVIATION_PCT', 10),
        ],
        // «Кричащий» (критический) алерт — приоритет работы по ценообразованию:
        // наша цена в топ-N% самых дорогих на рынке ПРИ выборке ≥ min_suppliers
        // поставщиков. Такая строка подсвечивается фоном и поднимается наверх.
        // См. IqotPosition::isCriticalPricing().
        'critical' => [
            'top_pct' => (float) env('IQOT_CRITICAL_TOP_PCT', 20),
            'min_suppliers' => (int) env('IQOT_CRITICAL_MIN_SUPPLIERS', 4),
        ],
    ],

    // Ручная синхронизация каталога (раздел «Синхронизация каталога»): цена из выгрузки 1С
    // держится столько дней, если выгрузка mylift так и не догнала её.
    'catalog_manual_sync' => [
        'hold_days' => (int) env('CATALOG_MANUAL_SYNC_HOLD_DAYS', 14),
    ],

    // Кэш фото каталога (App\Services\Catalog\CatalogPhotoCache): ссылка сменилась — качаем сразу, та же — перепроверяем
    // раз в столько дней (фото могли заменить в 1С под той же ссылкой).
    'catalog_photo' => [
        'max_age_days' => (int) env('CATALOG_PHOTO_MAX_AGE_DAYS', 7),
    ],

    'catalog_sync' => [
        // Public URL до .mdb (mylift.ru/getxfile.php?id=...). Команда
        // catalog:sync-from-url HEAD-проверяет Last-Modified и SHA-256,
        // pull'ит при изменении, конвертит mdb-export → CSV, дёргает
        // catalog:import --apply --encoding=utf-8.
        'url' => env('CATALOG_SYNC_URL'),
        // Имя таблицы в MDB, которую забираем (mdb-export <file> <table>).
        // Узнать у источника или через `mdb-tables file.mdb`.
        'table' => env('CATALOG_SYNC_TABLE', 'Каталог'),
        // Сколько последних снапшотов (mdb+csv) хранить в storage. Старые
        // удаляет ротация после каждого успешного pull'а.
        'keep_snapshots' => (int) env('CATALOG_SYNC_KEEP', 7),
        // catalog:sync-from-url падает, а последний успешный прогон был больше
        // N часов назад → уведомление админам (колокольчик + почта), не чаще раза в сутки.
        'alert_stale_hours' => (int) env('CATALOG_SYNC_ALERT_HOURS', 18),
    ],

    /*
     * Яндекс.Директ API v5 — товарные объявления по складским позициям.
     * Рекламируем только то, на что можем сразу дать цену: остаток > 0 и
     * is_price_actual. Протухла цена или кончился остаток — группа на паузу.
     *
     * Приложение «mzDirect» (Яндекс ID), право direct:api. Токен получается
     * один раз кодом подтверждения и живёт долго; refresh обязателен, иначе
     * синхронизация однажды встанет молча.
     */
    'yandex_direct' => [
        'client_id' => env('YANDEX_DIRECT_CLIENT_ID'),
        'client_secret' => env('YANDEX_DIRECT_CLIENT_SECRET'),
        'token' => env('YANDEX_DIRECT_TOKEN'),
        'refresh_token' => env('YANDEX_DIRECT_REFRESH_TOKEN'),
        // Песочница не требует одобренного полного доступа — там и отлаживаем.
        'sandbox' => (bool) env('YANDEX_DIRECT_SANDBOX', true),
        'endpoint' => env('YANDEX_DIRECT_SANDBOX', true)
            ? 'https://api-sandbox.direct.yandex.com/json/v5/'
            : 'https://api.direct.yandex.com/json/v5/',
        'oauth_authorize_url' => 'https://oauth.yandex.ru/authorize',
        'oauth_token_url' => 'https://oauth.yandex.ru/token',
        // Прогноз показов по фразе живёт только в старом Live v4: в v5 частоты
        // нет вовсе. Без него мы рекламируемся по строкам, которых никто не
        // набирает — замер 22.09.2026: 274 наши фразы из 382 с нулём показов.
        'forecast_url' => env('YANDEX_DIRECT_FORECAST_URL', 'https://api.direct.yandex.ru/live/v4/json/'),

        // Имя кампании-контейнера: все объявления по складу живут в ней одной.
        'campaign_name' => env('YANDEX_DIRECT_CAMPAIGN_NAME', 'Склад — запчасти (авто)'),
        // Модель для заголовков там, где правило даёт обрубок.
        'title_model' => env('YANDEX_DIRECT_TITLE_MODEL', 'gpt-4o-mini'),

        /*
         * Параметры создаваемой структуры. Кампания создаётся остановленной, а
         * объявления — черновиками, поэтому бюджет и ставка здесь означают
         * «во что это обойдётся, когда мы её запустим», а не текущий расход.
         */
        'region_ids' => env('YANDEX_DIRECT_REGION_IDS', '225'),   // 225 — Россия
        'daily_budget' => (float) env('YANDEX_DIRECT_DAILY_BUDGET', 300),
        'default_bid' => (float) env('YANDEX_DIRECT_DEFAULT_BID', 3),
        // Автотаргетинг Директ навязывает и останавливать не даёт — сбиваем
        // ему ставку до минимума, чтобы платить за свои узкие фразы.
        // Автотаргетинг подбирает запросы по самой карточке. Пока мы верили в
        // артикулы, ставка была заградительной (0,3 ₽); замер 22.09.2026
        // показал, что артикулы не ищут, и автотаргетинг стал рабочим каналом.
        'autotargeting_bid' => (float) env('YANDEX_DIRECT_AUTOTARGETING_BID', 12),
        // Категории автотаргетинга (EXACT, ALTERNATIVE, COMPETITOR, BROADER,
        // ACCESSORY; «узкие» Директ показывает всегда). 28.09.2026 — только
        // целевые: «широкие» давали 91% расхода на «кнопки» и «метизы».
        'autotargeting_categories' => env('YANDEX_DIRECT_AUTOTARGETING_CATEGORIES', 'EXACT'),
        // Параметры отслеживания кампании — метка Calltouch по его шаблону
        // (Интеграции → Яндекс Директ → «Разметка объявлений»). utm в ссылках
        // объявлений ставит конвейер сам, здесь только calltouch_tm.
        'tracking_params' => env('YANDEX_DIRECT_TRACKING_PARAMS',
            'calltouch_tm=yd_c:{campaign_id}_gb:{gbid}_ad:{ad_id}_ph:{phrase_id}_st:{source_type}_pt:{position_type}'
            .'_p:{position}_s:{source}_dt:{device_type}_reg:{region_id}_ret:{retargeting_id}_apt:{addphrasestext}'),
        'search_strategy' => env('YANDEX_DIRECT_SEARCH_STRATEGY', 'HIGHEST_POSITION'),

        /*
         * YML-фид товарной кампании. В нём только позиции «остаток > 0 и цена
         * актуальна» — те, по которым клиент получит цену сразу. Адрес закрыт
         * токеном: фид раскрывает розничные цены, которых на сайте анонимному
         * посетителю не видно.
         */
        'feed' => [
            'token' => env('YANDEX_DIRECT_FEED_TOKEN'),
            'shop_url' => env('YANDEX_DIRECT_FEED_SHOP_URL', 'https://myzip.ru'),
            'product_url' => env(
                'YANDEX_DIRECT_FEED_PRODUCT_URL',
                'https://www.mylift.ru/ru/?com=shop&srv=product&code={sku}',
            ),
            'utm_source' => env('YANDEX_DIRECT_FEED_UTM_SOURCE', 'yandex'),
            'utm_medium' => env('YANDEX_DIRECT_FEED_UTM_MEDIUM', 'cpc'),
            'utm_campaign' => env('YANDEX_DIRECT_FEED_UTM_CAMPAIGN', 'direct_products'),
        ],
    ],

    /*
    | Картина заявки (App\Services\Request\Picture): текущее состояние заявки — позиции и работа по ним, кто кому что
    | должен, хроника — отправная точка для совета ИИ менеджеру («Мой план»). Собирается фоном по событиям заявки
    | (RequestActivityService::touch) не чаще раза в debounce_seconds; заявки, созданные раньше since, не собираются.
    */
    'request_picture' => [
        'enabled' => (bool) env('REQUEST_PICTURE_ENABLED', true),
        'since' => env('REQUEST_PICTURE_SINCE', '2026-11-09'),
        // Первый шаг новой заявки — «Проверить позиции и подбор» (до КП, цен, счёта): с этой даты, чтобы старые открытые
        // заявки без КП разом не получили этот шаг.
        'check_items_since' => env('REQUEST_PICTURE_CHECK_ITEMS_SINCE', '2026-12-01 16:09'),
        'debounce_seconds' => (int) env('REQUEST_PICTURE_DEBOUNCE_SECONDS', 10),
        // Разбор переписки моделью (вопросы, утверждения, цепочки) — задачей в очереди heavy при новых письмах.
        'dialog_enabled' => (bool) env('REQUEST_PICTURE_DIALOG_ENABLED', true),
        // Менеджер не сделал рекомендованное за столько рабочих дней — «ничего за срок» (StepOutcomeService).
        'outcome_days' => (int) env('REQUEST_PICTURE_OUTCOME_DAYS', 2),
        // Совет «напомнить» — когда прошло столько дней (RequestNextStepRules); оплата — за столько дней до срока счёта.
        'remind_days' => [
            'quote_decision' => (float) env('REQUEST_PICTURE_REMIND_QUOTE_DAYS', 3),
            'client_answer' => (float) env('REQUEST_PICTURE_REMIND_ANSWER_DAYS', 2),
            'supplier_price' => (float) env('REQUEST_PICTURE_REMIND_SUPPLIER_DAYS', 2),
            'payment_due' => (float) env('REQUEST_PICTURE_REMIND_PAYMENT_DAYS', 1),
            // Клиент пообещал оплатить («сейчас оплатим») — столько дней ждём, не напоминаем.
            'payment_promise' => (float) env('REQUEST_PICTURE_REMIND_PROMISE_DAYS', 2),
        ],
    ],

    /*
    | Пошаговый разбор переписки заявки (App\Services\Request\Dialog\RequestDialogService): письмо за письмом — суть
    | письма, решающая модель, правила кода. В тени рядом с картиной: на план не влияет, «чей ход» сверяется командой
    | requests:dialog-compare. На письмо три вызова модели (суть дважды, решение).
    */
    // Очередь кураторов «Разбор шагов» (PictureReviewQueue): сколько случаев держать, сколько из них случайных, сколько дней ждать.
    'picture_review' => [
        'per_day' => (int) env('PICTURE_REVIEW_PER_DAY', 10),
        'random' => (int) env('PICTURE_REVIEW_RANDOM', 3),
        'expire_days' => (int) env('PICTURE_REVIEW_EXPIRE_DAYS', 7),
        'lookback_days' => (int) env('PICTURE_REVIEW_LOOKBACK_DAYS', 4),
        // Не больше стольких случаев из одного источника (расхождения, «не видно», «сделал другое»).
        'per_source' => (int) env('PICTURE_REVIEW_PER_SOURCE', 4),
        // Нынешняя картина пересобирается следом за чтением: её совет берём на столько минут позже.
        'live_lag_minutes' => (int) env('PICTURE_REVIEW_LIVE_LAG_MINUTES', 3),
    ],
    // Действия в системе, которых нет в переписке (RequestSignalRecorder): по ним считаются исходы шагов и работает тень.
    'request_signals' => [
        'enabled' => (bool) env('REQUEST_SIGNALS_ENABLED', true),
        'since' => env('REQUEST_SIGNALS_SINCE', '2026-11-09'),
    ],
    // Новое чтение писем v4 (LetterReadingService): закрытые вопросы → шаг по таблице. Работает рядом с боевой картиной.
    'request_reading' => [
        'enabled' => (bool) env('REQUEST_READING_ENABLED', false),
        'since' => env('REQUEST_READING_SINCE', '2026-12-18'),
        'model' => env('REQUEST_READING_MODEL', 'gpt-4o-mini'),
    ],
    'request_dialog' => [
        'enabled' => (bool) env('REQUEST_DIALOG_ENABLED', false),
        'since' => env('REQUEST_DIALOG_SINCE', '2026-11-09'),
        'model' => env('REQUEST_DIALOG_MODEL', 'gpt-4o-mini'),
        // Картинок письма, которые смотрит модель «сути» (фото позиций, таблички, скриншоты).
        'max_images' => (int) env('REQUEST_DIALOG_MAX_IMAGES', 6),
        // Писем за один запуск задачи (остальные — следующим запуском).
        'letters_per_run' => (int) env('REQUEST_DIALOG_LETTERS_PER_RUN', 6),
        // Сверка с реальностью (ShadowRealityCheck): через сколько рабочих дней смотрим, кто сдвинулся; порог точности
        // «чей ход» для переключения тени в бой (владелец продукта, 09.12.2026: 90%).
        'check_days' => (int) env('REQUEST_DIALOG_CHECK_DAYS', 3),
        'switch_threshold' => (float) env('REQUEST_DIALOG_SWITCH_THRESHOLD', 90),
    ],

];
