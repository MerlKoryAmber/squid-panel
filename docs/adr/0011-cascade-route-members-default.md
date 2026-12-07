# ADR 0011 — Cascade: «кто → через» без экрана ACL, маршрут по умолчанию

Дата: 2026-12-07, 12:26 МСК.  
Статус: **РЕАЛИЗОВАНО НО НЕ ПРИНЯТО** (ветка `feature/cascade-ux`).

## Проблема

Основная задача панели — отправить пользователя / IP / сеть на апстрим.
Было: сначала ACL на `/acl`, потом правило на `/peers` из имён ACL; правило
не редактируется; маршрута «все остальные» нет. Найдено на лабе (текущий `main`):

1. **Утечка.** После любого Save на `/peers` компилятор не ставит `deny all`
   в конце `cache_peer_access`. Squid: нет совпадения → действие, обратное
   последней строке (`deny <чужие>` → **allow**). Клиент вне правил уходит в
   первый пир вместо Direct. Воспроизведено: `src 127.0.0.4` → `up1`.
2. **Выключенный пир** → `never_direct allow` остаётся, `cache_peer` нет → 503.
3. **Direct ниже пира** перебивал правило выше: Squid проверяет
   `always_direct` до `never_direct` → «first match wins» в UI неправда.

## Решение

- `cascade_routes`: `+enabled`, `+members` (IP/CIDR v4/v6, логины), `+note`.
  Members → управляемые ACL `rt<id>_src` (`src`) и `rt<id>_usr` (`proxy_auth`),
  `acls.group_name = 'cascade-route'`; правятся только с `/peers`.
- «Кто» = ACL-набор (как раньше, И) **ИЛИ** IP **ИЛИ** логины; каждое — отдельная
  строка Squid с тем же «куда».
- `squid_globals.cascade_default`: `''` (legacy: ничего не дописываем),
  `direct` (у всех пиров последней `deny all`), `peer:<id>` (`allow all` у него,
  `deny all` у прочих, `never_direct allow all`). Пир выключен → как `direct`.
- Маршрут на выключенный / отсутствующий пир не компилируется (UI: бейдж).
- Direct-маршрут: перед `always_direct allow` — `always_direct deny` строк
  пир-маршрутов выше. Для строк с `proxy_auth` deny **не** ставим
  (AUTH_REQUIRED остановит список, см. builder) — там поведение как раньше.
- Импорт (`ensureCascadeRoutesFromLegacy`): если у всех пиров последняя строка
  `deny all` → default = `direct`. Иное не подхватываем (оставляем `''`).
- Логины: `proxy_auth -i`, значения `user` + `user@REALM`. Авто-ACL исключены из AD sync.
- Members есть, авто-ACL нет → маршрут пропускается (не расширять на всех).
- Legacy POST `/peers/access/*`, `/peers/routing/*`, `PolicyUi::forgetCascadeRoutes`
  удалены (вторая реализация, затиралась компилятором).

## Совместимость (update `--keep-db`)

Схема — только `ADD COLUMN`. `install.sh --keep-db` не перекомпилирует правила →
live `squid.conf` байт в байт тот же (проверено на лабе). Существующие маршруты
без members/default компилируются в тот же текст (тест
`tests/cascade_route_compiler_cli.php`, кейс 1). Default `''` = старое поведение,
UI показывает «not set» и просит выбрать.

## Отвергнуто

- Хранить members только в `cascade_routes` и эмитить ACL из компилятора —
  тогда Policy map / XFF / auth-ordering не знают типов.
- Резервный пир внутри маршрута — Squid выбирает первый живой parent по
  порядку `cache_peer`, пара «основной/резерв» per-route не выражается. Отдельно.
- Автоматически ставить default `direct` при апдейте — меняет поведение без
  решения человека.
