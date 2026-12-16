<?php

namespace App\Console\Commands;

use App\Enums\EmailCategory;
use App\Models\EmailMessage;
use App\Services\Mail\CitedOutboundQuoteRouter;
use App\Services\Mail\IncomingMailProcessor;
use App\Services\Mail\InboundReplyLinker;
use App\Services\Mail\MailCategoryClassifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Phase 1.8c: AI-категоризация входящих писем по новой схеме
 * (client_request | thread_reply | irrelevant).
 *
 *   php artisan mail:categorize 16              # одно письмо
 *   php artisan mail:categorize --all           # все ещё не категоризованные inbound
 *   php artisan mail:categorize --all --force   # пере-категоризовать ВСЕ
 *   php artisan mail:categorize --all --limit=50
 *   php artisan mail:categorize --all --where-confidence-below=0.7   # review-set
 */
class MailCategorizeCommand extends Command
{
    protected $signature = 'mail:categorize
        {message? : EmailMessage id (single mode)}
        {--all : Bulk: все inbound без category}
        {--limit=50 : Bulk: максимум писем за прогон}
        {--from-id=0 : Bulk: пропустить id ниже}
        {--force : Перезаписать существующую категорию}
        {--include-orphans : Включить уже категоризованные client_request/thread_reply без related_request_id (для recovery после OpenAI outage)}';

    protected $description = 'Phase 1.8c: AI-категоризация писем (client_request|thread_reply|irrelevant)';

    public function handle(MailCategoryClassifier $classifier): int
    {
        $force = (bool) $this->option('force');

        if ($id = $this->argument('message')) {
            return $this->processSingle((int) $id, $classifier, $force);
        }

        if (! $this->option('all')) {
            $this->error('Укажи id письма или --all для bulk режима.');

            return self::FAILURE;
        }

        return $this->processBulk($classifier, $force);
    }

    private function processSingle(int $id, MailCategoryClassifier $classifier, bool $force): int
    {
        $msg = EmailMessage::find($id);
        if (! $msg) {
            $this->error("EmailMessage #{$id} не найден.");

            return self::FAILURE;
        }

        $result = $classifier->categorize($msg, force: $force);
        $cat = $result['category'];

        $this->line('');
        $this->line(sprintf(
            'email#%d  %s  ←  %s',
            $msg->id,
            mb_substr((string) $msg->subject, 0, 60),
            $msg->from_email,
        ));
        $this->line(sprintf(
            '  category: %s  (conf=%s)  intent=%s',
            $cat?->value ?? '—',
            $result['confidence'] !== null ? sprintf('%.2f', $result['confidence']) : '—',
            $result['intent'] ?? '—',
        ));
        if ($result['reasoning']) {
            $this->line('  reasoning: ' . $result['reasoning']);
        }

        return self::SUCCESS;
    }

    private function processBulk(MailCategoryClassifier $classifier, bool $force): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $fromId = (int) $this->option('from-id');

        $includeOrphans = (bool) $this->option('include-orphans');

        $query = EmailMessage::query()
            ->where('direction', 'inbound')
            ->where('id', '>=', $fromId)
            ->orderBy('id');

        if ($force) {
            // Перекатегоризовать всё подряд — ничего не фильтруем.
        } elseif ($includeOrphans) {
            // Не категоризованные + orphan'ы (категоризованы но без Request) — orphan'ы только свежие: ответ, который
            // ReplyRequestGate оставил без заявки, так и останется без неё, и старые не должны занимать --limit
            // (по id первыми) перед новыми некатегоризованными.
            $query->where(function ($q) {
                $q->whereNull('categorized_at')
                  ->orWhere(function ($q2) {
                      $q2->whereNull('related_request_id')
                         ->whereIn('category', ['client_request', 'thread_reply'])
                         ->where('created_at', '>=', now()->subHours(48));
                  });
            });
        } else {
            $query->whereNull('categorized_at');
        }

