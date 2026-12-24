<?php

namespace App\Services\Request;

use App\Enums\QualityAssessmentStatus;
use App\Models\ClarificationQuestion;
use App\Models\RequestItem;
use App\Services\Catalog\CardChoiceService;
use App\Services\Catalog\IdentificationHintService;
use Illuminate\Support\Collection;

/**
 * Состояние позиции для вкладки «Позиции»: по каким фильтрам её искать и что сейчас по ней происходит — одной строкой
 * («Не хватает: цвет подсветки, маркировка»). Подробности — в раскрытой позиции.
 */
class PositionRowState
{
    /** Фильтры в том порядке, в каком стоят над списком. */
    public const FILTERS = [
        'no' => 'Без карточки',
        'confirm' => 'Подтвердить карточку',
        'ask' => 'Не хватает данных',
        'wait' => 'Ждём клиента',
        'answered' => 'Клиент ответил',
        'supplier' => 'Ждём поставщика',
        'stale' => 'Цена устарела',
        'open' => 'Нет в КП',
        'quoted' => 'В КП',
    ];

    private const NOT_FOUND = 'Карточка не подобрана';

    private const SEVERAL = 'Подходит несколько карточек';

    private const OPTIONS_SHOWN = 6;

    private const MISSING_SHOWN = 3;

    private const NO_ANSWER = ['', 'null', 'none', '—', '-', 'n/a'];

    public function __construct(private readonly IdentificationHintService $hints) {}

    /**
     * @param  array{card: \App\Models\CatalogItem, by: string, code: string}|null  $hint  карточка, названная в позиции (CatalogHintService::exact)
     * @param  string|null  $quote  состояние по КП (QuoteCoverageService::itemMarks)
     * @return array{flags: list<string>, title: ?string, why: ?string, tone: string, answered: int, asked: int, similar: bool, near: string, link: ?string, sameArticle: int}  similar — в строке показать похожие карточки, near — как их назвать; link — M-артикул для кнопки «Привязать»; sameArticle — сколько ещё карточек с тем же артикулом
     */
    public function of(RequestItem $item, bool $awaitingSupplier = false, ?array $hint = null, ?string $quote = null): array
    {
        $linked = $item->catalog_item_id !== null;
        $questions = $item->clarificationQuestions;
        $waiting = $questions->filter(fn (ClarificationQuestion $q) => ! self::hasAnswer($q) && in_array($q->batch?->status, ['sent', 'answered'], true));
        $answered = $questions->filter(fn (ClarificationQuestion $q) => self::hasAnswer($q))->count();
        $missing = $linked ? [] : $this->missing($item);
        // Клиент сам назвал M-артикул — это вернее, чем вероятная карточка.
        $likely = $linked || ($hint['by'] ?? null) === 'sku' || $item->quality_assessment_status === QualityAssessmentStatus::InternalCatalogNotFound->value ? null : CardChoiceService::likely($item);

        $flags = [];
        if (! $linked) {
            $flags[] = 'no';
        }
        if ($likely !== null) {
            $flags[] = 'confirm';
        }
        if ($missing !== [] && $waiting->isEmpty() && $hint === null && $likely === null) {
            $flags[] = 'ask';
        }
        if ($waiting->isNotEmpty()) {
            $flags[] = 'wait';
        } elseif ($answered > 0) {
            $flags[] = 'answered';
        }
        if ($awaitingSupplier) {
            $flags[] = 'supplier';
        }
        if ($linked && $item->catalogItem?->is_price_actual === false) {
            $flags[] = 'stale';
        }
        if (in_array($quote, ['open', 'deferred'], true)) {
            $flags[] = 'open';
        } elseif ($quote === 'quoted') {
            $flags[] = 'quoted';
        }

        [$title, $why, $tone] = match (true) {
            $linked => [null, null, 'neutral'],
            $likely !== null => ['Вероятно, '.$likely['sku'].' — подтвердите', $likely['name'], 'warn'],
            default => $this->unlinked($item, $waiting, $awaitingSupplier, $hint, $missing),
        };

        return ['flags' => $flags, 'title' => $title, 'why' => $why, 'tone' => $tone, 'answered' => $answered, 'asked' => $waiting->count() + $answered, 'similar' => $likely !== null || in_array($title, [self::NOT_FOUND, self::SEVERAL], true), 'link' => $likely['sku'] ?? $hint['card']->sku ?? null,
            'near' => match (true) {
                $likely !== null => $likely['by'] === CardChoiceService::BY_ARTICLE ? 'С этим же артикулом' : 'Похожа и',
                $title === self::SEVERAL => 'Например',
                ($warning = CardChoiceService::pickWarning($item)) !== null => 'Может подойти, но '.$warning,
                default => 'Похожие в каталоге',
            }, 'sameArticle' => count(CardChoiceService::sameArticleIds($item))];
    }

