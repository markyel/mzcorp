<?php

namespace App\Livewire\CalendarGift;

use App\Enums\SurveyGrade;
use App\Models\CalendarGiftSurvey;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Календари» → «Анкеты»: ответы тех, кто получает календарь за анкету, — сводка по вопросам и сами ответы. Это отзывы
 * о компании, видят их секретарь и руководство.
 */
class Surveys extends Component
{
    use ForCalendarStaff;

    #[Url(as: 'low', except: false)]
    public bool $onlyLow = false;

    public function mount(): void
    {
        $this->ensureManages();
    }

    /** @return Collection<int, CalendarGiftSurvey> */
    #[Computed]
    public function answers(): Collection
    {
        return CalendarGiftSurvey::query()->current()->with('recipient')->latest('id')->get();
    }

    /** @return Collection<int, CalendarGiftSurvey> */
    #[Computed]
    public function rows(): Collection
    {
        return $this->onlyLow
            ? $this->answers->filter(fn (CalendarGiftSurvey $s) => collect(array_keys(CalendarGiftSurvey::RATINGS))->contains(fn ($q) => $s->{$q}->isLow()))->values()
            : $this->answers;
    }

    /** По каждому вопросу: сколько каких оценок и средняя. @return array<string, array{title: string, counts: array<int, int>, average: float}> */
    #[Computed]
    public function summary(): array
    {
        $out = [];
        foreach (CalendarGiftSurvey::RATINGS as $question => [$title]) {
            $grades = $this->answers->map(fn (CalendarGiftSurvey $s) => $s->{$question}->value);
            $out[$question] = [
                'title' => $title,
                'counts' => collect(SurveyGrade::cases())->mapWithKeys(fn (SurveyGrade $g) => [$g->value => $grades->filter(fn ($v) => $v === $g->value)->count()])->all(),
                'average' => round((float) $grades->avg(), 1),
            ];
        }

        return $out;
    }

    public function render()
    {
        return view('livewire.calendar-gift.surveys');
    }
}