        $messages = $query->limit($limit)->get();
        if ($messages->isEmpty()) {
            $this->info('Нет писем для категоризации.');

            return self::SUCCESS;
        }

        $this->info(sprintf('Обрабатываю %d писем (force: %s)...', $messages->count(), $force ? 'yes' : 'no'));

        $stats = ['categorized' => 0, 'failed' => 0];
        foreach (EmailCategory::cases() as $c) {
            $stats[$c->value] = 0;
        }
        $stats['low_confidence'] = 0;

        $bar = $this->output->createProgressBar($messages->count());
        $bar->start();

        // Linker и Processor нужны для добавочного шага «дообработать письма
        // которые категоризатор только что вытащил из null». При первичном
        // sync'е MailRouter::route мог пропустить processIfRequest (если
        // в момент sync'а circuit breaker MailCategoryClassifier был открыт
        // из-за OpenAI 5xx — категоризация скипалась, IncomingMailProcessor
        // гейтился по category=null). Сценарий 27.05: OpenAI 503 в 15:12,
        // пакет писем 15:00-15:31 категоризован только в 15:45 (после
        // закрытия circuit breaker), но Request'ы для них не создавались.
        $linker = app(InboundReplyLinker::class);
        $gate = app(\App\Services\Mail\Routing\ReplyRequestGate::class);
        $citedRouter = app(CitedOutboundQuoteRouter::class);
        $processor = app(IncomingMailProcessor::class);
        $stats['linked_to_existing'] = 0;
        $stats['request_created'] = 0;

        foreach ($messages as $m) {
            try {
                $result = $classifier->categorize($m, force: $force);
                if ($result['category'] === null) {
                    $stats['failed']++;
                } else {
                    $stats['categorized']++;
                    $stats[$result['category']->value]++;
                    if (($result['confidence'] ?? 0) < 0.7) {
                        $stats['low_confidence']++;
                    }

                    // Если категория стала client_request / thread_reply и
                    // ещё нет related_request_id — догоняем pipeline.
                    $m->refresh();
                    if ($m->related_request_id === null
                        && in_array($result['category'], [EmailCategory::ClientRequest, EmailCategory::ThreadReply], true)
                    ) {
                        try {
                            $linked = $linker->tryLink($m);
                            // Клиент процитировал наш КП — заявка известна точно, как в LinkToRequestHandler
                            // (там этот шаг пропускается, пока категории нет). Без него догон заводил новую
                            // заявку: MZ2026-03354 по КП 373927 из MZ2026-01655 (27.11.2026, модель сбилась на
                            // первой категоризации).
                            if (! $linked) {
                                $cited = $citedRouter->detect($m);
                                if ($cited !== null) {
                                    $linked = $citedRouter->applyInvoiceRequest($m, $cited);
                                }
                            }
                            if ($linked) {
                                $stats['linked_to_existing']++;
                            } elseif (($held = $gate->holds($m)) !== null) {
                                // Тот же шаг, что у разбора письма (CreateRequestHandler): ждём родителя или ответ на наше
                                // письмо вне заявок без того, что продавать. Раньше догон заводил заявку в обход
                                // (MZ2026-05813, «спасибо» на «переслал в бухгалтерию»).
                                // Догон ходит каждые несколько минут — решение в журнал один раз.
                                if (! \App\Models\MailDecision::query()->where('email_message_id', $m->id)->where('stage', $held)->exists()) {
                                    app(\App\Services\Mail\MailDecisionRecorder::class)->record($m, $held);
                                }
                            } else {
                                $req = $processor->processIfRequest($m);
                                if ($req) {
                                    $stats['request_created']++;
                                }
                            }
                        } catch (\Throwable $e) {
                            Log::warning('mail:categorize: post-categorize processIfRequest failed', [
                                'email_message_id' => $m->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $stats['failed']++;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        $rows = [];
        foreach ($stats as $k => $v) {
            $rows[] = [$k, (string) $v];
        }
        $this->table(['metric', 'value'], $rows);

        return self::SUCCESS;
    }
}
