<?php

namespace Tests\Unit\Services\Iqot;

use App\Services\Iqot\IqotFeedbackService;
use App\Services\Iqot\IqotMonitoringService;
use Tests\TestCase;

/** Отметки по мониторингу IQOT: «не тот товар» уходит из сводки; авто-«сомнительно» — только при экстремальном расхождении. */
class IqotFeedbackTest extends TestCase
{
    private function source(string $id, string $domain, float $price, array $flags = []): array
    {
        return ['source_id' => $id, 'type' => 'site', 'domain' => $domain, 'url' => 'https://'.$domain.'/p', 'price' => $price,
            'currency' => 'RUB', 'vat' => false, 'status' => 'active', 'flags' => $flags];
    }

    public function test_a_source_we_rejected_stays_listed_but_leaves_the_summary(): void
    {
        $clean = IqotMonitoringService::cleanSources([
            $this->source('L1', 'a.ru', 5500, ['client_rejected' => true, 'rechecking' => true]),
            $this->source('L2', 'b.ru', 120000),
            $this->source('L3', 'c.ru', 130000),
        ], 22);

        $this->assertCount(3, $clean);
        $this->assertTrue($clean[0]['rejected']);
        $this->assertTrue($clean[0]['rechecking']);
        $this->assertSame('L1', $clean[0]['source_id']);

        $sum = IqotMonitoringService::summaryFields($clean);
        $this->assertEquals(120000, $sum['best_price']);
        $this->assertEquals(120000, $sum['price_min']);
        $this->assertSame(2, $sum['sources_priced']);
    }

    private function fb(string $sent, ?string $status, ?array $result = null, ?string $error = null): \App\Models\IqotMonitoringFeedback
    {
        return new \App\Models\IqotMonitoringFeedback(['sent_at' => \Illuminate\Support\Carbon::parse($sent), 'status' => $status, 'result' => $result, 'error' => $error]);
    }

    public function test_doubtful_is_not_resent_in_a_loop(): void
    {
        $now = \Illuminate\Support\Carbon::parse('2026-12-30 12:00');
        $changed = \Illuminate\Support\Carbon::parse('2026-12-20');
        $send = fn (array $h, $pc = null) => IqotFeedbackService::shouldSendDoubtful($h, $pc, $now, 14, 2);

        $this->assertTrue($send([]));
        // Ещё проверяется — ждём.
        $this->assertFalse($send([$this->fb('2026-12-01', 'checking')], $changed));
        // Ошибка IQOT по позиции — не каждый час, а раз в сутки.
        $this->assertFalse($send([$this->fb('2026-12-30 08:00', null, null, 'item_not_matched')], $changed));
        $this->assertTrue($send([$this->fb('2026-12-29 08:00', null, null, 'item_not_matched')], $changed));
        // Проверено, прошло 14 дней и цены менялись — да; цены не менялись — нет; 14 дней не прошло — нет.
        $done = fn ($d, $removed = 1) => $this->fb($d, 'done', ['checked' => 5, 'removed' => $removed, 'price_changed' => 0]);
        $this->assertTrue($send([$done('2026-12-01')], $changed));
        $this->assertFalse($send([$done('2026-12-01')], \Illuminate\Support\Carbon::parse('2026-11-30')));
        $this->assertFalse($send([$done('2026-12-20')], \Illuminate\Support\Carbon::parse('2026-12-25')));
        // Дважды проверили и ничего не сняли — больше не отправляем.
        $this->assertFalse($send([$done('2026-11-01', 0), $done('2026-12-01', 0)], $changed));
        $this->assertTrue($send([$done('2026-11-01', 0), $done('2026-12-01', 2)], $changed));
    }

    public function test_extreme_divergence_only(): void
    {
        // Наша 126 587 без НДС против рынка 5 500 (M03712) — в 23 раза дороже максимума.
        $this->assertTrue(IqotFeedbackService::isExtreme(126587, 5500, 5500, 3));
        // В 2,5 раза дороже максимума — при пороге 3 ещё нет.
        $this->assertFalse(IqotFeedbackService::isExtreme(250, 80, 100, 3));
        // В 3 раза дешевле минимума — тоже не тот товар.
        $this->assertTrue(IqotFeedbackService::isExtreme(30, 90, 150, 3));
        $this->assertFalse(IqotFeedbackService::isExtreme(null, 90, 150, 3));
        $this->assertFalse(IqotFeedbackService::isExtreme(100, null, null, 3));
    }
}
