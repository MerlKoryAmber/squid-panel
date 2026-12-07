# Отложенное (backlog)

Обновлено: 2026-09-28, 23:10 МСК.  
Не делать без явной команды Merl.  
Актуальный handoff: `docs/agent_reports/handoff/2026-09-08.md` (до обновления — см. ниже).

## Принято (снято с ожидания приёмки)

Merl 2026-09-28: **ПРИНЯТО** ADR **0002, 0006, 0007, 0008, 0009, 0010** (0005 уже было).  
0001 — заменено 0006/0010. Реестр: `docs/adr/README.md`.

## Ещё не начато

- Instructions / DevTools-сниппет (дешёвая шпаргалка).
- ~~Каскад Edit~~ — сделано в `feature/cascade-ux` (ADR 0011), ждёт приёмки.
- TZ МСК в Access Logs UI (логи epoch → PHP `date()` сейчас часто UTC).
- Шифрование LDAP `bind_password` в SQLite.

## Хвосты от cascade-ux (2026-12-07)

- `install.sh` падает в конце, если нет `/etc/cron.d` (хост без cronie): `/etc/cron.d/spm-negotiate: No such file or directory`.
- `tests/ad_ldap_servers_cli.php`: `FAIL reject space hostname` — падает и на чистом `main` (не cascade).
- Удаление обычного ACL на `/acl` не проверяет ссылки (cascade/http_access) — apply отклоняется parse'ом (fail-closed), но в `spm.db` ACL уже удалён.
- Каскад дальше (не начато): резервный пир, статус пиров (up/down), поиск «IP/логин → какой пир», импорт CSV.
- Логины в members — `proxy_auth` без `-i` (регистр как в access.log).
