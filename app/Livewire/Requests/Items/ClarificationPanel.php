<?php

namespace App\Livewire\Requests\Items;

use App\Models\ClarificationBatch;
use App\Models\ClarificationQuestion;
use App\Models\Request as RequestModel;
use App\Models\RequestItem;
use App\Services\Mail\EmailDraftService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Foundation §6.2 — структурированные уточняющие вопросы клиенту.
 *
 * Менеджер видит панель внизу таба «Позиции»: за каждой позицией —
 * textarea «Вопрос клиенту», плюс «Общий вопрос». При нажатии
 * «📨 Сформировать письмо» создаются:
 *   1. ClarificationBatch (status=drafted)
 *   2. ClarificationQuestion rows (по непустым textarea)
 *   3. EmailMessage draft с предзаполненным body (генерируется из
 *      батча). В draft.detected_artifacts кладём marker
 *      `clarification_batch:<id>` чтобы ComposeForm::send знал что
 *      это clarification и применил post-send hook.
 *   4. Dispatch `clarification-letter-ready` → Detail переключает таб
 *      на «Переписка» и сам диспатчит open-draft → ComposeForm
 *      раскрывает форму с готовым письмом, оператор может править
 *      subject/body/attachments и нажать «Отправить».
 *
 * Visibility: только assigned manager + acting (delegation) +
 * privileged head_of_sales/director могут составлять. У secretary
 * вкладка-readonly, панель не показывается.
 */
class ClarificationPanel extends Component
{
    public int $requestId;

    /**
     * Map item_id → текст вопроса. Сериализуется в Livewire-сессии.
     * @var array<int, string>
     */
    public array $perItem = [];

    /**
     * Foundation §6.2 Phase D — Map item_id → target_slot_key
     * (последний slot из которого был добавлен вопрос). При formLetter
     * сохраняется в clarification_questions.target_slot_key — LLM-
     * матчер потом получит и направит enrichment suggestion в правильное
     * поле без угадывания.
     *
     * @var array<int, string>
     */
    public array $perItemSlotKey = [];

    /** Общий вопрос (не привязан к конкретной позиции). */
    public string $generalQuestion = '';

    public bool $expanded = false;

    public function mount(int $requestId): void
    {
        $this->requestId = $requestId;
    }

    public function toggle(): void
    {
        $this->expanded = ! $this->expanded;
    }

    /**
     * Foundation §6.2 + комбо-режим: карточка (slot / quick-chip /
     * free-text textarea) дёргает «+ спросить» — аппендим заполненный
     * template в `perItem[itemId]`. Если поле уже не пустое — пишем с
     * новой строки.
     *
     * NB: панель НЕ раскрываем автоматически — thin info-bar внизу сам
     * обновит счётчик. Раскрытие большого preview — только по явному
     * клику на «👁 Предпросмотр».
     *
     * Payload: {itemId, slotKey, slotLabel, template, itemName?}
     */
    #[On('clarification-add-slot-question')]
    public function addSlotQuestion(
        int $itemId,
        ?string $slotKey = null,
        ?string $slotLabel = null,
        ?string $template = null,
        ?string $itemName = null,
    ): void {
        $tpl = trim((string) $template);
        if ($tpl === '') {
            // Fallback по label: «Уточните <label>».
            $tpl = $slotLabel
                ? sprintf('Уточните, пожалуйста: %s.', mb_strtolower($slotLabel))
                : 'Уточните, пожалуйста, эту позицию.';
        }
        // Подстановка плейсхолдеров KB-шаблона. Источник истины ключей —
        // QuestionGenerationService::generate(): position_number, item_name,
        // brand, category_name. Раньше резолвили только {name}/{item} —
        // остальные ключи (особенно {position_number}) улетали в письмо
        // литералом. Здесь резолвим из RequestItem на лету; неизвестные/
        // пустые ключи заменяем на пустую строку, чтобы placeholder не
        // оказался в исходящем письме.
        $item = RequestItem::find($itemId);
        $resolvedItemName = $itemName !== null && $itemName !== ''
            ? $itemName
            : (string) ($item->parsed_name ?? '');
        $tpl = strtr($tpl, [
            '{position_number}' => (string) ($item->position ?? ''),
            '{item_name}' => $resolvedItemName,
            '{name}' => $resolvedItemName,
            '{item}' => $resolvedItemName,
            '{brand}' => (string) ($item->parsed_brand ?? ''),
            '{category_name}' => (string) ($item?->kbCategory?->name ?? $item?->category ?? ''),
        ]);

        // Safety net: если KB-шаблон содержит неизвестный плейсхолдер
        // (новый ключ, не описанный выше) — удалить его, чтобы литерал
        // вида «{xxx}» НИКОГДА не уехал в письмо клиенту. Заодно сжимаем
        // double-spaces, которые могут остаться после удаления.
        $tpl = (string) preg_replace('/\{[a-zA-Z_][a-zA-Z0-9_]*\}/u', '', $tpl);
        $tpl = (string) preg_replace('/[ \t]{2,}/u', ' ', $tpl);
        $tpl = trim($tpl);

        $current = trim((string) ($this->perItem[$itemId] ?? ''));
        $this->perItem[$itemId] = $current === ''
            ? $tpl
            : $current . "\n" . $tpl;

        // Phase D: запоминаем target slot для последующего матчинга ответа.
        // 'free' / 'quick:*' — не дают надёжного target, оставляем существующий
        // если уже был, иначе null. Базовые / KB слоты — перезаписываем.
        if ($slotKey !== null
            && $slotKey !== 'free'
            && ! str_starts_with($slotKey, 'quick:')
            && ! str_starts_with($slotKey, 'type:')) {
            $this->perItemSlotKey[$itemId] = $slotKey;
        }
    }

