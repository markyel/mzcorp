{{-- Меню «⋮» позиции — одно на список: кнопка строки (data-row-menu) передаёт id, признаки и подпись, меню встаёт под ней.
     Состояние rowMenu / rowMenuOpen и toggleRowMenu — в x-data контейнера списка (detail.blade.php).
     Признаки: n — есть название, a — есть название или артикул, c — привязана к каталогу, p — ждёт каталог, v — действующая. --}}
<div x-show="rowMenuOpen" x-cloak x-transition.origin.top.right
     @click.outside="if (! $event.target.closest('[data-row-menu]')) rowMenuOpen = false"
     @keydown.escape.window="rowMenuOpen = false"
     :style="{ top: rowMenu.top + 'px', right: rowMenu.right + 'px' }"
     style="position:absolute"
     class="z-30 w-[220px] py-1 bg-surface border border-border rounded-md shadow-lg text-left text-[12.5px]">
    <button type="button" x-show="rowMenu.flags.includes('n')"
            @click="rowMenuOpen = false; $wire.dispatch('open-item-edit', { itemId: rowMenu.id })"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">📝 Редактировать…</button>
    <button type="button" x-show="rowMenu.flags.includes('a')"
            @click="rowMenuOpen = false; $wire.refreshItemCatalog(rowMenu.id)"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔄 Обновить из каталога</button>
    <button type="button" x-show="rowMenu.flags.includes('c')"
            @click="rowMenuOpen = false; $wire.unbindItemCatalog(rowMenu.id)"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔓 Отвязать от каталога</button>
    <button type="button" x-show="rowMenu.flags.includes('a')"
            @click="rowMenuOpen = false; $wire.dispatch('open-catalog-similar', { itemId: rowMenu.id })"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔍 Похожие из каталога…</button>
    <button type="button"
            @click="rowMenuOpen = false; $wire.dispatch('open-catalog-link', { itemId: rowMenu.id })"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">🔗 Привязать вручную…</button>
    <button type="button"
            @click="rowMenuOpen = false; $dispatch('open-variant-rows', { ids: [rowMenu.id] })"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1"
            title="Предложить клиенту другой бренд или модель на выбор — цена из каталога">➕ Добавить вариант…</button>
    <button type="button"
            @click="rowMenuOpen = false; $wire.dispatch('open-photo-rebind', { itemId: rowMenu.id })"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">📷 Сменить фото…</button>
    <button type="button" x-show="rowMenu.flags.includes('p')"
            @click="rowMenuOpen = false; if (confirm('Подтвердить, что SKU «' + rowMenu.article + '» отсутствует в каталоге?')) $wire.markItemCatalogNotFound(rowMenu.id)"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">❌ Нет в каталоге</button>
    <div class="my-1 border-t border-border-subtle"></div>
    <button type="button" x-show="! rowMenu.flags.includes('v')"
            @click="rowMenuOpen = false; $wire.restoreItem(rowMenu.id)"
            class="block w-full text-left px-3 py-1.5 hover:bg-surface-2 text-fg-1">↩ Восстановить позицию</button>
    <button type="button" x-show="rowMenu.flags.includes('v')"
            @click="rowMenuOpen = false; if (confirm('Удалить позицию «' + rowMenu.label + '»?')) $wire.softDeleteItem(rowMenu.id)"
            class="block w-full text-left px-3 py-1.5 hover:bg-red-50 text-red-700">🗑 Удалить позицию</button>
</div>
