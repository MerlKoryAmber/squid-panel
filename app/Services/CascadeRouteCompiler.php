<?php
/**
 * cascade_routes (UI, first match wins) → cache_peer_access_rules + routing_rules.
 *
 * Route "who" = from_acls (all together, AND)  OR  rt<id>_src  OR  rt<id>_usr.
 * Each alternative becomes one Squid line: who-token + to_acls.
 *
 * Default (squid_globals.cascade_default):
 *   ''          legacy: nothing appended (unmatched traffic = Squid defaults)
 *   'direct'    every active peer ends with "deny all"
 *   'peer:<id>' that peer ends with "allow all", others "deny all", never_direct allow all
 */
class CascadeRouteCompiler {
    /**
     * @param list<array> $routes  from,to,channel,peer_id[,enabled,src_acl,usr_acl,id]
     * @param list<array> $peers   id,hostname,status
     * @param string      $default '', 'direct', 'peer:<id>'
     * @param array<string,bool> $authAcls names of proxy_auth ACLs (no always_direct deny for them:
     *        AUTH_REQUIRED would stop the always_direct list, see SquidConfigBuilder::orderedRoutingRules)
     * @return array{access:list<array>,routing:list<array>,skipped:array<int,string>}
     */
    public static function plan(array $routes, array $peers, $default = '', array $authAcls = []) {
        $access = [];
        $routing = [];
        $skipped = [];
        $activePeers = [];
        $peerById = [];
        foreach ($peers as $p) {
            $peerById[(int)$p['id']] = $p;
            if (($p['status'] ?? 'active') === 'active') {
                $activePeers[] = $p;
            }
        }
        $seq = 0;
        // Peer-route lines seen so far; a later Direct route must not override them
        // (Squid checks always_direct before never_direct → emit always_direct deny first).
        $pendingPeerLines = [];
        foreach ($routes as $idx => $route) {
            $key = isset($route['id']) ? (int)$route['id'] : $idx;
            if (array_key_exists('enabled', $route) && !(int)$route['enabled']) {
                $skipped[$key] = 'disabled';
                continue;
            }
            if ((!empty($route['src_expected']) && empty($route['src_acl']))
                || (!empty($route['usr_expected']) && empty($route['usr_acl']))) {
                // Members typed but their ACL is gone: compiling the rest would widen it to everyone.
                $skipped[$key] = 'members_missing';
                continue;
            }
            $lines = self::routeLines($route);
            if ($lines === []) {
                $skipped[$key] = 'empty';
                continue;
            }
            $channel = ($route['channel'] ?? '') === 'direct' ? 'direct' : 'peer';
            if ($channel === 'direct') {
                foreach ($pendingPeerLines as $entries) {
                    $routing[] = self::routingRow('always_direct', 'deny', $entries, ++$seq);
                }
                $pendingPeerLines = [];
                foreach ($lines as $tokens) {
                    $routing[] = self::routingRow('always_direct', 'allow', implode(' ', $tokens), ++$seq);
                }
                continue;
            }
            $target = $peerById[(int)($route['peer_id'] ?? 0)] ?? null;
            if (!$target) {
                $skipped[$key] = 'missing_peer';
                continue;
            }
            if (($target['status'] ?? 'active') !== 'active') {
                // Disabled peer has no cache_peer line: never_direct here would 503 these clients.
                $skipped[$key] = 'peer_disabled';
                continue;
            }
            foreach ($lines as $tokens) {
                $entries = implode(' ', $tokens);
                $seq++;
                $access[] = self::accessRow($target, $tokens[0], $entries, 'allow', $seq);
                foreach ($activePeers as $other) {
                    if ((int)$other['id'] === (int)$target['id']) {
                        continue;
                    }
                    $access[] = self::accessRow($other, $tokens[0], $entries, 'deny', $seq);
                }
                $routing[] = self::routingRow('never_direct', 'allow', $entries, $seq);
                $usesAuth = false;
                foreach ($tokens as $t) {
                    if (isset($authAcls[$t])) {
                        $usesAuth = true;
                        break;
                    }
                }
                if (!$usesAuth) {
                    $pendingPeerLines[] = $entries;
                }
            }
        }

        $default = self::effectiveDefault($default, $peerById);
        if ($default !== '') {
            $seq++;
            $defaultPeerId = strpos($default, 'peer:') === 0 ? (int)substr($default, 5) : 0;
            foreach ($activePeers as $p) {
                $isDefault = (int)$p['id'] === $defaultPeerId;
                $access[] = self::accessRow($p, 'all', 'all', $isDefault ? 'allow' : 'deny', $seq);
            }
            if ($defaultPeerId > 0) {
                $routing[] = self::routingRow('never_direct', 'allow', 'all', $seq);
            }
        }
        return ['access' => $access, 'routing' => $routing, 'skipped' => $skipped];
    }

