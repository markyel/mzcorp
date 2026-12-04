<?php

namespace App\Models;

use App\Enums\MailboxAuthType;
use App\Enums\MailboxType;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * Почтовый ящик (общий или личный менеджера).
 *
 * Foundation §1: подключаем общие (sales@..., info@...) и личные ящики.
 * Креды хранятся в encrypted_credentials как зашифрованный JSON.
 *
 * При auth_type=password:
 *   { "password": "..." }
 * При auth_type=oauth:
 *   { "access_token": "...", "refresh_token": "...",
 *     "expires_at": "ISO-8601", "scope": "...", "token_type": "bearer" }
 */
class Mailbox extends Model
{
    protected $fillable = [
        'name',
        'email',
        'type',
        'owner_user_id',
        'imap_host',
        'imap_port',
        'imap_encryption',
        'imap_username',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'encrypted_credentials',
        'auth_type',
        'is_active',
        'last_synced_at',
        'last_error_at',
        'last_error_message',
    ];

    protected $hidden = [
        'encrypted_credentials',
    ];

    protected function casts(): array
    {
        return [
            'type' => MailboxType::class,
            'auth_type' => MailboxAuthType::class,
            'is_active' => 'bool',
            'last_synced_at' => 'datetime',
            'last_error_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * Ящик маркетинга (services.marketing.mailbox_emails, по умолчанию
     * marketing@myzip.ru): с него рассылаются пресс-релизы, во входящие падают
     * ответы редакций и рекламные предложения. Клиентские заявки из него
     * автоматом НЕ создаются (MarketingMailboxHandler / IncomingMailProcessor).
     */
    public function isMarketingMailbox(): bool
    {
        $emails = array_map(
            fn ($e) => mb_strtolower(trim((string) $e)),
            (array) config('services.marketing.mailbox_emails', []),
        );

        return in_array(mb_strtolower((string) $this->email), $emails, true);
    }

    /**
     * С какого ящика уходят служебные письма (коды бота, уведомления, отчёты): services.mail_outbound.shared_email,
     * а если он выключен (на проде mail@ выключен) — первый по номеру активный общий ящик, кроме маркетинга.
     * 03.12.2026 появился общий marketing@, без порядка база стала отдавать его первым — коды подтверждения бота
     * и ответы на них пошли через ящик пресс-службы.
     */
    public static function systemSender(): ?self
    {
        $sharedEmail = (string) config('services.mail_outbound.shared_email', 'mail@myzip.ru');
        $mailbox = self::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($sharedEmail)])->where('is_active', true)->first();
        if ($mailbox !== null && $mailbox->canSendOutbound()) {
            return $mailbox;
        }

