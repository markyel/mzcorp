{{-- Новая заявка ждёт проверки состава и подбора (шаг «Проверить позиции и подбор», Detail::itemsCheckPending):
     всё ли заведено из письма и к тем ли карточкам каталога привязано. Кнопка снимает шаг (Detail::confirmItemsChecked). --}}
@if($this->itemsCheckPending)
    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 10px 14px; border: 1px solid var(--sky-200, #bae6fd); border-radius: 8px; background: var(--sky-50, #f0f9ff); font-size: 13px; color: var(--fg-1);">
        <span style="flex: 1 1 260px; min-width: 0;">Новая заявка: проверьте, всё ли заведено из письма и верно ли подобраны карточки каталога. От этого зависят КП, цены и шаги.</span>
        <button type="button" class="btn btn-primary btn-sm" wire:click="confirmItemsChecked" wire:loading.attr="disabled">Всё верно — позиции проверены</button>
    </div>
@endif
