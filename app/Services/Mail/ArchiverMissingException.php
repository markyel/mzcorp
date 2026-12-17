<?php

namespace App\Services\Mail;

/** На сервере нет программы для архива (unrar) — архив не открыт, но и не помечен открытым. */
class ArchiverMissingException extends \RuntimeException {}
