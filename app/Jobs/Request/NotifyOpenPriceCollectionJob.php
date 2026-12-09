<?php

namespace App\Jobs\Request;

use App\Mail\OpenPriceCollectionMail;
use App\Models\Request;
use App\Models\User;
use App\Services\Mail\SystemNotificationMailer;
use App\Services\Supplier\OpenPriceCollection;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Заявку закрыли, а поставщики ещё готовят цены по новой номенклатуре (OpenPriceCollection) — письмо менеджеру
 * заявки и авторам запросов. Остановить сбор — решение менеджера, кнопкой во вкладке «Поставщики». Одно письмо на
 * заявку в сутки (закрыли, реанимировали, снова закрыли — не засыпаем).
 */
class NotifyOpenPriceCollectionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    public function __construct(public readonly int $requestId) {}

    public function handle(OpenPriceCollection $collection, SystemNotificationMailer $mailer): void
    {
        $r = Request::query()->find($this->requestId);
        if ($r === null || ! in_array($r->status->value, ['closed_won', 'closed_lost'], true) || $r->merged_into_id !== null
            || ($r->getAttributes()['closed_lost_reason'] ?? null) === 'duplicate') {
            return;
        }
        $open = $collection->forRequest($r);
        if (OpenPriceCollection::isEmpty($open) || ! Cache::add('open-price-collection-mail:'.$r->id, 1, now()->addDay())) {
            return;
        }

        $rows = [];
        foreach ($open['quoteparts'] as $x) {
            foreach ($x['items'] as $name) {
                $rows[] = ['item' => $name, 'suppliers' => $x['suppliers'], 'via' => 'QuoteParts '.$x['rfq']->tag];
            }
        }
        foreach ($open['email'] as $x) {
            foreach ($x['items'] as $name) {
                $rows[] = ['item' => $name, 'suppliers' => [(string) ($x['inquiry']->supplier_name ?: $x['inquiry']->supplier_email)], 'via' => 'письмом'];
            }
        }

        $ids = array_filter(array_merge([$r->assigned_user_id],
            array_map(fn ($x) => $x['rfq']->created_by_user_id, $open['quoteparts']),
            array_map(fn ($x) => $x['inquiry']->created_by_user_id, $open['email'])));
        $users = User::query()->whereIn('id', array_unique($ids))->whereNull('archived_at')->whereNotNull('email')->get();
        foreach ($users as $u) {
            $mailer->sendMailable((string) $u->email, new OpenPriceCollectionMail($r, $rows));
        }
        Log::info('OpenPriceCollection: manager told', ['request_id' => $r->id, 'users' => $users->pluck('id')->all(), 'rows' => count($rows)]);
    }
}
