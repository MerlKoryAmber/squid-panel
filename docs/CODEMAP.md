# CODEMAP — карта репозитория SPM

Обновлено: 2026-12-07, 12:26 МСК.  
Назначение: ориентир для агента **до** широкого grep. Не замена коду и ADR.

**Правило:** перед каждым `git push` — сверить и при необходимости обновить этот файл (новые маршруты, сервисы, spmd-команды, ADR).

Читать после handoff / вместе с `CLAUDE.md`. Решения — в `docs/adr/`.
**Handoff tip:** `docs/agent_reports/handoff/2026-09-28.md` (потом `2026-09-09.md`, `2026-09-08.md`).

---

## Стек и лаба

| Что | Где |
|-----|-----|
| Панель | PHP под `/opt/spm`, nginx (**PANEL_PORT**, default **8443**), PHP-FPM `squidmgr` |
| БД | SQLite `spm.db` (`DB_PATH`, schema `database/schema.sql` + `Database::ensureSchema`) |
| Агент | `agent/spmd.py`, socket `/run/spmd.sock`, лог `/var/log/spmd.log` |
| Live Squid | `/etc/squid/squid.conf` — только parse→backup→write→reconfigure (ADR 0005) |
| Staging | `/opt/spm/storage/tmp/` |
| ACL files | `/opt/spm/storage/acl` → `/etc/squid/acl.d` |
| Лаба | SSH-алиас `lab` → `/opt/spm`, UI `:8443` (IP не в git) |

Выкладка:
- **Тест/прод:** `spm` (меню) или `spm update` / `spm-update --keep-db` / `sudo bash /opt/update.sh --keep-db`. Без `--keep-db` / `spm update-drop` — сносит `spm.db`.
- **Лаба:** tar/scp в `/opt/spm` ок для быстрой проверки → человек смотрит → commit → push отдельно.
- `systemctl restart squid` — только по явной команде. После `spmd.py`: `systemctl restart spmd`.
- **CLI меню:** `/usr/bin/spm` ← `spm.sh`. Пункты: update, uninstall, password, status, restart spmd/web, backup, URL, **port**, **repair-deps** (EPEL GPG + Chromium). Squid restart — не в меню. Update сохраняет `PANEL_PORT`; chromium/epel не трогает если уже ок. `repair-deps` / install (CentOS, Fedora dl часто закрыт): `dnf --nogpgcheck epel-release`, ключ из RPM в `/var/cache/dnf` (`rpm2cpio`); опционально `SPM_EPEL_GPG_URL` — свой зеркальный URL ключа. Без curl на fedoraproject.org.
---

## Дерево (важное)

```
public/index.php          # маршруты + autoload Controllers/Services
app/Controllers/          # HTTP
app/Services/             # бизнес-логика / Squid / spmd glue
app/Core/                 # Database, Auth, View, Router, Audit
agent/spmd.py             # whitelist привилегированных команд
views/                    # PHP templates (layout.php = меню)
docs/adr/                 # архитектурные решения
docs/design/              # UX-спецификация панели (UI_UX.md)
docs/patterns/            # переносимые идеи (не ADR): cli-menu-linux.md
docs/agent_reports/       # handoff, deferred, отчёты
docs/CODEMAP.md           # этот файл
CLAUDE.md                 # метод работы (выше дефолта Cursor)
install.sh / update.sh / spm.sh   # установка / переустановка / CLI-меню
tests/*_cli.php           # точечные CLI-тесты (синтетика; без live conf/IP)
tests/fixtures/           # только EXAMPLE/TEST-NET; live squid.conf запрещён
```

Паттерн CLI-меню для других репо: `docs/patterns/cli-menu-linux.md` (скопировать файл целиком).  
UX панели (общая раскладка/скролл/viewport, не продукт-спека): `docs/design/UI_UX.md`.

---

## Политика → live conf (ADR 0005, ПРИНЯТО)

```
Save (ACL / HTTP Access / Cascade / Listen / cache toggle / …)
  → SquidLiveApply::remember()
    → SquidPolicyApply::stageFromDatabase()
         SquidConfigBuilder::generate()
         PanelNet::writeTmp('squid.conf.parse')
    → PrivilegedExecutor::squid_policy_apply
         spmd: parse staging → backup *.spm-policy-* → live → reconfigure
```

