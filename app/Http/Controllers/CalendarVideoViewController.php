<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCalendarVideoViewRequest;
use App\Services\CalendarGift\CalendarVideoCounter;
use Illuminate\Http\Response;

/** Счётчик просмотров роликов календаря: myzipcalendar.ru/video-view (deploy/nginx/myzipcalendar.conf). */
class CalendarVideoViewController extends Controller
{
    public function __invoke(StoreCalendarVideoViewRequest $request, CalendarVideoCounter $counter): Response
    {
        $counter->record($request->validated('code'), $request->validated('event'), $request->validated('visitor'));

        return response()->noContent();
    }
}
