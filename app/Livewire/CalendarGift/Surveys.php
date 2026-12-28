<?php

namespace App\Livewire\CalendarGift;

use App\Enums\SurveyGrade;
use App\Models\CalendarGiftSurvey;
use App\Models\CalendarGiftSurveyScan;
use App\Services\CalendarGift\CalendarSurveyScanService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * «Календари» → «Анкеты»: ответы тех, кто получает календарь за анкету, — сводка по вопросам и сами ответы. Это отзывы
 * о компании, видят их секретарь и руководство. Бумажные анкеты — сканами: CRM читает их сама, сотрудник проверяет (ScanCheck).
 */
class Surveys extends Component
{
    use ForCalendarStaff;
    use WithFileUploads;

    /** До 20 МБ: скан листа А4, снимок с телефона. */
    private const SCAN_MAX_KB = 20480;

    /** Очередной скан: файлы уходят по одному. */
    public $scan = null;

    /** Скан, который сейчас проверяют. */
    public ?int $checking = null;

    public ?string $note = null;

    #[Url(as: 'low', except: false)]
    public bool $onlyLow = false;

    public function mount(): void
    {
        $this->ensureManages();
    }

    public function updatedScan(CalendarSurveyScanService $scans): void
    {
        $this->ensureManages();
        try {
            $this->validate(['scan' => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:'.self::SCAN_MAX_KB], [
                'scan.mimes' => 'Скан не загружен: подойдут PDF, JPG, PNG или WebP.', 'scan.max' => 'Скан не загружен: файл больше 20 МБ.',
            ]);
            if ($scans->store($this->scan, auth()->user()) === 0) {
                $this->addError('scan', 'Этот файл уже загружен: '.$this->scan->getClientOriginalName().'.');
            }
        } finally {
            $this->scan = null;
            unset($this->scans);
        }
    }

    public function removeScan(int $id, CalendarSurveyScanService $scans): void
    {
        $this->ensureManages();
        $scans->remove(CalendarGiftSurveyScan::query()->current()->findOrFail($id), auth()->user());
        $this->checking = $this->checking === $id ? null : $this->checking;
        unset($this->scans);
    }

    public function readAgain(int $id, CalendarSurveyScanService $scans): void
    {
        $this->ensureManages();
        $scans->queue(CalendarGiftSurveyScan::query()->current()->findOrFail($id));
        unset($this->scans);
    }

    public function check(int $id): void
    {
        $this->note = null;
        $this->checking = $this->scans->firstWhere('id', $id)?->status === CalendarGiftSurveyScan::STATUS_READ ? $id : null;
    }

    public function closeScan(): void
    {
        $this->checking = null;
    }

    #[On(ScanCheck::SAVED)]
    public function scanSaved(string $note): void
    {
        $this->note = $note;
        $this->checking = null;
        unset($this->scans, $this->answers, $this->rows, $this->summary);
    }

    /** Ещё не сохранённые сканы, старые — первыми. @return Collection<int, CalendarGiftSurveyScan> */
    #[Computed]
    public function scans(): Collection
    {
        return CalendarGiftSurveyScan::query()->current()->unsaved()->with('uploadedBy:id,name')->oldest('id')->get();
    }

    /** @return Collection<int, CalendarGiftSurvey> */
    #[Computed]
    public function answers(): Collection
    {
        return CalendarGiftSurvey::query()->current()->with('recipient', 'scan')->latest('id')->get();
    }

    /** @return Collection<int, CalendarGiftSurvey> */
    #[Computed]
    public function rows(): Collection
    {
        return $this->onlyLow
            ? $this->answers->filter(fn (CalendarGiftSurvey $s) => collect(array_keys(CalendarGiftSurvey::RATINGS))->contains(fn ($q) => $s->{$q}?->isLow() ?? false))->values()
            : $this->answers;
    }

    /** По каждому вопросу: сколько каких оценок и средняя. @return array<string, array{title: string, counts: array<int, int>, average: float}> */
    #[Computed]
    public function summary(): array
    {
        $out = [];
        foreach (CalendarGiftSurvey::RATINGS as $question => [$title]) {
            $grades = $this->answers->map(fn (CalendarGiftSurvey $s) => $s->{$question}?->value)->filter();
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
