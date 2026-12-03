<?php

namespace App\Services\Request\Dialog;

use App\Models\Request;
use App\Models\RequestDialog;
use App\Models\RequestPicture;
use App\Services\Request\Picture\RequestPictureBuilder;

/**
 * Сверка «чей ход» пошагового разбора с картиной заявки: кто кому должен — мы клиенту, клиент нам, поставщик нам, мы
 * поставщику. Картина считает долги по позициям, документам и разбору переписки (RequestPictureBuilder::owed), разбор —
 * по открытым целям писем (DialogState::owed). Расхождение — повод разобрать заявку глазами.
 */
class RequestDialogCompare
{
    /** Направления долга: [кто, кому]. */
    public const DIRECTIONS = ['мы→клиент', 'клиент→мы', 'поставщик→мы', 'мы→поставщик'];

    /**
     * @return array{code: string, status: ?string, letters: int, dialog: array<string, list<string>>, picture: array<string, list<string>>, differ: list<string>, ready: bool}
     */
    public function compare(Request $r): array
    {
        $row = RequestDialog::query()->where('request_id', $r->id)->first();
        $state = DialogState::fromArray($row?->state);
        $dialog = array_fill_keys(self::DIRECTIONS, []);
        foreach ($state->owed() as $o) {
            $dialog[$o['who'].'→'.$o['to']][] = "#{$o['since']} {$o['what']}";
        }
        $picture = array_fill_keys(self::DIRECTIONS, []);
        $map = [RequestPictureBuilder::WHO_WE => 'мы', RequestPictureBuilder::WHO_CLIENT => 'клиент', RequestPictureBuilder::WHO_SUPPLIER => 'поставщик'];
        $pic = RequestPicture::query()->where('request_id', $r->id)->value('picture');
        $pic = is_array($pic) ? $pic : (json_decode((string) $pic, true) ?: []);
        foreach ((array) ($pic['owed'] ?? []) as $o) {
            $dir = ($map[$o['who'] ?? ''] ?? '?').'→'.($map[$o['to'] ?? ''] ?? '?');
            if (isset($picture[$dir])) {
                $picture[$dir][] = (string) ($o['key'] ?? '').': '.(string) ($o['what'] ?? '');
            }
        }
        $differ = [];
        foreach (self::DIRECTIONS as $d) {
            if (($dialog[$d] === []) !== ($picture[$d] === [])) {
                $differ[] = $d;
            }
        }

        return ['code' => (string) $r->internal_code, 'status' => $r->status?->value, 'letters' => (int) ($row?->letters_done ?? 0),
            'dialog' => $dialog, 'picture' => $picture, 'differ' => $differ, 'ready' => $row !== null && (array) $row->letter_keys !== []];
    }
}