        return self::query()->where('type', MailboxType::Shared->value)->where('is_active', true)->orderBy('id')->get()
            ->first(fn (self $m) => ! $m->isMarketingMailbox() && $m->canSendOutbound());
    }

    /**
     * Ящик снабжения: личный ящик, владелец которого — Снабжение и НЕ
     * request-handler. Вся входящая такого ящика идёт как переписка с
     * поставщиком (гейт в MailRouter/IncomingMailProcessor), клиентские заявки
     * из неё НЕ создаются. См. Role::mailboxSyncRoles / requestHandlerRoles.
     */
    public function isProcurementMailbox(): bool
    {
        if ($this->type !== MailboxType::Personal) {
            return false;
        }
        $owner = $this->relationLoaded('owner') ? $this->owner : $this->owner()->first();
        if ($owner === null) {
            return false;
        }

        return $owner->hasRole(Role::Procurement->value)
            && ! $owner->hasAnyRole(Role::requestHandlerRoles());
    }

    /**
     * Ящики, подходящие для IMAP-синка.
     *
     * Правила:
     *  - is_active = true (общая база);
     *  - общие ящики (type = shared) — синкаем всегда;
     *  - личные (type = personal) — только если у владельца есть managerial
     *    роль (manager / head_of_sales). Личные ящики директора, секретаря,
     *    админа НЕ читаем — даже если авторизованы. При смене роли владельца
     *    на РОПа/менеджера фильтр тут же начнёт пропускать ящик (без правки
     *    is_active или повторной авторизации).
     *
     * Логика на стороне DB: WHERE (type='shared') OR EXISTS(role mapping
     * для owner_user_id в managerial roles). Это позволяет дёргать scope
     * прямо из любого query без подгрузки relations.
     */
    public function scopeSyncable(Builder $query): Builder
    {
        $managerial = Role::mailboxSyncRoles();

        return $query->where('is_active', true)
            ->where(function (Builder $q) use ($managerial) {
                $q->where('type', MailboxType::Shared->value)
                    ->orWhere(function (Builder $q2) use ($managerial) {
                        $q2->where('type', MailboxType::Personal->value)
                            ->whereExists(function ($sub) use ($managerial) {
                                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                                    ->from('model_has_roles as mhr')
                                    ->join('roles as r', 'r.id', '=', 'mhr.role_id')
                                    ->whereColumn('mhr.model_id', 'mailboxes.owner_user_id')
                                    ->where('mhr.model_type', User::class)
                                    ->whereIn('r.name', $managerial);
                            });
                    });
            });
    }

    public function folderStates(): HasMany
    {
        return $this->hasMany(MailboxFolderState::class);
    }

    public function emailMessages(): HasMany
    {
        return $this->hasMany(EmailMessage::class);
    }

    /**
     * Расшифрованный credentials как массив.
     *
     * @return array<string, mixed>
     */
    public function credentials(): array
    {
        if (! $this->encrypted_credentials) {
            return [];
        }

        try {
            $decrypted = Crypt::decryptString($this->encrypted_credentials);
            $parsed = json_decode($decrypted, true);

            return is_array($parsed) ? $parsed : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Перезаписать весь набор кредов целиком. */
    public function writeCredentials(array $creds): void
    {
        $this->encrypted_credentials = Crypt::encryptString(
            json_encode($creds, JSON_UNESCAPED_UNICODE)
        );
    }

    /* ----------------------- App-password ----------------------- */

    public function setPassword(string $password): void
    {
        $this->writeCredentials(['password' => $password]);
    }

    public function password(): ?string
    {
        return $this->credentials()['password'] ?? null;
    }

    /* ----------------------- OAuth tokens ----------------------- */

    public function setOAuthTokens(
        string $accessToken,
        ?string $refreshToken,
        ?Carbon $expiresAt,
        ?string $scope = null,
        string $tokenType = 'bearer',
    ): void {
        $creds = [
            'access_token' => $accessToken,
            'token_type' => $tokenType,
        ];
        if ($refreshToken !== null) {
            $creds['refresh_token'] = $refreshToken;
        }
        if ($expiresAt !== null) {
            $creds['expires_at'] = $expiresAt->toIso8601String();
        }
        if ($scope !== null) {
            $creds['scope'] = $scope;
        }

        $this->writeCredentials($creds);
    }

    public function accessToken(): ?string
    {
        return $this->credentials()['access_token'] ?? null;
    }

    public function refreshToken(): ?string
    {
        return $this->credentials()['refresh_token'] ?? null;
    }

    public function oauthExpiresAt(): ?Carbon
    {
        $iso = $this->credentials()['expires_at'] ?? null;

        return $iso ? Carbon::parse($iso) : null;
    }

    /**
     * Считаем токен «протухшим» с запасом 5 минут до фактического истечения,
     * чтобы успеть рефрешнуться.
     */
    public function isOAuthTokenExpired(): bool
    {
        $exp = $this->oauthExpiresAt();
        if ($exp === null) {
            return true; // нет даты — считаем устаревшим, чтобы рефрешнуть
        }

        return $exp->subMinutes(5)->isPast();
    }

    public function isOAuth(): bool
    {
        return $this->auth_type === MailboxAuthType::OAuth;
    }

    /**
     * Может ли ящик отправлять исходящие письма (Phase 1.9).
     *
     * is_active + либо app-password, либо OAuth с действующим refresh_token
     * (access можно обновить через YandexOAuthService::ensureFreshToken).
     */
    public function canSendOutbound(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isOAuth()) {
            return $this->refreshToken() !== null || ! $this->isOAuthTokenExpired();
        }

        return $this->password() !== null;
    }
}
