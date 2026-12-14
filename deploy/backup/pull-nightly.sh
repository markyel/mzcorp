#!/usr/bin/env bash
# Забрать ночные копии (nightly-db.sh) на рабочий компьютер и убрать старые.
# Запускается планировщиком Windows раз в день (Git Bash):
#   bash deploy/backup/pull-nightly.sh >> /c/Users/Boag/mzcorp-backups/pull.log 2>&1
# Берёт последние RECENT дней с сервера, которые здесь ещё не забраны целыми (нет .verified):
# пропущенный день (компьютер выключен, оборвалась связь) докачается при следующем запуске.
set -uo pipefail
cd "$(dirname "$0")/../.."
DEST=${DEST:-/c/Users/Boag/mzcorp-backups}
# Хранение (владелец, 14.12.2026: диск ПК заполнился — 34 копии по ~7,5 ГБ): последние KEEP_DAILY проверенных копий
# + по одной самой свежей на каждую из KEEP_WEEKLY предыдущих недель (недели ежедневных копий не в счёт).
KEEP_DAILY=${KEEP_DAILY:-3}
KEEP_WEEKLY=${KEEP_WEEKLY:-3}
RECENT=${RECENT:-3}
echo "=== $(date '+%F %T')"

# Один запуск за раз: ручной прогон и планировщик не пишут в один файл. Брошенная метка (>12 ч) снимается.
LOCK="${DEST%/}/.lock-pull-nightly"
mkdir -p "$(dirname "$LOCK")"
find "$LOCK" -maxdepth 0 -mmin +720 -exec rmdir {} \; 2>/dev/null
mkdir "$LOCK" 2>/dev/null || { echo "уже идёт другой запуск — пропускаю"; exit 0; }
trap 'rmdir "$LOCK"' EXIT

days=$(ssh -n -o BatchMode=yes -o ConnectTimeout=20 mzcorp "ls -1 /root/backups/nightly 2>/dev/null | sort | tail -$RECENT") || { echo "сервер не отвечает"; exit 1; }
if [ -z "$days" ]; then
    echo "на сервере нет ночных копий"
    exit 1
fi
status=0
for day in $days; do
    [ -f "$DEST/backups/nightly/$day/.verified" ] && continue
    echo "--- $day"
    DEST="$DEST" bash deploy/backup/pull-backup.sh "backups/nightly/$day" | grep -vE '^\[[0-9]+/[0-9]+\]' || status=1
done

prune() {
    local dir="$DEST/backups/nightly" d p wk n=0 w=0
    local -A seen=()
    local keep=" "
    [ -d "$dir" ] || return 0
    # Проверенные копии от свежих к старым: первые KEEP_DAILY — ежедневные, дальше — самая свежая из каждой новой недели
    for d in $(for p in "$dir"/*/; do [ -f "$p.verified" ] && basename "$p"; done | sort -r); do
        wk=$(date -d "$d" +%G-%V 2>/dev/null) || continue
        if [ $n -lt "$KEEP_DAILY" ]; then
            keep+="$d "; seen[$wk]=1; n=$((n + 1))
        elif [ -z "${seen[$wk]:-}" ] && [ $w -lt "$KEEP_WEEKLY" ]; then
            keep+="$d "; seen[$wk]=1; w=$((w + 1))
        fi
    done
    for p in "$dir"/*/; do
        d=$(basename "$p")
        if [ -f "$p.verified" ]; then
            case "$keep" in *" $d "*) continue ;; esac
        elif [ -z "$(find "$p" -maxdepth 0 -mtime +7 2>/dev/null)" ]; then
            continue   # закачка в работе или недавно оборвалась — докачается
        fi
        rm -rf "$p" && echo "удалена: $d"
    done
}
prune
exit $status
