<?php

namespace App\Http\Requests;

use App\Enums\SurveyGrade;
use App\Models\CalendarGiftRecipient;
use App\Models\CalendarGiftSurvey;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Анкета клиента с myzipcalendar.ru/anketa: без входа, заполняет получатель календаря. */
class StoreCalendarSurveyRequest extends FormRequest
{
    protected $redirectRoute = 'calendar-survey.show';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'contact_name' => ['required', 'string', 'min:2', 'max:255'],
            'company_name' => ['required', 'string', 'min:2', 'max:255'],
            // Телефон (10+ цифр) или e-mail — как в боте (CalendarGiftFlow).
            'phone' => ['required', 'string', 'max:50', function (string $attribute, mixed $value, Closure $fail) {
                if (filter_var(trim((string) $value), FILTER_VALIDATE_EMAIL) === false && strlen((string) preg_replace('/\D+/', '', (string) $value)) < 10) {
                    $fail('Напишите телефон (например, +7 900 123-45-67) или e-mail.');
                }
            }],
            'delivery' => ['required', Rule::in(array_keys(CalendarGiftRecipient::DELIVERIES))],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'consent' => ['accepted'],
        ];
        foreach (array_keys(CalendarGiftSurvey::RATINGS) as $question) {
            $rules[$question] = ['required', Rule::enum(SurveyGrade::class)];
            $rules[$question.'_comment'] = ['nullable', 'string', 'max:2000'];
        }
        foreach (array_keys(CalendarGiftSurvey::TEXTS) as $question) {
            $rules[$question] = ['nullable', 'string', 'max:4000'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $messages = [
            'contact_name.*' => 'Напишите ФИО получателя.',
            'company_name.*' => 'Напишите название организации.',
            'phone.required' => 'Напишите телефон или e-mail для связи.',
            'phone.max' => 'Напишите один телефон или один e-mail.',
            'delivery.*' => 'Выберите, как получить календарь.',
            'consent.accepted' => 'Без согласия мы не сможем сохранить ваши данные и передать календарь.',
            'max' => 'Слишком длинный текст — сократите, пожалуйста.',
        ];
        foreach (array_keys(CalendarGiftSurvey::RATINGS) as $question) {
            $messages[$question.'.required'] = $messages[$question.'.enum'] = 'Выберите оценку.';
        }

        return $messages;
    }
}
