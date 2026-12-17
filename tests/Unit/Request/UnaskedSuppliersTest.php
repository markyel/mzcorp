<?php

namespace Tests\Unit\Request;

use App\Models\RequestItem;
use App\Models\Supplier;
use App\Services\Request\Picture\RequestNextStepRules;
use App\Services\Request\Picture\RequestPictureBuilder;
use App\Services\Supplier\SupplierMatchService;
use App\Services\Supplier\UnaskedSuppliers;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/** «Дозапросить» — пока есть кого спросить; кончились подходящие и все отказали — «не можем предложить» (17.12.2026). */
class UnaskedSuppliersTest extends TestCase
{
    /** @param  list<int>  $fit  id подходящих поставщиков */
    private function service(array $fit, array $groups = []): UnaskedSuppliers
    {
        $match = Mockery::mock(SupplierMatchService::class);
        $match->shouldReceive('relevantSuppliers')->andReturn(collect($fit)->map(fn ($id) => (new Supplier)->forceFill(['id' => $id])));
        $s = new UnaskedSuppliers($match);
        (new \ReflectionProperty($s, 'groups'))->setValue($s, $groups);

        return $s;
    }

    public function test_counts_those_who_fit_and_were_not_asked(): void
    {
        $item = new RequestItem;

        $this->assertSame(['known' => true, 'left' => 2], $this->service([1, 2, 3])->forItem($item, ['sup:1', 'mz:900']));
        $this->assertSame(['known' => true, 'left' => 0], $this->service([1])->forItem($item, ['sup:1']));
        // Система не знает подходящих — это не «кончились».
        $this->assertSame(['known' => false, 'left' => 0], $this->service([])->forItem($item, ['sup:1']));
        // Из группы спросили одного — остальные её поставщики тоже «ещё не спрошены», без повтора тех, кто подходит и так.
        $china = [['id' => 5, 'name' => 'Китай', 'keys' => ['sup:1' => 1, 'sup:2' => 2, 'sup:7' => 7]]];
        $this->assertSame(['known' => true, 'left' => 2], $this->service([1, 2], $china)->forItem($item, ['sup:1']));
        $this->assertSame([], UnaskedSuppliers::gaps($china, ['sup:99']));
    }

    public function test_the_words_and_when_there_is_nobody_left(): void
    {
        $declined = ['all_declined' => true, 'asked' => 3, 'until' => '20.11'];
        $silent = ['all_declined' => false, 'asked' => 1, 'until' => '20.11'];

        $this->assertSame('цен нет: отказали все спрошенные (3) — дозапросить поставщиков (подходящих не спрашивали ещё 4)',
            RequestPictureBuilder::askMoreLabel($declined, ['known' => true, 'left' => 4]));
        $this->assertSame('цен нет: отказали все спрошенные (3), других подходящих поставщиков нет — не можем предложить',
            RequestPictureBuilder::askMoreLabel($declined, ['known' => true, 'left' => 0]));
        $this->assertStringContainsString('напомнить им', RequestPictureBuilder::askMoreLabel($silent, ['known' => true, 'left' => 0]));
        $this->assertStringEndsWith('— дозапросить поставщиков', RequestPictureBuilder::askMoreLabel($declined, ['known' => false, 'left' => 0]));

        $this->assertTrue(RequestPictureBuilder::nobodyLeft($declined, ['known' => true, 'left' => 0]));
        $this->assertFalse(RequestPictureBuilder::nobodyLeft($silent, ['known' => true, 'left' => 0]));
        $this->assertFalse(RequestPictureBuilder::nobodyLeft($declined, ['known' => false, 'left' => 0]));
    }

    public function test_the_check_of_items_is_over_when_the_manager_moved_on(): void
    {
        $l = fn (string $who, string $at, string $text = 'Пришлите фото', ?string $request = null) => ['who' => $who, 'at' => $at, 'snippet' => $text, 'request' => $request];
        $moved = fn (array $letters, array $suppliers = []) => RequestPictureBuilder::movedOn('2026-12-17 10:00', $letters, $suppliers);

        $this->assertFalse($moved([$l('client', '2026-12-17 10:00'), $l('auto', '2026-12-17 10:01', 'принято в работу'), $l('client', '2026-12-17 11:00')]));
        $this->assertTrue($moved([$l('we_client', '2026-12-17 10:30')]));
        $this->assertTrue($moved([], [['who' => 'QuoteParts [QP-1]', 'asked_at' => '2026-12-17 10:30']]));
        // Уведомление бота, письмо из связанной заявки и написанное до создания — не действие по этой.
        $this->assertFalse($moved([$l('we_client', '2026-12-17 10:30', 'КП готово [notify]'), $l('we_client', '2026-12-17 10:30', 'КП', 'MZ2026-00001'), $l('we_client', '2026-12-16 09:00')]));
    }

    public function test_the_step_asks_more_while_there_is_someone_and_closes_when_there_is_not(): void
    {
        $now = Carbon::parse('2026-12-17 12:00');
        $pos = fn (array $left) => ['n' => 1, 'name' => 'Плата ABC', 'active' => true, 'flags' => [], 'article' => null, 'identification' => null, 'state' => 'ask_more',
            'state_label' => RequestPictureBuilder::askMoreLabel(['all_declined' => true, 'asked' => 3, 'until' => '20.11'], $left),
            'no_offer' => RequestPictureBuilder::nobodyLeft(['all_declined' => true], $left)];
        $step = fn (string $key, array $p) => RequestNextStepRules::decide(['positions' => [$p], 'documents' => [], 'letters' => [], 'dialog' => [],
            'owed' => [['key' => $key, 'who' => 'we', 'to' => 'client', 'what' => 'x', 'since' => '2026-12-10 10:00', 'positions' => [1], 'detail' => null]]], $now);

        $more = $step('more', $pos(['known' => true, 'left' => 4]));
        $this->assertSame('Дозапросить поставщиков', $more['verb']);
        $this->assertSame('Дозапросить поставщиков: 1 — Плата ABC (отказали все спрошенные (3); подходящих не спрашивали ещё 4)', $more['why']);

        $close = $step('no_offer', $pos(['known' => true, 'left' => 0]));
        $this->assertSame('Закрыть: не можем предложить', $close['verb']);
        $this->assertSame('Не можем предложить: 1 — Плата ABC (отказали все спрошенные (3), других подходящих поставщиков нет)', $close['why']);
    }
}