    /**
     * Сколько позиций под каждым фильтром; пустые не показываем.
     *
     * @param  Collection<int, array{flags: list<string>}>  $states
     * @return array<string, int>
     */
    public static function counts(Collection $states): array
    {
        $counts = array_count_values($states->flatMap(fn ($s) => $s['flags'])->all());

        return array_filter(array_map(fn ($k) => $counts[$k] ?? 0, array_combine(array_keys(self::FILTERS), array_keys(self::FILTERS))));
    }

    /**
     * @param  Collection<int, ClarificationQuestion>  $waiting
     * @param  list<string>  $missing
     * @return array{0: string, 1: ?string, 2: string}
     */
    private function unlinked(RequestItem $item, Collection $waiting, bool $awaitingSupplier, ?array $hint, array $missing): array
    {
        $lack = $missing === [] ? null : 'Не хватает: '.implode(', ', array_slice(array_map(self::lower(...), $missing), 0, self::MISSING_SHOWN))
            .(count($missing) > self::MISSING_SHOWN ? ' и ещё '.(count($missing) - self::MISSING_SHOWN) : '');

        if ($hint !== null) {
            return $hint['by'] === 'sku'
                ? ['В позиции назван '.$hint['code'], (string) $hint['card']->name, 'warn']
                : ['Артикул '.$hint['code'].' есть в каталоге', $hint['card']->sku.' · '.$hint['card']->name, 'warn'];
        }
        if ($waiting->isNotEmpty()) {
            $sent = $waiting->map(fn ($q) => $q->batch?->sent_at)->filter()->max();

            return ['Ждём ответ клиента', ($sent ? 'Вопрос отправлен '.$sent->format('d.m').'. ' : '').($lack ?? ''), 'info'];
        }
        if ($awaitingSupplier) {
            return ['Ждём предложение поставщика', 'Запрошена без карточки каталога', 'info'];
        }

        return match ($item->quality_assessment_status) {
            QualityAssessmentStatus::InternalCatalogPending->value => ['Карточка ещё не загружена', 'Появится после выгрузки каталога из 1С', 'info'],
            QualityAssessmentStatus::InternalCatalogNotFound->value => ['Нет в каталоге', $lack, 'neutral'],
            default => ($differ = $this->differ($item)) !== null ? [self::SEVERAL, $differ, 'warn'] : [self::NOT_FOUND, $lack, 'warn'],
        };
    }

    /** Подбор нашёл варианты одной детали и не знает, какой нужен: чем они отличаются — «сторона — правая, левая». */
    private function differ(RequestItem $item): ?string
    {
        $stopped = (array) (($item->quality_assessment_payload ?? [])['catalog_missing']['items'] ?? []);
        $parts = [];
        foreach ($stopped as $m) {
            $options = array_values(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($m['options'] ?? []))));
            if (count($options) > 1) {
                $parts[] = trim((string) ($m['name'] ?? '')).' — '.implode(', ', array_slice($options, 0, self::OPTIONS_SHOWN)).(count($options) > self::OPTIONS_SHOWN ? ' и ещё '.(count($options) - self::OPTIONS_SHOWN) : '');
            }
        }

        return $parts === [] ? null : 'Отличаются: '.implode('; ', $parts);
    }

    /**
     * Чего не хватает, чтобы опознать деталь: на чём остановился подбор, иначе — вопросы по типу детали без ответа.
     * Позиция ещё не проверена (IdentificationCoverageService) — «не хватает» не утверждаем.
     *
     * @return list<string>
     */
    private function missing(RequestItem $item): array
    {
        $stopped = (array) (($item->quality_assessment_payload ?? [])['catalog_missing']['items'] ?? []);
        if ($stopped !== []) {
            return array_values(array_filter(array_map(fn ($m) => trim((string) ($m['name'] ?? '')), $stopped)));
        }
        $hint = $this->hints->forItem($item);

        return $hint === null || ! $hint['checked'] ? [] : array_column(IdentificationHintService::toAsk($hint), 'label');
    }

    /** Пустой ответ и «null»/«—» из старых ответов модели ответом не считаем. */
    public static function hasAnswer(ClarificationQuestion $q): bool
    {
        return ! in_array(mb_strtolower(trim((string) $q->answer)), self::NO_ANSWER, true);
    }

    /** С маленькой буквы внутри фразы; «QR-код», «OTIS» — как есть. */
    private static function lower(string $label): string
    {
        return preg_match('/^\p{Lu}\p{Ll}/u', $label) === 1 ? mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1) : $label;
    }
}
