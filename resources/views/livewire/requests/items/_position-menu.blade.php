{{-- Меню «⋮» позиции — одно на список: кнопка строки (data-row-menu) передаёт id, признаки и подпись, меню встаёт под ней.
     Состояние rowMenu / rowMenuOpen и toggleRowMenu — в x-data контейнера списка (detail.blade.php).
     Признаки: a — есть название или артикул, c — привязана к каталогу, p — ждёт каталог, v — действующая. --}}
<div x-show="rowMenuOpen" x-cloak x-transition.origin.top.right
     @click.outside="if (! $event.target.closest('[data-row-menu]')) rowMenuOpen = false"
     @keydown.escape.window="rowMenuOpen = false"
     :style="{ top: rowMenu.top + 'px', right: rowMenu.right + 'px' }"
     style="position:absolute"
     class="pos-menu">
    <button type="button" x-show="rowMenu.flags.includes('v')"
            @click="rowMenuOpen = false; $wire.togglePositionExpand(rowMenu.id)"
           >Открыть или свернуть</button>
    <button type="button" x-show="rowMenu.flags.includes('a')"
            @click="rowMenuOpen = false; $wire.refreshItemCatalog(rowMenu.id)"
           >Подобрать заново</button>
    <button type="button" x-show="rowMenu.flags.includes('c')"
            @click="rowMenuOpen = false; $wire.unbindItemCatalog(rowMenu.id)"
           >Отвязать от каталога</button>
    <button type="button" x-show="rowMenu.flags.includes('a')"
            @click="rowMenuOpen = false; $wire.dispatch('open-catalog-similar', { itemId: rowMenu.id })"
           >Похожие из каталога</button>
    <button type="button"
            @click="rowMenuOpen = false; $wire.dispatch('open-catalog-link', { itemId: rowMenu.id })"
           >Поиск в каталоге</button>
    <button type="button"
            @click="rowMenuOpen = false; $dispatch('open-variant-rows', { ids: [rowMenu.id] })"
           
            title="Предложить клиенту другой бренд или модель на выбор — цена из каталога">Добавить вариант</button>
    <button type="button"
            @click="rowMenuOpen = false; $wire.dispatch('open-photo-rebind', { itemId: rowMenu.id })"
           >Сменить фото</button>
    <button type="button" x-show="rowMenu.flags.includes('p')"
            @click="rowMenuOpen = false; if (confirm('Подтвердить, что SKU «' + rowMenu.article + '» отсутствует в каталоге?')) $wire.markItemCatalogNotFound(rowMenu.id)"
           >Нет в каталоге</button>
    <div class="my-1 border-t border-border-subtle"></div>
    <button type="button" x-show="! rowMenu.flags.includes('v')"
            @click="rowMenuOpen = false; $wire.restoreItem(rowMenu.id)"
           >Восстановить позицию</button>
    <button type="button" x-show="rowMenu.flags.includes('v')"
            @click="rowMenuOpen = false; if (confirm('Удалить позицию «' + rowMenu.label + '»?')) $wire.softDeleteItem(rowMenu.id)"
            style="color: var(--red-700)">Удалить позицию</button>
</div>
