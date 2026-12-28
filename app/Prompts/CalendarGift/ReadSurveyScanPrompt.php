<?php

namespace App\Prompts\CalendarGift;

use App\Enums\SurveyGrade;
use App\Models\CalendarGiftSurvey;

/**
 * Чтение скана бумажной анкеты (бланк public/myzipcalendar/anketa.pdf): что отмечено и что написано от руки. Модель только
 * переписывает увиденное; пустое — null, несколько отметок — все, решает сотрудник.
 */
class ReadSurveyScanPrompt
{
    /** @return list<array{role: string, content: mixed}> */
    public function build(string $imageDataUri): array
    {
        $grades = implode(', ', array_map(fn (SurveyGrade $g) => '«'.$g->label().'»', SurveyGrade::cases()));
        $questions = '';
        foreach (array_values(CalendarGiftSurvey::RATINGS) as $i => [, $question]) {
            $questions .= '- '.array_keys(CalendarGiftSurvey::RATINGS)[$i].' — вопрос '.($i + 1).' «'.$question."»\n";
        }
        $system = <<<SYS
Ты переписываешь в JSON бумажную анкету, которую клиент заполнил от руки. На изображении — скан или снимок бланка «Анкета клиента»;
он может быть немного наклонён, бледный.

Вопросы 1–4 — оценки. Под каждым вопросом в одну строку слева направо семь квадратов, название стоит СПРАВА от своего квадрата:
{$grades}.
{$questions}
Для каждого из этих вопросов:
- marks — список названий, которые отметил клиент: галочка, крестик, штриховка в квадрате слева от названия или обведённое название.
  Хвост галочки часто выходит за квадрат вправо — важен квадрат, в котором галочка начинается. Зачёркнутая вместе с названием отметка —
  исправление, её не указывай. Ничего не отмечено — []. Отмечено несколько — перечисли все.
- comment — что написано от руки на строке «Комментарии и предложения» под этим вопросом, или null.

Остальное:
- improve — ответ на вопрос 5 (левая колонка), strengths — на вопрос 6 (правая колонка), other — на вопрос 7;
- contact_name, company_name, phone, email — рукописное в полях «Контактное лицо», «Организация», «Телефон», «E-mail»;
- pickup — отмечен ли квадрат «Заберу сам из офиса»; with_order — отмечен ли квадрат «Положите в мой заказ»;
- invoice_number — рукописный номер после «счёт №» или null;
- consent — отмечен ли квадрат «Согласен на обработку…»; signed — есть ли подпись на строке «Подпись».

Правила:
- Переписывай рукописный текст дословно, строки одного ответа соединяй пробелом. Ничего не добавляй, не исправляй и не додумывай.
- Напечатанный текст бланка (вопросы, подписи полей, телефоны и почта компании в шапке) — не ответы клиента.
- Поле пустое — null. Слово не разобрать — поставь вместо него […].
- is_form = false, если на изображении не эта анкета или страница пустая; тогда остальные поля не нужны.

Ответ — только JSON:
{"is_form": true, "price": {"marks": [], "comment": null}, "supply": {"marks": [], "comment": null}, "speed": {"marks": [], "comment": null},
"overall": {"marks": [], "comment": null}, "improve": null, "strengths": null, "other": null, "contact_name": null, "company_name": null,
"phone": null, "email": null, "pickup": false, "with_order": false, "invoice_number": null, "consent": false, "signed": false}
SYS;

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => 'Перепиши эту анкету в JSON.'],
                ['type' => 'image_url', 'image_url' => ['url' => $imageDataUri, 'detail' => 'high']],
            ]],
        ];
    }
}
