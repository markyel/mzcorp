<?php

namespace App\Http\Requests;

use App\Services\CalendarGift\CalendarVideoCounter;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Сообщение страницы ролика (public/myzipcalendar/video-count.js). */
class StoreCalendarVideoViewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Сессии у маршрута нет: возвращать на форму с ошибками некуда. */
    protected function failedValidation(Validator $validator): void
    {
        abort(422);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9]{8,32}$/'],
            'event' => ['required', Rule::in(CalendarVideoCounter::EVENTS)],
            'visitor' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'],
        ];
    }
}
