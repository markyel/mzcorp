<?php

namespace App\Livewire\Admin\Managers;

use App\Enums\ComplexityLevel;
use App\Enums\Role as RoleEnum;
use App\Models\User;
use App\Services\Request\WorkingHoursService;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * Создание / редактирование пользователя CRM (Phase 1.13).
 *
 * Поля: ФИО, email (логин), пароль (опционально для edit, обязателен для create),
 * роль (одна из 4-х). Сохраняем через User::create() / update() + spatie syncRoles().
 *
 * После save():
 *   create → редирект на managers.edit/{id} (там появится блок «Личный ящик»).
 *   update → flash + редирект на managers.index.
 */
class Editor extends Component
{
    public ?int $userId = null;

    #[Validate('required|string|min:2|max:120')]
    public string $name = '';

    #[Validate('required|email|max:200')]
    public string $email = '';

    public string $password = '';
    public string $passwordConfirmation = '';

    /**
     * Роль. Допустимые значения проверяются в save() против availableRoles()
     * (то есть против RoleEnum), а НЕ списком в атрибуте: раньше тут стоял
     * хардкод `in:manager,head_of_sales,secretary,director,admin`, в который
     * забыли добавить `procurement` при вводе роли «Снабжение». В выпадающем
     * списке роль была (availableRoles() честно отдаёт все case'ы enum), но
     * сохранение молча падало на валидации — директор не мог создать
     * пользователя-снабженца. Держим один источник правды.
     */
    #[Validate('required|string')]
    public string $role = 'manager';

    /**
     * Плановая нагрузка в % (100 — норма, 50 — в 2 раза меньше, 200 — в 2 раза больше).
     * Применяется только для ролей-исполнителей (manager / head_of_sales);
     * для secretary / director / admin поле скрыто, значение хранится но игнорируется
     * в AssignmentService (они не попадают в available()).
     */
    // 1..500 — согласовано с DB-констрейнтом users_load_weight_range_chk
    // (ослаблен до BETWEEN 1 AND 500 миграцией 2026_07_21). Расчёт нагрузки
    // сам клампит вес max(1, …), поэтому 1% безопасно (нет деления на ноль).
    #[Validate('required|integer|between:1,500')]
    public int $loadWeight = 100;

    /**
     * Потолок сложности заявок в round-robin: '' — без ограничения, иначе
     * значение ComplexityLevel. Отстающему менеджеру РОП ставит «только
     * лёгкие» и поднимает по мере роста. См. ManagerComplexityGate.
     */
    public string $maxComplexityLevel = '';

    /** Жёсткий режим: только заявки, где все позиции пришли M-артикулом. */
    public bool $onlyInternalSku = false;

    /** Личный график «ЧЧ:ММ»; оба пустые — как у организации. См. WorkingHoursService. */
    public string $workStart = '';

    public string $workEnd = '';

    public function mount(?User $user = null): void
    {
        if ($user && $user->exists) {
            $this->userId = $user->id;
            $this->name = $user->name;
            $this->email = $user->email;
            $this->role = $user->roles->first()?->name ?? 'manager';
            $this->loadWeight = (int) ($user->load_weight ?? 100);
            $this->maxComplexityLevel = $user->max_complexity_level?->value ?? '';
            $this->onlyInternalSku = (bool) $user->only_internal_sku_requests;
            $this->workStart = (string) ($user->work_start ?? '');
            $this->workEnd = (string) ($user->work_end ?? '');

            // Защита: не-админ не может открывать страницу редактирования
            // admin-юзера. РОП/директор не должны даже видеть, что такой есть.
            if ($user->hasRole(RoleEnum::Admin->value) && ! $this->currentIsAdmin()) {
                abort(403, 'Управление админ-учётками доступно только админу.');
            }
        }
    }

    /**
     * Текущий авторизованный пользователь — admin?
     */
    private function currentIsAdmin(): bool
    {
        return (bool) auth()->user()?->hasRole(RoleEnum::Admin->value);
    }

    /**
     * Список ролей, доступных для назначения текущим пользователем.
     * Не-админ не может назначить роль `admin`.
     *
     * @return array<int, RoleEnum>
     */
    private function availableRoles(): array
    {
        $all = RoleEnum::cases();
        if ($this->currentIsAdmin()) {
            return $all;
        }

        return array_values(array_filter($all, static fn (RoleEnum $r): bool => $r !== RoleEnum::Admin));
    }

