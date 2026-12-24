<?php

namespace App\Livewire\Requests;

use App\Models\MessengerMessage;
use App\Models\Request;
use App\Services\Bot\BotDocumentMailer;
use App\Services\Bot\BotThreadService;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Окно переписки с клиентом в Telegram/MAX поверх карточки заявки — как окно
 * письма: перетаскивается, растягивается, сворачивается. Решение заказчика:
 * клиент пришёл из мессенджера — уточнения там же, а не письмом. Видна вся
 * переписка по заявке, отправка текста и файлов прямо в мессенджер.
 */
class MessengerDialog extends Component
{
    use Concerns\ActsOnMessengerMessages;
    use WithFileUploads;

    public int $requestId;

    public bool $open = false;

    public string $text = '';

    /** @var array<int, \Livewire\Features\SupportFileUploads\TemporaryUploadedFile> */
    public array $uploads = [];

    public ?string $error = null;

    public ?string $flash = null;

    /** Файлы — копией на почту клиента: бот обещает КП и счета на e-mail (MZ2026-01628). */
    public bool $alsoEmail = true;

    /** Ссылка из уведомления «Клиент написал…» (?chat=1) открывает окно сразу. */
    public function mount(int $requestId): void
    {
        $this->requestId = $requestId;
        if (request()->query('chat')) {
            $this->open = true;
            $this->markRead();
        }
    }

    #[On('open-messenger')]
    public function show(?int $requestId = null): void
    {
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        $this->open = true;
        $this->error = $this->flash = null;
        $this->markRead();
        unset($this->messages);
    }

    /** Кнопка «Написать в Telegram/MAX» в карточке (12.11.2026): сразу живой чат — бот замолкает. */
    #[On('take-messenger-live')]
    public function takeFromCard(?int $requestId = null): void
    {
        if ($requestId !== null && $requestId !== $this->requestId) {
            return;
        }
        if (! $this->canWrite()) {
            $this->show($requestId);

            return;
        }
        $this->takeLive();
    }

    public function close(): void
    {
        $this->open = false;
    }

    /** Опрос каждые 8 с: при открытом окне — подтянуть новые сообщения клиента. */
    public function refreshIfOpen(): void
    {
        if (! $this->open) {
            $this->skipRender();

            return;
        }
        $this->markRead();
        unset($this->messages, $this->presence);
    }

    /**
     * Ответственный менеджер видит переписку — сообщения клиента прочитаны:
     * сигнал и письмо-сводка (bot:chat-digest) о них больше не нужны. РОП или
     * коллега, заглянувшие в окно, отметку не снимают — менеджер не увидел.
     */
    private function markRead(): void
    {
        if ((int) $this->request->assigned_user_id === (int) auth()->id()) {
            MessengerMessage::markReadForRequest($this->requestId);
        }
    }

    #[Computed]
    public function request(): Request
    {
        $request = Request::query()->with('messengerChat')->findOrFail($this->requestId);
        abort_unless($request->isViewableBy(auth()->user()), 403);

        return $request;
    }

    /** @return Collection<int, MessengerMessage> */
    #[Computed]
    public function messages(): Collection
    {
        return MessengerMessage::query()
            ->where('request_id', $this->requestId)
            ->with('author:id,name')
            ->orderBy('id')
            ->get();
    }

    #[Computed]
    public function presence(): ?array
    {
        $chat = $this->request->messengerChat;

        return $chat ? BotThreadService::presence($chat) : null;
    }

    public function canWrite(): bool
    {
        return $this->request->isAccessibleBy(auth()->user());
    }

