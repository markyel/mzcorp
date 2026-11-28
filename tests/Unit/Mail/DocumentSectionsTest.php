<?php

namespace Tests\Unit\Mail;

use App\Services\RequestItemParsingService;
use ReflectionMethod;
use Tests\TestCase;

/** Большие ТЗ: разделы «Приложение №N», реестры оборудования, повтор перечня (MZ2026-00989, 00992, 02949). */
class DocumentSectionsTest extends TestCase
{
    public function test_sections_and_registries(): void
    {
        $sections = RequestItemParsingService::documentSections([
            'Требования к поставке', 'Наименование | Кол-во', 'Плата DCD-23 | 2',
            'Приложение №1', 'Реестр лифтов', '№ лифта | Адрес | Узлы', '1 | ул. Ленина | Плата DCD-23',
            'Приложение №2', 'Спецификация', 'Наименование | Ед. изм. | Кол-во', 'Ремень D-1041 | шт | 2',
        ]);
        $this->assertCount(3, $sections);
        $this->assertTrue(RequestItemParsingService::isRegistrySection($sections[1]['title']));
        $this->assertFalse(RequestItemParsingService::isRegistrySection($sections[2]['title']));
        $this->assertFalse(RequestItemParsingService::isRegistrySection('Приложение 1 – « Перечень объектов закупки »'));
        $this->assertTrue(RequestItemParsingService::isRegistrySection('Приложение № 1 к Техническому заданию Реестр Лифтов'));
        $this->assertTrue(RequestItemParsingService::looksLikeTableHeader('Наименование товара | Ед. изм. | Кол-во'));
        $this->assertFalse(RequestItemParsingService::looksLikeTableHeader('Ремень D-1041 | шт | 2'));
    }

    private function drop(array $items): array
    {
        $m = new ReflectionMethod(RequestItemParsingService::class, 'dropRepeatedDocumentLists');

        return $m->invoke(app(RequestItemParsingService::class), $items);
    }

    public function test_list_repeated_in_another_appendix_is_dropped_but_unique_rows_stay(): void
    {
        $row = fn ($art, $sec) => ['name' => 'Кнопка '.$art, 'article' => $art, 'qty' => 50, '__source' => 'docx_attachment_1', '__section' => $sec];
        $out = $this->drop([
            $row('BBP-1', 1), $row('BBP-2', 1), $row('BBP-3', 1),
            $row('BBP-1', 2), $row('BBP-2', 2), $row('BBP-3', 2), $row('BBP-9', 2),
        ]);
        $this->assertSame(['BBP-1', 'BBP-2', 'BBP-3', 'BBP-9'], array_column($out, 'article'));
    }

    public function test_body_list_repeated_in_attachment_is_not_doubled(): void
    {
        $out = $this->drop([
            ['name' => 'Башмак 62х40', 'article' => 'B1', 'qty' => 20, '__source' => 'docx_attachment_5'],
            ['name' => 'Ролик 32', 'article' => 'R1', 'qty' => 2, '__source' => 'docx_attachment_5'],
            ['name' => 'Масленка', 'article' => 'M1', 'qty' => 6, '__source' => 'docx_attachment_5'],
            ['name' => 'Башмак 62х40', 'article' => 'B1', 'qty' => 20, '__source' => 'email_body'],
            ['name' => 'Ролик 32', 'article' => 'R1', 'qty' => 2, '__source' => 'email_body'],
        ]);
        $this->assertCount(3, $out);
    }

    public function test_listed_items_compare_by_meaning(): void
    {
        $a = ['name' => 'Кнопка для лифта BBP-R430, матричные СУЛ, белая подсветка, маркировка «21»', 'article' => 'BBP-R430-CCPLT-D-W-21'];
        $b = ['name' => 'Кнопка для лифта для матричных СУЛ, круглая, белая подсветка, маркировка «21»', 'article' => 'BBP-R430-CCPLT-D-W-21'];
        $c = ['name' => 'Кнопка для лифта BBP-R430, матричные СУЛ, белая подсветка, маркировка «22»', 'article' => 'BBP-R430-CCPLT-D-W-22'];
        $d = ['name' => 'Кнопка для лифта для матричных СУЛ, белая подсветка, маркировка «21»'];
        $this->assertTrue(RequestItemParsingService::sameListedItem($a, $b));
        $this->assertFalse(RequestItemParsingService::sameListedItem($a, $c), 'серия BBP-R430 общая, артикулы разные');
        $this->assertTrue(RequestItemParsingService::sameListedItem($d, $a));
        $this->assertFalse(RequestItemParsingService::sameListedItem($d, $c), 'маркировка «21» ≠ «22»');
        $this->assertTrue(RequestItemParsingService::sameListedItem(
            ['name' => 'Комплект вкладышей башмака 10мм T-8K', 'article' => '1x4R52366A+2x4R52367A'],
            ['name' => 'Комплект вкладышей башмака 10мм T-8K LG Sigma', 'article' => '4R52366A, 4R52367A']));
        $this->assertTrue(RequestItemParsingService::sameListedItem(['name' => 'Башмак двери 4 отверстия 62х40х11 LG Sigma'], ['name' => 'Башмак двери 4 отверстия 62×40×11 направляющий']));
        $this->assertFalse(RequestItemParsingService::sameListedItem(['name' => 'Отводка двери левая'], ['name' => 'Отводка двери правая']));
    }

    public function test_repeated_block_inside_one_document_is_dropped(): void
    {
        $rows = [];
        foreach ([1, 2] as $copy) {
            foreach (['01', '02', '03', '04', '05', '06'] as $n) {
                $rows[] = ['name' => 'Кнопка маркировка «'.$n.'»', 'article' => 'BBP-'.$n, 'qty' => 50, '__source' => 'docx_attachment_7'];
            }
        }
        $rows[] = ['name' => 'Рамка зелёная', 'article' => 'BBR-1', 'qty' => 5, '__source' => 'docx_attachment_7'];
        $rows[] = ['name' => 'Кнопка маркировка «01»', 'article' => 'BBP-01', 'qty' => 10, '__source' => 'docx_attachment_7'];
        $out = $this->drop($rows);
        $this->assertCount(8, $out, 'повторённый блок ушёл, одиночный повтор остался');
    }

    public function test_different_lists_are_kept(): void
    {
        $out = $this->drop([
            ['name' => 'A', 'article' => 'A1', '__source' => 'pdf_attachment_1'], ['name' => 'B', 'article' => 'B1', '__source' => 'pdf_attachment_1'],
            ['name' => 'C', 'article' => 'C1', '__source' => 'email_body'], ['name' => 'D', 'article' => 'D1', '__source' => 'email_body'],
        ]);
        $this->assertCount(4, $out);
    }
}