    public function save()
    {
        $this->validate();

        // Запрет назначать admin не-админом (на случай обхода UI).
        if ($this->role === RoleEnum::Admin->value && ! $this->currentIsAdmin()) {
            $this->addError('role', 'Роль «Админ» может назначить только админ.');
            return null;
        }

        // Роль должна быть из доступных текущему пользователю (RoleEnum + гейт
        // админа выше). Единственная проверка допустимых значений — здесь,
        // поэтому новая роль в enum автоматически становится назначаемой.
        $allowedRoles = array_map(static fn (RoleEnum $r): string => $r->value, $this->availableRoles());
        if (! in_array($this->role, $allowedRoles, true)) {
            $this->addError('role', 'Выберите роль из списка.');
            return null;
        }
        // Запрет править admin-учётку не-админом.
        if ($this->userId) {
            $target = User::find($this->userId);
            if ($target && $target->hasRole(RoleEnum::Admin->value) && ! $this->currentIsAdmin()) {
                abort(403);
            }
        }

        // Личный график: оба поля пустые (как у организации) или оба заданы и начало раньше конца.
        $start = WorkingHoursService::minutes($this->workStart);
        $end = WorkingHoursService::minutes($this->workEnd);
        if (($this->workStart !== '' || $this->workEnd !== '') && ($start === null || $end === null || $end <= $start)) {
            $this->addError('workStart', 'Укажите начало и конец рабочего дня (начало раньше конца) или оставьте оба поля «как у организации».');

            return null;
        }

        // Уникальность email — отдельной проверкой, чтобы корректно учитывать
        // edit (исключить текущую запись из уникальности).
        $duplicate = User::query()
            ->where('email', $this->email)
            ->when($this->userId, fn ($q) => $q->where('id', '!=', $this->userId))
            ->exists();
        if ($duplicate) {
            $this->addError('email', 'Пользователь с таким email уже существует.');

            return null;
        }

        // Пароль обязателен на create, опционален на edit.
        if (! $this->userId) {
            if (strlen($this->password) < 8) {
                $this->addError('password', 'Минимум 8 символов.');

                return null;
            }
            if ($this->password !== $this->passwordConfirmation) {
                $this->addError('passwordConfirmation', 'Пароли не совпадают.');

                return null;
            }
        } elseif ($this->password !== '' || $this->passwordConfirmation !== '') {
            if (strlen($this->password) < 8) {
                $this->addError('password', 'Минимум 8 символов.');

                return null;
            }
            if ($this->password !== $this->passwordConfirmation) {
                $this->addError('passwordConfirmation', 'Пароли не совпадают.');

                return null;
            }
        }

        if ($this->userId) {
            $user = User::findOrFail($this->userId);
            $user->fill([
                'name' => $this->name,
                'email' => $this->email,
                'load_weight' => $this->loadWeight,
                'max_complexity_level' => $this->complexityLimitValue(),
                'only_internal_sku_requests' => $this->onlyInternalSku,
                'work_start' => $this->workStart !== '' ? $this->workStart : null,
                'work_end' => $this->workEnd !== '' ? $this->workEnd : null,
            ]);
            if ($this->password !== '') {
                $user->password = $this->password; // hash через cast
            }
            // Роль менеджера дали тому, кто заявок не вёл, — приём включает руководитель, как у нового.
            $startsHandling = in_array($this->role, RoleEnum::requestHandlerRoles(), true) && ! $user->hasAnyRole(RoleEnum::requestHandlerRoles());
            if ($startsHandling) {
                $user->intake_paused = true;
            }
            $user->save();
            $user->syncRoles([$this->role]);

            session()->flash('status', "«{$user->name}» обновлён.");

            return $this->redirect(route('managers.index'), navigate: true);
        }

        $user = User::create([
            'name' => $this->name,
            'email' => $this->email,
            'password' => $this->password, // hash через cast
            'load_weight' => $this->loadWeight,
            'max_complexity_level' => $this->complexityLimitValue(),
            'only_internal_sku_requests' => $this->onlyInternalSku,
            'work_start' => $this->workStart !== '' ? $this->workStart : null,
            'work_end' => $this->workEnd !== '' ? $this->workEnd : null,
            // Заявки — не с момента создания учётки, а когда человек выйдет: 17.12.2026 новый менеджер получил пять за 10 минут.
            'intake_paused' => $handles = in_array($this->role, RoleEnum::requestHandlerRoles(), true),
        ]);
        $user->assignRole($this->role);

        session()->flash('status', "«{$user->name}» — учётка создана. Подключите личный ящик ниже."
            .($handles ? ' Заявки пока не приходят: когда сотрудник выйдет, нажмите «Начать приём заявок» в списке менеджеров.' : ''));

        // Редирект на edit, чтобы РОП сразу мог привязать ящик в том же сценарии.
        return $this->redirect(route('managers.edit', $user), navigate: true);
    }

    /**
     * Потолок сложности в БД: '' → NULL (без ограничения), иначе валидное
     * значение ComplexityLevel. Мусор из формы превращается в NULL.
     */
    private function complexityLimitValue(): ?string
    {
        return ComplexityLevel::tryFrom($this->maxComplexityLevel)?->value;
    }

    public function render()
    {
        [$orgStart, $orgEnd] = app(WorkingHoursService::class)->organization();

        return view('livewire.admin.managers.editor', [
            'roles' => $this->availableRoles(),
            'complexityLevels' => ComplexityLevel::cases(),
            'hourOptions' => WorkingHoursService::options(),
            'orgHours' => WorkingHoursService::hhmm($orgStart).'–'.WorkingHoursService::hhmm($orgEnd),
        ]);
    }
}
