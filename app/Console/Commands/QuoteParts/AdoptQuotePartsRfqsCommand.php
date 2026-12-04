<?php

namespace App\Console\Commands\QuoteParts;

use App\Models\QuotePartsRfq;
use App\Models\Request as RequestModel;
use App\Services\QuoteParts\QuotePartsClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Запросы QuoteParts, которых MyLift не знает, — в заявки. С 10.11 по 03.12.2026 повтор POST /rfqs после тайм-аута 30 с
 * создавал второй запрос (QuotePartsClient::createRfq), MyLift записывал только его, а поставщики отвечали и на первый:
 * эти ответы и вопросы в карточку не попадали (MZ2026-03813: вопрос OTI по QP-THANZ5).
 *
 * Заявка — по external_ref запроса (MZ…), иначе по «двойнику» (следующие номера в QuoteParts, отправлен в пределах
 * 2 минут); автор — двойника. «Цены собраны» отмечено сразу: старым запросам письма автору не рассылаем.
 *
 *   php artisan quoteparts:adopt-rfqs 1455 1469 … [--apply]
 */
class AdoptQuotePartsRfqsCommand extends Command
{
    protected $signature = 'quoteparts:adopt-rfqs {ids* : Номера запросов в QuoteParts} {--apply : Записать (без — только показать)}';

    protected $description = 'Привязать к заявкам запросы QuoteParts, о которых MyLift не знает (двойники после повтора)';

    public function handle(QuotePartsClient $client): int
    {
        $adopted = 0;
        foreach (array_map('intval', (array) $this->argument('ids')) as $remoteId) {
            if (QuotePartsRfq::query()->where('remote_id', $remoteId)->exists()) {
                $this->line("#{$remoteId}: уже в MyLift");

                continue;
            }
            try {
                $snapshot = $client->rfq($remoteId);
            } catch (Throwable $e) {
                $this->warn("#{$remoteId}: QuoteParts не ответил — ".$e->getMessage());

                continue;
            }
            $sentAt = isset($snapshot['sent_at']) ? Carbon::parse($snapshot['sent_at']) : null;
            $ref = trim((string) ($snapshot['external_ref'] ?? ''));
            $byRef = $ref !== '' ? RequestModel::query()->where('internal_code', $ref)->value('id') : null;
            $twin = $this->twin($remoteId, $sentAt, $byRef);
            $requestId = $byRef ?? $twin?->request_id;
            $line = sprintf('#%d %s %s → заявка %s, автор %s, двойник %s', $remoteId, $snapshot['tag'] ?? '', $ref ?: '—',
                $requestId ?? 'не найдена', $twin?->created_by_user_id ?? '—', $twin?->tag ?? 'нет');
            if ($requestId === null) {
                $this->warn($line.' — пропуск');

                continue;
            }
            if ($this->option('apply')) {
                $rfq = new QuotePartsRfq([
                    'remote_id' => $remoteId,
                    'tag' => $snapshot['tag'] ?? null,
                    'request_id' => $requestId,
                    'created_by_user_id' => $twin?->created_by_user_id,
                    'reply_by' => $snapshot['reply_by'] ?? null,
                    'status' => (string) ($snapshot['status'] ?? 'open'),
                    'snapshot' => $snapshot,
                    'synced_at' => now(),
                    'ready_notified_at' => now(),
                ]);
                // Порядок в карточке — по времени отправки, как у двойника.
                if ($sentAt !== null) {
                    // QuoteParts отдаёт время в UTC, MyLift хранит в своём часовом поясе.
                    $rfq->created_at = $sentAt->copy()->setTimezone((string) config('app.timezone'));
                }
                $rfq->save();
            }
            $adopted++;
            $this->line($line);
        }
        $this->info(($this->option('apply') ? 'Привязано: ' : 'К привязке (запустите с --apply): ').$adopted);

        return self::SUCCESS;
    }

    /**
     * Запрос, созданный повтором: той же заявки и отправлен в пределах 2 минут; заявка неизвестна — следующие номера
     * в QuoteParts (соседний номер мог быть запросом другой заявки той же минуты).
     */
    private function twin(int $remoteId, ?Carbon $sentAt, ?int $requestId): ?QuotePartsRfq
    {
        $near = fn (QuotePartsRfq $r) => $sentAt === null || ! isset($r->snapshot['sent_at'])
            || abs(Carbon::parse($r->snapshot['sent_at'])->diffInSeconds($sentAt)) <= 120;

        return $requestId !== null
            ? QuotePartsRfq::query()->where('request_id', $requestId)->where('remote_id', '>', $remoteId)->orderBy('remote_id')->get()->first($near)
            : QuotePartsRfq::query()->whereBetween('remote_id', [$remoteId + 1, $remoteId + 5])->orderBy('remote_id')->get()->first($near);
    }
}