    /** Менеджер поправил текст вопроса в раскрытой позиции (PositionPanel); пустой — вопрос убран. */
    #[On('clarification-set-question')]
    public function setItemQuestion(int $itemId, ?string $text = null): void
    {
        $text = mb_substr(trim((string) $text), 0, 2000);
        if ($text === '') {
            $this->clearItemQuestion($itemId);
        } else {
            $this->perItem[$itemId] = $text;
        }
    }

    /**
     * Типовые вопросы по всем непривязанным позициям, по которым вопроса ещё нет: подбор остановился на
     * вариантах одной модели — его вопрос с вариантами из каталога; иначе — два главных вопроса для этого типа
     * детали (config/identification_hints.php, свод писем-уточнений менеджеров).
     */
    public function addTypicalForUnmatched(\App\Services\Catalog\IdentificationHintService $hints): void
    {
        $items = RequestItem::query()->where('request_id', $this->requestId)->where('is_active', true)
            ->whereNull('catalog_item_id')->orderBy('position')->get();
        $added = 0;
        foreach ($items as $item) {
            if (trim((string) ($this->perItem[$item->id] ?? '')) !== '') {
                continue;
            }
            $missing = (array) (($item->quality_assessment_payload ?? [])['catalog_missing']['items'] ?? []);
            if ($missing !== []) {
                foreach ($missing as $i => $m) {
                    $options = array_slice((array) ($m['options'] ?? []), 0, 10);
                    $this->addSlotQuestion($item->id, 'type:missing:'.$i, (string) ($m['name'] ?? ''),
                        trim((string) ($m['question'] ?? '')).($options !== [] ? ' (в каталоге есть: '.implode(', ', $options).')' : ''));
                }
                $added++;

                continue;
            }
            $hint = $hints->forItem($item);
            if ($hint === null) {
                continue;
            }
            $toAsk = \App\Services\Catalog\IdentificationHintService::toAsk($hint);
            if ($toAsk === []) {
                continue; // всё нужное для опознания уже есть
            }
            foreach (array_slice($toAsk, 0, 2) as $i => $h) {
                $this->addSlotQuestion($item->id, 'type:'.$hint['key'].':'.$i, $h['label'], $h['question']);
            }
            $added++;
        }
        $this->expanded = true;
        $this->dispatch('toast', type: $added > 0 ? 'success' : 'info', message: $added > 0
            ? 'Добавлены типовые вопросы по позициям: '.$added.'. Проверьте и поправьте перед отправкой.'
            : 'Непривязанных позиций без вопросов и с известным типом детали нет.');
    }

