<?php

namespace App\Services\Request;

use App\Enums\RequestActivityType;
use App\Enums\RequestStatus;
use App\Models\Request;
use App\Models\RequestStateChange;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * «КП отправлено», нажатое по ошибке. Чип заявки показывает веху (Request::displayedStatus), и «Вернуть в работу» её
 * не снимала: менеджер вернул заявку через минуту, а чип так и остался «КП отправлено» (MZ2026-06726, 24.12.2026).
 *
 * Ошибкой считаем только отметку человека, за которой в системе нет ни КП, ни счёта. Есть документ — веха настоящая,
 * возврат в работу её не трогает (правим уже отправленное КП).
 */
class ManualQuoteMark
{
    public const EVENT = 'manual_quote_undone';

    /** «Вернуть в работу» в первый час — исправляют ошибку; позже — КП могло уйти мимо системы, тогда только явной кнопкой. */
    public const FRESH_MINUTES = 60;

    private const MARKS = [RequestStatus::Quoted, RequestStatus::PartiallyQuoted];

    public function __construct(
        private readonly AttentionService $attention,
        private readonly RequestActivityService $activity,
    ) {}

    /** Переход, которым отметку поставили; null — отметки нет или она подтверждена документом. */
    public function find(Request $request): ?RequestStateChange
    {
        if (! in_array($request->peak_status, self::MARKS, true) || $request->status->isTerminal() || $request->status === RequestStatus::Paused) {
            return null;
        }
        $mark = RequestStateChange::query()->where('request_id', $request->id)
            ->where('to_status', $request->peak_status->value)->whereColumn('from_status', '<>', 'to_status')
            ->latest('id')->first();

        return $mark?->event === 'manual' && ! $this->hasDocument($request) ? $mark : null;
    }

    /** Отметку только что поставили: возврат в работу — это исправление. */
    public function isFresh(Request $request): bool
    {
        return $this->find($request)?->created_at?->gt(now()->subMinutes(self::FRESH_MINUTES)) ?? false;
    }

    /**
     * Снять отметку: веха — какой была до неё, статус — прежний ($to — вернуть в него). False — снимать нечего.
     */
    public function undo(Request $request, User $by, ?RequestStatus $to = null): bool
    {
        return DB::transaction(function () use ($request, $by, $to) {
            $request = Request::query()->lockForUpdate()->findOrFail($request->id);
            $mark = $this->find($request);
            if ($mark === null) {
                return false;
            }
            $from = $request->status;
            $wrong = $request->peak_status;
            if ($to === null) {
                $before = RequestStatus::tryFrom((string) $mark->from_status);
                // Заявку уже увели из ошибочного статуса — где она сейчас, там и остаётся.
                $to = $from !== $wrong ? $from
                    : ($before === null || in_array($before, [RequestStatus::Pending, RequestStatus::New, RequestStatus::Paused], true) ? RequestStatus::InProgress : $before);
            }
            $request->status = $to;
            $request->peak_status = $this->milestoneBefore($mark);
            $request->save();

            RequestStateChange::create([
                'request_id' => $request->id,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'by_user_id' => $by->id,
                'event' => self::EVENT,
                'comment' => 'Снята ошибочная отметка «'.$wrong->label().'».',
                'payload' => ['mark_id' => $mark->id, 'mark' => $wrong->value],
            ]);
            $this->attention->recompute($request);
            $this->activity->touch($request, RequestActivityType::StatusChange);
            Log::info('ManualQuoteMark: undone', ['request_id' => $request->id, 'mark' => $wrong->value, 'from' => $from->value, 'to' => $to->value, 'by' => $by->id]);

            return true;
        });
    }

    private function milestoneBefore(RequestStateChange $mark): ?RequestStatus
    {
        return RequestStateChange::query()->where('request_id', $mark->request_id)->where('id', '<', $mark->id)
            ->latest('id')->pluck('to_status')
            ->map(fn ($s) => RequestStatus::tryFrom((string) $s))
            ->first(fn (?RequestStatus $s) => $s !== null && $s->lifecycleOrder() >= 0);
    }

    private function hasDocument(Request $request): bool
    {
        return DB::table('outbound_quotes')->where('request_id', $request->id)->exists()
            || DB::table('quotations')->where('request_id', $request->id)->whereNotNull('sent_at')->exists()
            || DB::table('invoices')->where('request_id', $request->id)->exists();
    }
}
