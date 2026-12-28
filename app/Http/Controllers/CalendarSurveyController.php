<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCalendarSurveyRequest;
use App\Models\CalendarGiftRecipient;
use App\Services\CalendarGift\CalendarGiftFlow;
use App\Services\CalendarGift\CalendarHandout;
use App\Services\CalendarGift\CalendarSurveyService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Анкета клиента вместо подписки на канал: myzipcalendar.ru/anketa (кнопка «У меня нет мессенджеров — заполню анкету»). */
class CalendarSurveyController extends Controller
{
    private const DONE = 'calendar_survey_done';

    public function show(Request $request, CalendarGiftFlow $flow, CalendarHandout $handout): View
    {
        if ($request->boolean('new')) {
            $request->session()->forget(self::DONE);
        }
        $done = (array) $request->session()->get(self::DONE, []);
        $mine = isset($done['id']) ? CalendarGiftRecipient::query()->current()->find($done['id']) : null;

        return view('calendar-gift.survey', [
            'open' => $flow->isOpen(),
            'campaign' => $flow->campaign(),
            'mine' => $mine,
            // Код — только тому, кто записался этой анкетой: чужую запись по имени и телефону не показываем.
            'created' => (bool) ($done['created'] ?? false),
            'ready' => $mine !== null && $handout->started((string) $mine->delivery),
        ]);
    }

    public function store(StoreCalendarSurveyRequest $request, CalendarGiftFlow $flow, CalendarSurveyService $surveys): RedirectResponse
    {
        // Поле-ловушка: человек его не видит, заполняют только роботы.
        if (! $flow->isOpen() || $request->filled('website')) {
            return redirect()->route('calendar-survey.show');
        }
        $result = $surveys->submit($request->validated());
        $request->session()->put(self::DONE, ['id' => $result['recipient']->id, 'created' => $result['created']]);

        return redirect()->route('calendar-survey.show');
    }
}