    /**
     * Сколько непустых вопросов сейчас в форме.
     */
    #[Computed]
    public function pendingCount(): int
    {
        $count = 0;
        if (trim($this->generalQuestion) !== '') {
            $count++;
        }
        foreach ($this->perItem as $q) {
            if (trim((string) $q) !== '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Комбо-режим: превью готового письма по текущим perItem +
     * generalQuestion. Read-only — менеджер видит как будет выглядеть
     * текст, и принимает решение «Сформировать» либо возвращается к
     * inline-редактору в карточках.
     */
    #[Computed]
    public function previewBody(): string
    {
        $request = RequestModel::with(['items' => fn ($q) => $q->where('is_active', true)->orderBy('position')])
            ->find($this->requestId);
        if (! $request) {
            return '';
        }

        return $this->renderBodyFromState($request);
    }

    /**
     * Удалить вопрос по конкретной позиции из черновика (если
     * менеджер передумал — кнопка ✕ возле строки в превью).
     */
    public function clearItemQuestion(int $itemId): void
    {
        unset($this->perItem[$itemId]);
        unset($this->perItemSlotKey[$itemId]);
    }

    /**
     * Удалить общий вопрос.
     */
    public function clearGeneralQuestion(): void
    {
        $this->generalQuestion = '';
    }

    /**
     * Сформировать batch + draft и открыть ComposeForm.
     *
     * @return mixed Livewire-friendly return.
     */
    public function formLetter(EmailDraftService $drafts)
    {
        $request = RequestModel::with('items')->findOrFail($this->requestId);

        // Permission: то же что Detail::canManage (owner ИЛИ delegate ИЛИ priv).
        $user = auth()->user();
        if (! $user || ! $request->isAccessibleBy($user)) {
            $this->addError('generalQuestion', 'Только assigned-менеджер или РОП.');

            return null;
        }
        if ($user->hasRole('secretary')) {
            $this->addError('generalQuestion', 'Секретарь только просматривает.');

            return null;
        }

        // Собираем непустые вопросы.
        $itemQuestions = [];
        foreach ($this->perItem as $itemId => $q) {
            $q = trim((string) $q);
            if ($q !== '') {
                $itemQuestions[(int) $itemId] = $q;
            }
        }
        $generalQ = trim($this->generalQuestion);

        if ($generalQ === '' && empty($itemQuestions)) {
            $this->addError('generalQuestion', 'Введите хотя бы один вопрос.');

            return null;
        }

        $items = $request->items->keyBy('id');

        $batch = DB::transaction(function () use ($request, $itemQuestions, $generalQ, $items, $user) {
            /** @var ClarificationBatch $batch */
            $batch = ClarificationBatch::create([
                'request_id' => $request->id,
                'created_by_user_id' => $user->id,
                'status' => ClarificationBatch::STATUS_DRAFTED,
                'general_question' => $generalQ !== '' ? $generalQ : null,
            ]);

            foreach ($itemQuestions as $itemId => $question) {
                // Защита — item должен принадлежать этой Request.
                if (! $items->has($itemId)) {
                    continue;
                }
                ClarificationQuestion::create([
                    'batch_id' => $batch->id,
                    'request_item_id' => $itemId,
                    'question' => $question,
                    'target_slot_key' => $this->perItemSlotKey[$itemId] ?? null,
                ]);
            }

            return $batch;
        });

        $bodyPlain = $this->renderBody($request, $batch->fresh('questions.requestItem'));

        // Phase 6.2: создаём reply на последнее inbound клиента — даёт
        // In-Reply-To/References (threading в клиентской почте) и
        // OutgoingMailMimeBuilder приклеит цитату оригинала. Если inbound
        // нет (заявка создана не из email или письмо отвалилось) —
        // fallback на createCompose без цитаты.
        $lastInbound = \App\Models\EmailMessage::query()
            ->where('related_request_id', $request->id)
            ->where('direction', \App\Enums\MailDirection::Inbound->value)
            ->where('is_draft', false)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        $draft = $lastInbound
            ? $drafts->createReply($request, $lastInbound, $user, false)
            : $drafts->createCompose($request, $user);

        // Subject:
        //  - reply: createReply уже поставил «Re: <orig>». Оставляем как есть,
        //    клиент увидит «Re: ...» — Yandex/Outlook сгруппируют в один thread.
        //  - compose: ставим осмысленный subject с кодом заявки.
        $newSubject = $lastInbound
            ? $draft->subject // от createReply
            : '[' . $request->internal_code . '] Уточнения по заявке';

        $artifacts = is_array($draft->detected_artifacts ?? null) ? $draft->detected_artifacts : [];
        $artifacts[] = [
            'type' => 'clarification_batch',
            'batch_id' => $batch->id,
            'transition_to_status' => 'awaiting_client_clarification',
            'created_at' => now()->toIso8601String(),
        ];

        $draft->forceFill([
            'subject' => $newSubject,
            'body_plain' => $bodyPlain,
            'detected_artifacts' => $artifacts,
            'last_edited_at' => now(),
        ])->save();

        // Linkуем draft с batch.
        $batch->update(['draft_email_id' => $draft->id]);

        // Очищаем форму + закрываем панель.
        $this->perItem = [];
        $this->perItemSlotKey = [];
        $this->generalQuestion = '';
        $this->expanded = false;

        // Уведомляем parent Detail — он сделает dispatch open-draft.
        // ComposeForm — плавающее окно вне табов: откроется поверх
        // «Позиций», менеджер пишет уточнение, глядя на список позиций.
        $this->dispatch('clarification-letter-ready', draftId: $draft->id);

        session()->flash('status', sprintf(
            'Сформирован черновик письма с %d вопросом(ами). Проверьте, отредактируйте и отправьте.',
            $batch->questions()->count(),
        ));

        return null;
    }

    /**
     * Генерация body для clarification-письма по сохранённому batch
     * (для formLetter после создания записи в БД).
     */
    private function renderBody(RequestModel $request, ClarificationBatch $batch): string
    {
        $clientGreeting = $request->client_name
            ? 'Здравствуйте, ' . $request->client_name . '!'
            : 'Здравствуйте!';

        $lines = [];
        $lines[] = $clientGreeting;
        $lines[] = '';
        $lines[] = sprintf(
            'По вашему запросу №%s%s нужны уточнения, чтобы корректно подобрать предложение.',
            $request->internal_code,
            $request->subject ? ' («' . trim($request->subject) . '»)' : '',
        );
        $lines[] = '';

        if ($batch->general_question !== null && $batch->general_question !== '') {
            $lines[] = $batch->general_question;
            $lines[] = '';
        }

        $perItemQuestions = $batch->questions->filter(fn ($q) => $q->request_item_id !== null);
        if ($perItemQuestions->isNotEmpty()) {
            $lines[] = 'По позициям:';
            foreach ($perItemQuestions as $q) {
                $item = $q->requestItem;
                if (! $item) {
                    continue;
                }
                $label = sprintf(
                    '%d. %s',
                    $item->position,
                    trim((string) $item->parsed_name) ?: '(без названия)',
                );
                if ($item->parsed_brand) {
                    $label .= ' (' . $item->parsed_brand . ')';
                }
                if ($item->parsed_article) {
                    $label .= ' — арт. ' . $item->parsed_article;
                }
                $lines[] = $label;
                $lines[] = '   ' . $q->question;
                $lines[] = '';
            }
        }

        $lines[] = 'Жду вашего ответа. Спасибо!';

        return implode("\n", $lines);
    }

    /**
     * Генерация body для превью — по текущему состоянию формы
     * (perItem + generalQuestion), без обращения к persisted batch.
     */
    private function renderBodyFromState(RequestModel $request): string
    {
        $clientGreeting = $request->client_name
            ? 'Здравствуйте, ' . $request->client_name . '!'
            : 'Здравствуйте!';

        $lines = [];
        $lines[] = $clientGreeting;
        $lines[] = '';
        $lines[] = sprintf(
            'По вашему запросу №%s%s нужны уточнения, чтобы корректно подобрать предложение.',
            $request->internal_code,
            $request->subject ? ' («' . trim((string) $request->subject) . '»)' : '',
        );
        $lines[] = '';

        $generalQ = trim($this->generalQuestion);
        if ($generalQ !== '') {
            $lines[] = $generalQ;
            $lines[] = '';
        }

        // Только непустые per-item вопросы, в порядке позиций.
        $itemsById = $request->items->keyBy('id');
        $perItemPairs = [];
        foreach ($this->perItem as $itemId => $q) {
            $q = trim((string) $q);
            if ($q === '' || ! $itemsById->has((int) $itemId)) {
                continue;
            }
            $perItemPairs[] = [
                'item' => $itemsById[(int) $itemId],
                'q' => $q,
            ];
        }
        usort($perItemPairs, fn ($a, $b) => ($a['item']->position ?? 0) <=> ($b['item']->position ?? 0));

        if (! empty($perItemPairs)) {
            $lines[] = 'По позициям:';
            foreach ($perItemPairs as $pair) {
                $item = $pair['item'];
                $label = sprintf(
                    '%d. %s',
                    $item->position,
                    trim((string) $item->parsed_name) ?: '(без названия)',
                );
                if ($item->parsed_brand) {
                    $label .= ' (' . $item->parsed_brand . ')';
                }
                if ($item->parsed_article) {
                    $label .= ' — арт. ' . $item->parsed_article;
                }
                $lines[] = $label;
                $lines[] = '   ' . $pair['q'];
                $lines[] = '';
            }
        }

        $lines[] = 'Жду вашего ответа. Спасибо!';

        return implode("\n", $lines);
    }

    public function render()
    {
        $request = RequestModel::with([
            'items' => fn ($q) => $q->where('is_active', true)->orderBy('position'),
        ])->find($this->requestId);

        $items = $request?->items ?? collect();

        // Computed: разрешён ли пользователь.
        $user = auth()->user();
        $canCompose = $request && $user
            && $request->isAccessibleBy($user)
            && ! $user->hasRole('secretary');

        // Список позиций показывает «вопрос в черновике» и сам текст — у раскрытой позиции.
        $this->dispatch('clarification-drafts', drafts: $this->perItem);

        return view('livewire.requests.items.clarification-panel', [
            'request' => $request,
            'items' => $items,
            'canCompose' => $canCompose,
        ]);
    }
}