Порядок в conf: **extra** → auth_param → external_acl_type → acl → peers → http_access → listen/coredump.

- `extra_conf` — unmanaged (`cache*`, ssl_bump, …) + при флаге managed cache-off (ADR 0008).
- Большие списки сайтов — файл `acl.d`, не тысячи строк в SQLite/conf.
- Каскад: пиры по `name=`. Источник правды — `cascade_routes` → `CascadeRouteCompiler::applyFromDb()` → `cache_peer_access_rules` + `routing_rules` (ADR 0011).
  - Маршрут: `from_acls` (И) **или** `members` (IP/CIDR/логины → авто-ACL `rt<id>_src` / `rt<id>_usr`, `acls.group_name='cascade-route'`, сервис `CascadeRouteMembers`) + `to_acls`; `enabled`, `note`. Edit/вкл-выкл есть.
  - `squid_globals.cascade_default`: `''` legacy / `direct` (`deny all` на пирах) / `peer:<id>`.
  - Маршрут на disabled/missing пир не компилируется. Direct ниже пира → `always_direct deny` строк выше (кроме `proxy_auth`).
  - Legacy `/peers/access/*`, `/peers/routing/*` (POST) удалены.
- **never_direct emit:** builder ставит правила **без** `proxy_auth` выше `proxy_auth` (и `always_direct` между ними). Иначе Squid `ACCESS_AUTH_REQUIRED` и src-ACL ниже не работают → `HIER_DIRECT`.
- **XFF per peer:** `cache_peers.forward_client_ip` → `request_header_access X-Forwarded-For deny all` + `request_header_add X-Forwarded-For "%>a" <ACLs>` из **allow** `cache_peer_access` этого пира (`src` / `proxy_auth`). Не `peername` (на проде не матчится в `request_header_*`).

Ключевые файлы: `SquidConfigBuilder`, `SquidPolicyApply`, `SquidLiveApply`, `SquidConfigParser` (импорт).

---

## Меню → контроллер (кратко)

| UI | Путь | Контроллер |
|----|------|------------|
| Dashboard | `/dashboard` | DashboardController |
| ACLs | `/acl` | AclController (список: operator read-only UI; create/edit/delete — admin) |
| AD groups | `/acl/ad-groups` | AdGroupController |
| HTTP Access | `/http_access` | HttpAccessController (operator: без Add/Edit/Delete/reorder) |
| Cascade | `/peers` | CachePeerController (routes: store/update/toggle/delete/reorder, `/peers/default`) |
| Policy map | `/policy-map` | PolicyMapController (read-only ACL/access/cascade) |
| Auth | `/auth/*` | AuthConfigController |
| Users / Logs / Stats / Audit | … | User / Log / Stats / Audit |
| Live config | `/live-config` | SquidConfController (read-only) |
| Domain discover | `/discover` | DiscoverController (ADR 0009, не Squid; **admin + operator** Run) |
| Settings | `/settings` | SettingsController (admin) |
| Instructions | `/instructions` | InstructionsController |

Сайдбар: `views/layout.php`. Роуты: `public/index.php`.

---

## Settings (карточки)

- Listen (`/settings/squid`) — http_port, hostname, coredump, request_header_access → Apply.
- Policy Apply (`/settings/apply-policy`) — тот же пайплайн без правок Listen.
- **Object cache** (`/settings/cache`) — `disable_cache` (ADR 0008).
- nginx allowlist (`/settings/allow`) — spmd `nginx_allow_apply`.
- Panel TLS (`/settings/tls`) — spmd `panel_tls_install` (ADR 0007).
- **Timezone** (`settings.timezone`, General Save) — `Europe/Moscow` | `UTC`; `PanelTimezone::apply()` на каждый request. Только UI `date()`, не Squid/OS.
- Theme / language / password.

---

## AD / LDAP / TLS (ADR 0006–0007, 0010)

