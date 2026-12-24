<?php

namespace App\Services\Request;

use App\Models\Request;
use Illuminate\Support\Collection;

/**
 * Строка «Связанные заявки» в шапке карточки: одним списком то, что раньше стояло пятью отдельными блоками —
 * общий менеджер (sticky), продолжение архивной, повторы, объединённые. Пустых групп нет.
 *
 * Группа: label, title, links = [['request' => Request, 'title' => string]].
 */
class RequestCardLinks
{
    /** Почему заявка у этого менеджера: [коротко, подробно]. */
    private const STICKY = [
        'direct_mailbox' => ['письмо пришло в личный ящик менеджера', 'Назначена без очереди'],
        'addressed_mailbox' => ['клиент адресовал письмо менеджеру лично', 'Адрес менеджера в «Кому» или «Копии» — назначена без очереди'],
        'catalog' => ['тот же товар', 'Тот же товар каталога уже у этого менеджера'],
        'client' => ['тот же клиент', 'У менеджера есть открытая заявка этого клиента'],
        'text' => ['похожие позиции', 'Совпали артикул или название позиции'],
    ];

    /** Пояснение у имени менеджера, когда заявка назначена по адресу письма, а не по связанной заявке. */
    public function managerHint(array $sticky): ?string
    {
        return in_array($sticky['kind'] ?? null, ['direct_mailbox', 'addressed_mailbox'], true) ? self::STICKY[$sticky['kind']][0] : null;
    }

    /**
     * @param  array  $sticky  Detail::sticky()
     * @param  Collection  $connections  Detail::stickyConnections()
     * @param  array  $twins  Detail::twinLinks()
     */
    public function groups(Request $request, array $sticky, Collection $connections, array $twins): array
    {
        $out = [];
        $add = function (string $label, string $title, iterable $requests, ?callable $hint = null) use (&$out) {
            $links = [];
            foreach ($requests as $r) {
                $links[] = ['request' => $r, 'title' => $hint ? $hint($r) : $r->status->label()];
            }
            if ($links !== []) {
                $out[] = compact('label', 'title', 'links');
            }
        };

        $by = $connections->keyBy(fn ($c) => $c['request']->id);
        [$label, $title] = self::STICKY[$sticky['kind'] ?? ''] ?? ['у того же менеджера', 'Заявки, из-за которых эта попала к тому же менеджеру, — и наоборот'];
        $add($this->managerHint($sticky) ? 'у того же менеджера' : $label, $title, $connections->pluck('request'), function ($r) use ($by) {
            $c = $by[$r->id];
            $how = match (true) {
                $c['forward'] && $c['reverse'] => 'Назначены одному менеджеру друг из-за друга',
                $c['forward'] => 'Эта заявка назначена вслед за '.$r->internal_code,
                default => $r->internal_code.' назначена вслед за этой',
            };

            return implode(' · ', array_filter([$how, $r->status->label(), $r->subject ? mb_strimwidth($r->subject, 0, 60, '…') : null]));
        });

        if ($request->isInheritanceChild() && $request->inheritanceParent) {
            $add('продолжение архивной', 'Клиент вернулся к тем же позициям', [$request->inheritanceParent]);
        } elseif ($request->isInheritanceParent()) {
            $add('продолжена в', 'Новые заявки по тем же позициям', $request->inheritanceChildren()->orderByDesc('created_at')->get(['id', 'internal_code', 'status']));
        }

        $who = fn ($r) => implode(' · ', array_filter([$r->client_email, $r->status->label()]));
        if ($twins['of']) {
            $ground = $twins['ground'] ? ': '.$twins['ground']->label().($twins['similarity'] !== null ? ', '.$twins['similarity'].'%' : '') : '';
            $add('повтор заявки', 'Тот же состав пришёл раньше — один спрос, поэтому тот же менеджер'.$ground, [$twins['of']], $who);
        }
        $add('повторы', 'Позже пришли заявки с тем же составом — они у того же менеджера', $twins['twins'], $who);

        $merged = fn ($r) => implode(' · ', array_filter([$r->client_name, $r->merged_at?->format('d.m.Y H:i')]));
        $add('объединены с этой', 'Их письма и позиции перенесены сюда',
            $request->mergedFrom()->orderByDesc('merged_at')->orderByDesc('id')->get(['id', 'internal_code', 'merged_at', 'client_name', 'status']), $merged);
        if ($request->merged_into_id && ($into = Request::find($request->merged_into_id))) {
            $add('объединена с', 'Письма и позиции этой заявки — там', [$into],
                fn ($r) => implode(' · ', array_filter([$r->client_name, $request->merged_at?->format('d.m.Y H:i')])));
        }

        return $out;
    }
}
