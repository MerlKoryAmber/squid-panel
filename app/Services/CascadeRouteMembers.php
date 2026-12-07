<?php
/**
 * Cascade route "who": IPs / CIDRs / logins typed on the Cascade page.
 * Stored raw in cascade_routes.members; compiled into managed ACLs
 * rt<id>_src (src) and rt<id>_usr (proxy_auth), group_name = GROUP.
 */
class CascadeRouteMembers {
    const GROUP = 'cascade-route';

    /**
     * @return array{src:list<string>,usr:list<string>,bad:list<string>}
     */
    public static function parse($raw) {
        $src = [];
        $usr = [];
        $bad = [];
        foreach (preg_split('/[\s,;]+/', trim((string)$raw)) as $tok) {
            $tok = trim($tok);
            if ($tok === '') {
                continue;
            }
            $ip = self::normalizeIp($tok);
            if ($ip !== null) {
                $src[$ip] = $ip;
                continue;
            }
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._@\\\\$-]{0,127}$/', $tok) && !preg_match('/^[0-9.:\/]+$/', $tok)
                && strcasecmp($tok, 'REQUIRED') !== 0) {
                if (!isset($usr[strtolower($tok)])) {
                    $usr[strtolower($tok)] = $tok;
                }
                continue;
            }
            $bad[] = $tok;
        }
        return ['src' => array_values($src), 'usr' => array_values($usr), 'bad' => $bad];
    }

    /** IPv4/IPv6 address or CIDR, else null. */
    public static function normalizeIp($tok) {
        $addr = $tok;
        $prefix = null;
        if (strpos($tok, '/') !== false) {
            list($addr, $prefix) = explode('/', $tok, 2);
            if ($prefix === '' || !ctype_digit($prefix)) {
                return null;
            }
            $prefix = (int)$prefix;
        }
        if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            if ($prefix !== null && $prefix > 32) {
                return null;
            }
        } elseif (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if ($prefix !== null && $prefix > 128) {
                return null;
            }
            $addr = strtolower($addr);
        } else {
            return null;
        }
        return $prefix === null ? $addr : $addr . '/' . $prefix;
    }

    /** Canonical text for cascade_routes.members (one entry per line). */
    public static function canonical(array $parsed) {
        return implode("\n", array_merge($parsed['src'], $parsed['usr']));
    }

    public static function srcAclName($routeId) {
        return 'rt' . (int)$routeId . '_src';
    }

    public static function usrAclName($routeId) {
        return 'rt' . (int)$routeId . '_usr';
    }

    public static function isManaged(array $acl) {
        return (string)($acl['group_name'] ?? '') === self::GROUP;
    }

    /**
     * Create / update / drop rt<id>_src and rt<id>_usr for one route.
     * @return array{src:?string,usr:?string} ACL names now present
     */
    public static function sync($routeId, $membersText) {
        $parsed = self::parse($membersText);
        $out = ['src' => null, 'usr' => null];
        foreach (['src' => 'src', 'usr' => 'proxy_auth'] as $key => $type) {
            $name = $key === 'src' ? self::srcAclName($routeId) : self::usrAclName($routeId);
            $values = $key === 'usr' ? self::loginValues($parsed['usr']) : $parsed[$key];
            $row = Database::fetch("SELECT id, group_name FROM acls WHERE name = ?", [$name]);
            if ($row && !self::isManaged($row)) {
                throw new RuntimeException("ACL {$name} exists and is not managed by Cascade; rename it first");
            }
            if ($values === []) {
                if ($row) {
                    Database::query("DELETE FROM acls WHERE id = ?", [(int)$row['id']]);
                }
                continue;
            }
            $desc = 'Cascade route #' . (int)$routeId . ' (auto)';
            if ($row) {
                Database::query(
                    "UPDATE acls SET type = ?, entries = ?, storage = 'inline', description = ?, updated_at = datetime('now') WHERE id = ?",
                    [$type, json_encode($values), $desc, (int)$row['id']]
                );
            } else {
                Database::query(
                    "INSERT INTO acls (name, type, entries, storage, description, group_name, created_at) VALUES (?, ?, ?, 'inline', ?, ?, datetime('now'))",
                    [$name, $type, json_encode($values), $desc, self::GROUP]
                );
            }
            $out[$key] = $name;
        }
        return $out;
    }

    /** Bare login → login + login@REALM (Negotiate/Kerberos sends user@REALM); DOMAIN\user / user@x kept. */
    public static function loginValues(array $logins) {
        $realm = '';
        if (class_exists('AdGroupAcl')) {
            try {
                $realm = (string)AdGroupAcl::realm();
            } catch (Throwable $e) {
                $realm = '';
            }
        }
        $out = [];
        foreach ($logins as $l) {
            if (strpos($l, '@') === false && strpos($l, '\\') === false && class_exists('AdGroupMemberSync')) {
                $variants = AdGroupMemberSync::loginVariants($l, $realm);
                foreach ($variants as $v) {
                    $out[strtolower($v)] = $v;
                }
                if ($variants !== []) {
                    continue;
                }
            }
            $out[strtolower($l)] = $l;
        }
        return array_values($out);
    }

    public static function drop($routeId) {
        Database::query(
            "DELETE FROM acls WHERE group_name = ? AND name IN (?, ?)",
            [self::GROUP, self::srcAclName($routeId), self::usrAclName($routeId)]
        );
    }

    /** Proxy auth configured at all (proxy_auth ACL needs an auth_param scheme or squid -k parse fails). */
    public static function authConfigured() {
        $row = Database::fetch("SELECT COUNT(*) AS c FROM auth_config");
        return (int)($row['c'] ?? 0) > 0;
    }
}