    /**
     * «Взять чат на себя» (12.11.2026): живой разговор в окне поверх сайта, бот молчит; через
     * BotLiveChatService::IDLE_MINUTES тишины или по кнопке чат вернётся боту.
     */
    public function takeLive(): void
    {
        abort_unless($this->canWrite(), 403);
        $chat = $this->request->messengerChat;
        if ($chat === null) {
            return;
        }
        $res = app(\App\Services\Bot\BotLiveChatService::class)->take($chat, auth()->user(), $this->request);
        if (! $res['ok']) {
            // Взять нельзя (ведёт коллега, клиент отключил бота) — окно переписки с причиной: написать можно и так.
            $this->open = true;
            $this->error = $res['message'];
            unset($this->messages, $this->presence);

            return;
        }
        $this->open = false;
        $this->dispatch('live-chat-opened');
        $this->dispatch('toast', type: 'success', message: $res['message']);
    }

    /**
     * Убрать прикреплённый файл. Не removeUpload: так называется встроенное действие
     * WithFileUploads — Livewire перехватывал клик и падал с «Property [$0] not found» (13.11.2026).
     */
    public function dropUpload(int $i): void
    {
        unset($this->uploads[$i]);
        $this->uploads = array_values($this->uploads);
    }

    public function send(): void
    {
        $this->error = $this->flash = null;
        abort_unless($this->canWrite(), 403);
        $this->validate([
            'text' => ['nullable', 'string', 'max:3500'],
            'uploads' => ['array', 'max:'.BotThreadService::MAX_FILES],
            'uploads.*' => ['file', 'max:'.(BotThreadService::MAX_FILE_BYTES / 1024)],
        ], [
            'uploads.max' => 'Не больше '.BotThreadService::MAX_FILES.' файлов за раз.',
            'uploads.*.max' => 'Файл больше 20 МБ — отправьте его письмом.',
            'text.max' => 'Слишком длинное сообщение — до 3500 знаков.',
        ]);
        if (trim($this->text) === '' && $this->uploads === []) {
            return;
        }

        $files = array_map(fn ($u) => [
            'bytes' => (string) file_get_contents($u->getRealPath()),
            'name' => $u->getClientOriginalName(),
            'mime' => $u->getMimeType(),
        ], $this->uploads);

        $res = app(BotThreadService::class)->fromManager($this->request, auth()->user(), $this->text, $files);
        if ($res['ok']) {
            // Ответил — значит прочитал (даже если отвечает коллега за менеджера).
            MessengerMessage::markReadForRequest($this->requestId);
            // Наши КП и счета — письмом всегда, иначе заявка их не увидит; остальное — по галочке.
            $mail = BotDocumentMailer::filesToMail($files, $this->alsoEmail);
            $hasEmail = trim((string) $this->request->client_email) !== '';
            $copy = $mail !== [] && $hasEmail
                ? app(BotDocumentMailer::class)->send($this->request, auth()->user(), $this->text, $mail)
                : null;
            $ownUnmailed = ! $hasEmail && array_filter($files, fn ($f) => BotDocumentMailer::isOwnDocument($f['name'])) !== [];
            $this->text = '';
            $this->uploads = [];
            $this->alsoEmail = true;
            $this->flash = $res['message'].($copy !== null && $copy['ok'] ? ' '.$copy['message'] : '');
            if ($copy !== null && ! $copy['ok']) {
                $this->error = $copy['message'];
            } elseif ($ownUnmailed) {
                $this->error = 'У клиента нет e-mail: КП/счёт ушёл только в чат, в заявке он не учтён.';
            }
        } else {
            $this->error = $res['message'];
        }
        unset($this->messages, $this->presence);
        $this->dispatch('messenger-sent');
    }

    /** Среди прикреплённых есть наш КП/счёт — он уйдёт и письмом, галочка касается остальных файлов. */
    #[Computed]
    public function attachedDocs(): array
    {
        $own = 0;
        foreach ($this->uploads as $u) {
            $own += BotDocumentMailer::isOwnDocument((string) $u->getClientOriginalName()) ? 1 : 0;
        }

        return ['own' => $own, 'other' => count($this->uploads) - $own];
    }

    public function render()
    {
        return view('livewire.requests.messenger-dialog');
    }
}