| Тема | Сервисы / UI |
|------|----------------|
| Groups = sync members → DB → file | `AdGroupMemberSync`, `AdGroupAcl`, `/acl/ad-groups` |
| Squid ACL | `proxy_auth -i` + `/etc/squid/acl.d/ad_*.txt` — **нет** `-p` / `ext_kerberos_ldap_group_acl` в conf |
| Migrate legacy kg_* | `AdGroupAcl::migrateLegacyExternalToProxyAuth` — в `SquidPolicyApply` **и** `install/format_live.php` (иначе keep-db parse fail) |
| List groups | spmd `ad_ldap_groups` |
| List members | spmd `ad_ldap_group_members` |
| Timer | `spm-ad-group-sync.timer` → `install/ad_group_sync.php` |
| Root CA | `/acl/ad-groups/ca` → `ca_trust_install` |
| Panel TLS | Settings → `PanelTls` + `panel_tls_install` |
| Kerberos SSO | `/auth/kerberos` + keytab_install (не для groups) |

---

## Domain discover (ADR 0009)

- **Не** Squid / access.log / conf.
- Staging `discover-job.json` → spmd `domain_discover` → headless Chromium NetLog → **second-level domains only**.
- NetLog: только request URL из events (не constants); флаги без background networking; `CHROME_NOISE_SLD` режет google/googleapis/… кроме seed URL.
- Галка Hide ads/analytics: короткий curated denylist → `app/Data/discover_ad_denylist.txt` (ручное пополнение).
- SSRF: http(s), public IP only; lock `/run/spmd/discover.lock`.
- Нужен Chromium/Chrome: `install.sh` вызывает `dnf` **только если нет** `rpm -q chromium*` и бинарника; иначе skip (без скачивания deps на update).
- Discover: autoplay off / media features cut — hostname из NetLog, не выкачка видео.
- Тест NetLog: `tests/domain_discover_netlog_cli.py`.
- RBAC: Run доступен **admin и operator** (`requireAuth`); не Settings/политика Squid.

---

## spmd whitelist (ориентир)

Сверять с `ALLOWED_COMMANDS` в `agent/spmd.py` и `PrivilegedExecutor.php` (должны совпадать по смыслу):

| command | Суть |
|---------|------|
| squid_* | status/start/stop/restart/reconfigure/syntax/version |
| acl_file_install | storage/acl → acl.d |
| keytab_install | staging → `/etc/squid/*.keytab` |
| ca_trust_install | LDAP CA → trust + squid copy |
| panel_tls_install | nginx cert/key |
| ad_ldap_groups | ldapsearch simple (names) |
| ad_ldap_group_members | ldapsearch nested members |
| squid_listen_apply / squid_policy_apply | live conf |
| nginx_allow_apply | allowlist include |
| domain_discover | headless hosts |
| kinit_test / wbinfo_* / net_ads_info | диагностика |

PHP live conf **не** пишет. Fail-closed: нет в whitelist → отказ.

---

## Документы процесса

| Файл | Зачем |
|------|--------|
| `CLAUDE.md` | метод, запреты, caveman |
| `docs/agent_reports/handoff/*.md` | актуальный контекст сессии |
| `docs/agent_reports/deferred/README.md` | backlog |
| `docs/adr/README.md` | реестр решений |
| `docs/CODEMAP.md` | эта карта |

ADR статусы (сверять README): **0002, 0005–0010 ПРИНЯТО** (0006–0010 и 0002 — Merl 2026-09-28); 0001 → 0006/0010; 0003 ОТМЕНЕНО; 0004 → 0005.

---

## Куда класть новое

| Задача | Куда |
|--------|------|
| Новый экран | Controller + `views/` + route + пункт в `layout.php` |
| Привилегия root | `spmd.py` + `PrivilegedExecutor` (+ staging в `storage/tmp`) |
| Директива Squid из БД | Builder fragment + колонка/`extra` + Apply 0005; при необходимости ADR |
| Решение «как делаем» | `docs/adr/NNNN-….md` + строка в `docs/adr/README.md` |
| Отложить | `docs/agent_reports/deferred/README.md` |

После крупного изменения: CODEMAP + handoff/ADR по факту → затем commit → **обновить CODEMAP ещё раз если забыли** → push.
