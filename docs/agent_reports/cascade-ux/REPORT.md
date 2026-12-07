# Cascade UX — отчёт

Дата: 2026-12-07, 12:30 МСК. Ветка `feature/cascade-ux` (не закоммичено).  
Статус: **РЕАЛИЗОВАНО НО НЕ ПРИНЯТО**. ADR: `docs/adr/0011-cascade-route-members-default.md`.

## Запрос (Merl)

Каскад неудобен. Сделать 1–4: баг выключенного пира + убрать legacy; «кто → через»
без экрана ACL; правила с содержимым / Edit / вкл-выкл; «все остальные →».
Апдейт текущей версии не должен ничего ломать. Тест — общая лаба (IP не в git), соседние
проекты не трогать.

## Сделано

| # | Что | Файлы |
|---|-----|-------|
| 1 | Маршрут на disabled/missing пир не компилируется (было: 503) | `CascadeRouteCompiler` |
| 1 | Legacy POST `/peers/access/*`, `/peers/routing/*`, `forgetCascadeRoutes` удалены | `CachePeerController`, `public/index.php`, `PolicyUi` |
| 2 | Поле «Who»: IP / CIDR (v4, v6) / логины → авто-ACL `rt<id>_src/_usr` | `CascadeRouteMembers` (новый), контроллер, view |
| 3 | Таблица: #, Who (чипы, +N), Destination, Via, State (on/off/peer disabled), Edit / Off / Delete, note | view, css |
| 4 | «Everyone else → Direct / пир» | `squid_globals.cascade_default`, компилятор, view |
| + | Баг «утечка» (нет `deny all` после Save) → закрывается п.4; импорт сам ставит default из `deny all` | компилятор, `adoptLegacyDefault` |
| + | Direct ниже пира больше не перебивает правило выше | компилятор |
| + | Авто-ACL нельзя править/удалить на `/acl` | `AclController` |

Схема: только `ADD COLUMN` (`Database::ensureSchema`, `schema.sql`).

## Лаба

Хост лабы занят соседними проектами (podman на :80/:443). `install.sh`
на хосте выключил бы `listen 80` у nginx и полез в firewall/SELinux → **хост не трогал**.
Стенд: podman-контейнер `spm-lab` (CentOS Stream 9 + systemd), порты 8443/3128.
Внутри: Squid + 2 тестовых апстрима (`up1` :3129, `up2` :3130), TEST-NET/loopback.
Маршрут проверялся по access.log апстримов (`src` 127.0.0.2/.3/.4).
Убрать стенд: `podman rm -f spm-lab; podman rmi localhost/spm-lab:base; rm -rf /root/spm-lab-build`.

## Проверки (сырые данные)

| Сценарий | Результат |
|----------|-----------|
| baseline `main` 0e10d97 install | ok (`exit=1` только из-за нет `/etc/cron.d` в контейнере) |
| `main`: Save на /peers → клиент вне правил | **`.4 → up1`** (утечка подтверждена) |
| update `--keep-db` на новую версию | `squid.conf` diff: **IDENTICAL**; колонки добавлены; данные на месте; сервисы active |
| Everyone else → Direct | `.4 → HIER_DIRECT`, `.2 → up1`, `.3 → up2` |
| Новое правило `127.0.0.4 2001:db8::15 → up2` | `acl rt3_src src …`; `.4 → up2` |
| Off / On / Edit → up1 | off: `.4 DIRECT`; edit: `.4 → up1` |
| Пир up1 disabled | `.2`, `.4 → DIRECT` (не 503); UI «peer disabled» |
| `dst_example → Direct` ниже `net_a → up1` | `net_a` к example.com → **up1** (было бы Direct) |
| Ошибки ввода | `Not an IP, subnet or login: 10.0.0.300, 1.2.3.4/33`; логин без Auth; пусто; без Via |
| Удалить `rt3_src` на /acl | отказ, ACL на месте |
| Удалить правило | `rt3_*` удалены из БД и conf |
| `--drop-db` (реимпорт) | default `direct` подхвачен; первый Save сохраняет `deny all` |
| `tests/*_cli.php` | 12/13 зелёные; `ad_ldap_servers_cli.php` падает и на `main` |
| `php -l` изменённых | ok |
| UI глазами (снимок страницы) | найден и исправлен: авто-ACL в пикере, перенос `Direct` по буквам |

Инцидент на лабе: мой тест-скрипт по ошибке отправил `POST /acl/delete` для `net_a`.
Apply отклонён parse (fail-closed), live conf не тронут; ACL восстановлен через UI.

## Не сделано / хвосты

См. `docs/agent_reports/deferred/README.md` → «Хвосты от cascade-ux».
Коммит/push — по команде Merl.

## Независимое ревью (субагент, read-only) → исправлено

| # | Находка | Статус |
|---|---------|--------|
| 1 | AD sync брал `rt<id>_usr` за AD-группу `cascade-route` (непустой `group_name`) → ошибка sync каждые 30 мин | **исправлено**: исключение в `AdGroupMemberSync::importedAdAcls`, `AdGroupAcl::importedMap`; на лабе оба пустые |
| 2 | members есть, а авто-ACL пропал → маршрут расширялся на всех | **исправлено**: `skipped=members_missing`, тест 6b |
| 3 | логины без `-i` и без `@REALM` не матчатся под Negotiate | **исправлено**: `proxy_auth -i`, варианты `user` + `user@REALM` (`AdGroupAcl::realm()`); живой Kerberos на лабе не проверен |
| 4 | после апдейта первое Save меняет поведение (Direct ниже пира, disabled пир) | намеренно (это фиксы), описано в ADR 0011 |
| 5 | `adoptLegacyDefault`: `peer:X` добавлял `never_direct all`; пустые legacy-маршруты | **исправлено**: подхват только `direct`; пустые не создаются |
| 6 | обычный ACL мог получить `group_name=cascade-route`; логин `REQUIRED` = любой юзер | **исправлено**: группа сбрасывается; `REQUIRED` отклоняется |

Не делал: вернуть default обратно в «not set» из UI (не нужно).