    /** '' | 'direct' | 'peer:<id>'; a missing/disabled default peer falls back to 'direct'. */
    public static function effectiveDefault($default, array $peerById) {
        $default = trim((string)$default);
        if ($default === 'direct') {
            return 'direct';
        }
        if (preg_match('/^peer:(\d+)$/', $default, $m)) {
            $p = $peerById[(int)$m[1]] ?? null;
            if ($p && ($p['status'] ?? 'active') === 'active') {
                return 'peer:' . (int)$m[1];
            }
            return 'direct';
        }
        return '';
    }

    /** @return list<list<string>> token sets, one Squid line each */
    public static function routeLines(array $route) {
        $from = self::tokens($route['from'] ?? [], []);
        $to = self::tokens([], $route['to'] ?? []);
        $who = [];
        if ($from !== []) {
            $who[] = $from;
        }
        foreach (['src_acl', 'usr_acl'] as $k) {
            $name = trim((string)($route[$k] ?? ''));
            if ($name !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
                $who[] = [$name];
            }
        }
        if ($who === []) {
            return $to === [] ? [] : [$to];
        }
        $out = [];
        foreach ($who as $set) {
            $out[] = self::tokens($set, $to);
        }
        return $out;
    }

    public static function tokens(array $from, array $to) {
        $out = [];
        foreach (array_merge($from, $to) as $name) {
            $name = trim((string)$name);
            if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
                continue;
            }
            $out[$name] = $name;
        }
        return array_values($out);
    }

    private static function accessRow(array $peer, $aclName, $entries, $action, $seq) {
        return [
            'peer_id' => (int)$peer['id'],
            'hostname' => $peer['hostname'],
            'acl_name' => $aclName,
            'acl_entries' => $entries,
            'action' => $action,
            'sort_order' => $seq,
        ];
    }

    private static function routingRow($directive, $action, $entries, $seq) {
        return [
            'directive' => $directive,
            'action' => $action,
            'acl_name' => $entries,
            'sort_order' => $seq,
        ];
    }

    /** Routes from DB in compiler shape (managed ACL names resolved). */
    public static function routesFromDb() {
        $managed = [];
        foreach (Database::fetchAll("SELECT name FROM acls WHERE group_name = ?", [CascadeRouteMembers::GROUP]) as $a) {
            $managed[$a['name']] = true;
        }
        $routes = [];
        foreach (Database::fetchAll("SELECT * FROM cascade_routes ORDER BY sort_order, id") as $row) {
            $id = (int)$row['id'];
            $from = json_decode($row['from_acls'] ?? '[]', true);
            $to = json_decode($row['to_acls'] ?? '[]', true);
            $src = CascadeRouteMembers::srcAclName($id);
            $usr = CascadeRouteMembers::usrAclName($id);
            $members = CascadeRouteMembers::parse($row['members'] ?? '');
            $routes[] = [
                'id' => $id,
                'from' => is_array($from) ? $from : [],
                'to' => is_array($to) ? $to : [],
                'channel' => $row['channel'],
                'peer_id' => $row['peer_id'],
                'enabled' => (int)($row['enabled'] ?? 1),
                'src_acl' => isset($managed[$src]) ? $src : null,
                'usr_acl' => isset($managed[$usr]) ? $usr : null,
                'src_expected' => $members['src'] !== [],
                'usr_expected' => $members['usr'] !== [],
            ];
        }
        return $routes;
    }

    public static function defaultFromDb() {
        $g = Database::fetch("SELECT cascade_default FROM squid_globals ORDER BY id LIMIT 1");
        return (string)($g['cascade_default'] ?? '');
    }

    public static function applyFromDb() {
        $peers = Database::fetchAll("SELECT id, hostname, status FROM cache_peers ORDER BY id");
        $authAcls = [];
        foreach (Database::fetchAll("SELECT name FROM acls WHERE type IN ('proxy_auth', 'proxy_auth_regex')") as $a) {
            $authAcls[$a['name']] = true;
        }
        $plan = self::plan(self::routesFromDb(), $peers, self::defaultFromDb(), $authAcls);
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            Database::query("DELETE FROM cache_peer_access_rules");
            Database::query("DELETE FROM routing_rules");
            foreach ($plan['access'] as $a) {
                Database::query(
                    "INSERT INTO cache_peer_access_rules (peer_id, hostname, acl_name, acl_entries, action, negated, sort_order, created_at)
                     VALUES (?, ?, ?, ?, ?, 0, ?, datetime('now'))",
                    [$a['peer_id'], $a['hostname'], $a['acl_name'], $a['acl_entries'], $a['action'], $a['sort_order']]
                );
            }
            foreach ($plan['routing'] as $r) {
                Database::query(
                    "INSERT INTO routing_rules (directive, action, acl_name, negated, sort_order, created_at)
                     VALUES (?, ?, ?, 0, ?, datetime('now'))",
                    [$r['directive'], $r['action'], $r['acl_name'], $r['sort_order']]
                );
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $plan;
    }
}
