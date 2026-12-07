<?php
class CachePeerController {
    public function index($params = []) {
        Auth::requireAuth();
        $peers = Database::fetchAll(
            "SELECT p.*, (SELECT COUNT(*) FROM cache_peer_access_rules r WHERE r.peer_id = p.id) AS rule_count
             FROM cache_peers p ORDER BY id"
        );
        foreach ($peers as &$row) {
            $row['options'] = self::composeOptionsString($row);
        }
        unset($row);

        self::ensureCascadeRoutesFromLegacy();

        $catalog = PolicyAclKind::catalogByName();
        $ruleRows = self::ruleRows($peers, $catalog);
        $default = CascadeRouteCompiler::defaultFromDb();
        $peerByIdAll = [];
        foreach ($peers as $p) {
            $peerByIdAll[(int)$p['id']] = $p;
        }
        $effectiveDefault = CascadeRouteCompiler::effectiveDefault($default, $peerByIdAll);

        $editRoute = null;
        $editRouteId = (int)($_GET['route_id'] ?? 0);
        if ($editRouteId > 0) {
            foreach ($ruleRows as $r) {
                if ($r['id'] === $editRouteId) {
                    $editRoute = $r;
                    break;
                }
            }
        }

        $newPeer = isset($_GET['new_peer']);
        $editPeerId = (int)($_GET['peer_id'] ?? 0);
        $editPeer = null;
        if ($newPeer) {
            $editPeer = [
                'id' => 0,
                'name' => '',
                'hostname' => '',
                'peer_type' => 'parent',
                'http_port' => 3128,
                'icp_port' => 0,
                'options' => '',
                'status' => 'active',
                'forward_client_ip' => 0,
            ];
        } elseif ($editPeerId > 0) {
            $editPeer = Database::fetch("SELECT * FROM cache_peers WHERE id = ?", [$editPeerId]);
            if ($editPeer) {
                $editPeer['options'] = self::composeOptionsString($editPeer);
            }
        }

        $managedNames = [];
        foreach (Database::fetchAll("SELECT name FROM acls WHERE group_name = ?", [CascadeRouteMembers::GROUP]) as $m) {
            $managedNames[$m['name']] = true;
        }
        $pickLists = [];
        foreach (PolicyAclKind::listsForCascade($catalog) as $meta) {
            if (!isset($managedNames[(string)($meta['name'] ?? '')])) {
                $pickLists[] = $meta;
            }
        }
        echo View::render('cache_peer.index', [
            'title' => 'Cascade',
            'active' => 'peers',
            'simpleUi' => false,
            'peers' => $peers,
            'ruleRows' => $ruleRows,
            'editPeer' => $editPeer,
            'newPeer' => $newPeer,
            'catalog' => $catalog,
            'cascadeAclLists' => $pickLists,
            'editRoute' => $editRoute,
            'cascadeDefault' => $default,
            'cascadeDefaultEffective' => $effectiveDefault,
            'authConfigured' => CascadeRouteMembers::authConfigured(),
            'isAdmin' => Auth::isAdmin(),
        ]);
    }

    public function create($params = []) {
        Auth::requireAdmin();
        View::redirect('/peers?new_peer=1');
    }

    public function store($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $data = self::peerFromPost();
        if ($data['hostname'] === '') {
            http_response_code(400);
            die('Hostname is required');
        }
        $id = Database::insert(
            "INSERT INTO cache_peers (name, hostname, peer_type, http_port, icp_port, proxy_only, no_query, no_digest, weight, login, connect_timeout, forward_client_ip, options, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now'), datetime('now'))",
            [
                $data['name'], $data['hostname'], $data['peer_type'],
                $data['http_port'], $data['icp_port'],
                $data['proxy_only'], $data['no_query'], $data['no_digest'],
                $data['weight'], $data['login'], $data['connect_timeout'],
                $data['forward_client_ip'],
                $data['options'], $data['status'],
            ]
        );
        Audit::log('peer_create', "Created cache_peer {$data['hostname']}");
        SquidLiveApply::redirect('/peers?peer_id=' . (int)$id);
    }

    public function edit($params = []) {
        Auth::requireAdmin();
        $id = (int)($_GET['id'] ?? 0);
        View::redirect($id > 0 ? '/peers?peer_id=' . $id : '/peers');
    }

    public function update($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $id = (int)($_POST['id'] ?? 0);
        $peer = Database::fetch("SELECT * FROM cache_peers WHERE id = ?", [$id]);
        if (!$peer) {
            http_response_code(404);
            die('Peer not found');
        }
        $data = self::peerFromPost($peer);
        Database::query(
            "UPDATE cache_peers SET name=?, hostname=?, peer_type=?, http_port=?, icp_port=?, proxy_only=?, no_query=?, no_digest=?, weight=?, login=?, connect_timeout=?, forward_client_ip=?, options=?, status=?, updated_at=datetime('now') WHERE id=?",
            [
                $data['name'], $data['hostname'], $data['peer_type'],
                $data['http_port'], $data['icp_port'],
                $data['proxy_only'], $data['no_query'], $data['no_digest'],
                $data['weight'], $data['login'], $data['connect_timeout'],
                $data['forward_client_ip'],
                $data['options'], $data['status'],
                $id
            ]
        );
        Audit::log('peer_update', "Updated cache_peer {$peer['hostname']}");
        CascadeRouteCompiler::applyFromDb();
        SquidLiveApply::redirect('/peers?peer_id=' . $id);
    }

    public function delete($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $id = (int)($_POST['id'] ?? 0);
        $peer = Database::fetch("SELECT hostname FROM cache_peers WHERE id = ?", [$id]);
        if ($peer) {
            foreach (Database::fetchAll("SELECT id FROM cascade_routes WHERE peer_id = ?", [$id]) as $r) {
                CascadeRouteMembers::drop((int)$r['id']);
            }
            Database::query("DELETE FROM cache_peer_access_rules WHERE peer_id = ?", [$id]);
            Database::query("DELETE FROM cascade_routes WHERE peer_id = ?", [$id]);
            if (CascadeRouteCompiler::defaultFromDb() === 'peer:' . $id) {
                Database::query("UPDATE squid_globals SET cascade_default = 'direct'");
            }
            Database::query("DELETE FROM cache_peers WHERE id = ?", [$id]);
            Audit::log('peer_delete', "Deleted cache_peer {$peer['hostname']}");
            CascadeRouteCompiler::applyFromDb();
        }
        SquidLiveApply::redirect('/peers');
    }

    public function access($params = []) {
        Auth::requireAuth();
        View::redirect('/peers');
    }

    public function routing($params = []) {
        Auth::requireAuth();
        View::redirect('/peers');
    }

    public function storeRoute($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $this->saveRoute(0);
    }

    public function updateRoute($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0 || !Database::fetch("SELECT id FROM cascade_routes WHERE id = ?", [$id])) {
            http_response_code(404);
            die('Route not found');
        }
        $this->saveRoute($id);
    }

    /** Create ($id=0) or update a route from the form: members + ACLs + target. */
    private function saveRoute($id) {
        $back = $id > 0 ? '/peers?route_id=' . $id . '#cascade-add-rule' : '/peers#cascade-add-rule';
        $catalog = PolicyAclKind::catalogByName();
        $split = self::cascadeAclsFromPost($catalog);
        $from = $split['from'];
        $to = $split['to'];
        $parsed = CascadeRouteMembers::parse($_POST['members'] ?? '');
        if ($parsed['bad'] !== []) {
            self::fail('Not an IP, subnet or login: ' . implode(', ', array_slice($parsed['bad'], 0, 10)), $back);
            return;
        }
        if ($parsed['usr'] !== [] && !CascadeRouteMembers::authConfigured()) {
            self::fail('Logins need proxy auth configured (Auth). Use IPs or set up Auth.', $back);
            return;
        }
        if ($from === [] && $to === [] && $parsed['src'] === [] && $parsed['usr'] === []) {
            self::fail('Set who (IPs, logins, ACLs) or destination ACLs.', $back);
            return;
        }
        $target = (string)($_POST['peer_id'] ?? '');
        $channel = 'peer';
        $peerId = null;
        if ($target === 'direct') {
            $channel = 'direct';
        } else {
            $peerId = (int)$target;
            if ($peerId <= 0 || !Database::fetch("SELECT id FROM cache_peers WHERE id = ?", [$peerId])) {
                self::fail('Choose a peer or Direct.', $back);
                return;
            }
        }
        $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 200);
        $members = CascadeRouteMembers::canonical($parsed);
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                Database::query(
                    "UPDATE cascade_routes SET from_acls = ?, to_acls = ?, channel = ?, peer_id = ?, members = ?, note = ?, updated_at = datetime('now') WHERE id = ?",
                    [json_encode(array_values($from)), json_encode(array_values($to)), $channel, $peerId, $members, $note, $id]
                );
            } else {
                $maxOrder = Database::fetch("SELECT MAX(sort_order) as max FROM cascade_routes");
                $id = (int)Database::insert(
                    "INSERT INTO cascade_routes (from_acls, to_acls, channel, peer_id, sort_order, enabled, members, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?, datetime('now'), datetime('now'))",
                    [json_encode(array_values($from)), json_encode(array_values($to)), $channel, $peerId, ($maxOrder['max'] ?? 0) + 1, $members, $note]
                );
            }
            CascadeRouteMembers::sync($id, $members);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            self::fail($e->getMessage(), $back);
            return;
        }
        CascadeRouteCompiler::applyFromDb();
        $what = implode(' ', array_merge($from, $to, $parsed['src'], $parsed['usr']));
        Audit::log('cascade_route_save', "Route {$id}: " . ($channel === 'direct' ? 'Direct' : "peer {$peerId}") . ' · ' . mb_substr($what, 0, 300));
        SquidLiveApply::redirect('/peers');
    }

    private static function fail($msg, $back) {
        $_SESSION['flash_error'] = $msg;
        View::redirect($back);
    }

    public function deleteRoute($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $id = (int)($_POST['id'] ?? 0);
        Database::query("DELETE FROM cascade_routes WHERE id = ?", [$id]);
        CascadeRouteMembers::drop($id);
        CascadeRouteCompiler::applyFromDb();
        Audit::log('cascade_route_delete', "Deleted cascade route {$id}");
        SquidLiveApply::redirect('/peers');
    }

    public function toggleRoute($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $id = (int)($_POST['id'] ?? 0);
        $row = Database::fetch("SELECT enabled FROM cascade_routes WHERE id = ?", [$id]);
        if (!$row) {
            http_response_code(404);
            die('Route not found');
        }
        $enabled = (int)$row['enabled'] ? 0 : 1;
        Database::query("UPDATE cascade_routes SET enabled = ?, updated_at = datetime('now') WHERE id = ?", [$enabled, $id]);
        CascadeRouteCompiler::applyFromDb();
        Audit::log('cascade_route_toggle', "Route {$id} " . ($enabled ? 'enabled' : 'disabled'));
        SquidLiveApply::redirect('/peers');
    }

    public function setDefault($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $raw = (string)($_POST['default'] ?? '');
        $value = '';
        if ($raw === 'direct') {
            $value = 'direct';
        } elseif (ctype_digit($raw) && Database::fetch("SELECT id FROM cache_peers WHERE id = ?", [(int)$raw])) {
            $value = 'peer:' . (int)$raw;
        } else {
            self::fail('Choose Direct or a peer.', '/peers');
            return;
        }
        if (!Database::fetch("SELECT id FROM squid_globals LIMIT 1")) {
            Database::query("INSERT INTO squid_globals (http_port, updated_at) VALUES ('3128', datetime('now'))");
        }
        Database::query("UPDATE squid_globals SET cascade_default = ?, updated_at = datetime('now')", [$value]);
        CascadeRouteCompiler::applyFromDb();
        Audit::log('cascade_default', "Default route: {$value}");
        SquidLiveApply::redirect('/peers');
    }

    public function reorderRoutes($params = []) {
        Auth::requireAdmin();
        View::verifyCsrf();
        $data = View::jsonInput();
        $order = $data['order'] ?? $_POST['order'] ?? [];
        if (!is_array($order)) {
            $order = [];
        }
        foreach ($order as $index => $id) {
            Database::query("UPDATE cascade_routes SET sort_order = ? WHERE id = ?", [$index + 1, (int)$id]);
        }
        CascadeRouteCompiler::applyFromDb();
        Audit::log('cascade_route_reorder', 'Reordered cascade routes');
        SquidLiveApply::jsonFinish();
    }

    /** Rows for the rules table: who / where / via / state. */
    private static function ruleRows(array $peers, array $catalog) {
        $peerById = [];
        foreach ($peers as $p) {
            $peerById[(int)$p['id']] = $p;
        }
        $skipped = CascadeRouteCompiler::plan(CascadeRouteCompiler::routesFromDb(), $peers)['skipped'];
        $rows = [];
        $n = 0;
        foreach (Database::fetchAll("SELECT * FROM cascade_routes ORDER BY sort_order, id") as $route) {
            $id = (int)$route['id'];
            $from = json_decode($route['from_acls'] ?? '[]', true);
            $to = json_decode($route['to_acls'] ?? '[]', true);
            $channel = ($route['channel'] ?? '') === 'direct' ? 'direct' : 'peer';
            $peerId = (int)($route['peer_id'] ?? 0);
            $peerLabel = 'Direct';
            if ($channel === 'peer') {
                $p = $peerById[$peerId] ?? null;
                $peerLabel = $p ? (string)($p['name'] !== '' ? $p['name'] : $p['hostname']) : '(missing peer)';
            }
            $parsed = CascadeRouteMembers::parse($route['members'] ?? '');
            $rows[] = [
                'id' => $id,
                'n' => ++$n,
                'from' => is_array($from) ? $from : [],
                'to' => is_array($to) ? $to : [],
                'members_src' => $parsed['src'],
                'members_usr' => $parsed['usr'],
                'members_text' => (string)($route['members'] ?? ''),
                'note' => (string)($route['note'] ?? ''),
                'channel' => $channel,
                'peer_id' => $peerId,
                'peer_label' => $peerLabel,
                'enabled' => (int)($route['enabled'] ?? 1) === 1,
                'skipped' => $skipped[$id] ?? '',
            ];
        }
        return $rows;
    }

    private static function ensureCascadeRoutesFromLegacy() {
        $count = Database::fetch("SELECT COUNT(*) AS c FROM cascade_routes");
        if ((int)($count['c'] ?? 0) > 0) {
            return;
        }
        self::adoptLegacyDefault();
        $catalog = PolicyAclKind::catalogByName();
        $sort = 0;
        $seen = [];

        foreach (Database::fetchAll(
            "SELECT peer_id, acl_entries FROM cache_peer_access_rules WHERE action = 'allow' ORDER BY sort_order, id"
        ) as $row) {
            $key = (int)$row['peer_id'] . '|' . trim((string)$row['acl_entries']);
            if ($key === '|' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $from = self::splitLegacyAclTokens($row['acl_entries'], $catalog, 'from');
            $to = self::splitLegacyAclTokens($row['acl_entries'], $catalog, 'to');
            if ($from === [] && $to === []) {
                continue;
            }
            $sort++;
            Database::insert(
                "INSERT INTO cascade_routes (from_acls, to_acls, channel, peer_id, sort_order, created_at, updated_at) VALUES (?, ?, 'peer', ?, ?, datetime('now'), datetime('now'))",
                [json_encode($from), json_encode($to), (int)$row['peer_id'], $sort]
            );
        }

        foreach (Database::fetchAll(
            "SELECT acl_name FROM routing_rules WHERE directive = 'always_direct' AND action = 'allow' ORDER BY sort_order, id"
        ) as $row) {
            $entries = trim((string)($row['acl_name'] ?? ''));
            if ($entries === '' || isset($seen['direct|' . $entries])) {
                continue;
            }
            $seen['direct|' . $entries] = true;
            $from = self::splitLegacyAclTokens($entries, $catalog, 'from');
            $to = self::splitLegacyAclTokens($entries, $catalog, 'to');
            if ($from === [] && $to === []) {
                continue;
            }
            $sort++;
            Database::insert(
                "INSERT INTO cascade_routes (from_acls, to_acls, channel, peer_id, sort_order, created_at, updated_at) VALUES (?, ?, 'direct', NULL, ?, datetime('now'), datetime('now'))",
                [json_encode($from), json_encode($to), $sort]
            );
        }
    }

    /**
     * Imported conf ends every peer with "deny all" (or one peer "allow all") →
     * keep that as the explicit default route, so the first compile does not drop it.
     */
    private static function adoptLegacyDefault() {
        if (CascadeRouteCompiler::defaultFromDb() !== '') {
            return;
        }
        $peers = Database::fetchAll("SELECT id FROM cache_peers WHERE COALESCE(status, 'active') = 'active' ORDER BY id");
        if ($peers === []) {
            return;
        }
        $allowAll = [];
        foreach ($peers as $p) {
            $last = Database::fetch(
                "SELECT action, acl_entries, acl_name FROM cache_peer_access_rules WHERE peer_id = ? ORDER BY sort_order DESC, id DESC LIMIT 1",
                [(int)$p['id']]
            );
            $entries = trim((string)(($last['acl_entries'] ?? '') !== '' ? $last['acl_entries'] : ($last['acl_name'] ?? '')));
            if (!$last || $entries !== 'all') {
                return;
            }
            if ($last['action'] === 'allow') {
                $allowAll[] = (int)$p['id'];
            }
        }
        // Only "all peers deny all" maps 1:1; a peer "allow all" without never_direct is not our peer default.
        $value = $allowAll === [] ? 'direct' : '';
        if ($value === '' || !Database::fetch("SELECT id FROM squid_globals LIMIT 1")) {
            return;
        }
        Database::query("UPDATE squid_globals SET cascade_default = ?", [$value]);
        Audit::log('cascade_default', "Default route adopted from imported squid.conf: {$value}");
    }

    private static function splitLegacyAclTokens($entries, array $catalog, $wantKind) {
        $out = [];
        foreach (preg_split('/\s+/', trim((string)$entries)) as $name) {
            $name = trim((string)$name);
            if ($name === '' || !isset($catalog[$name])) {
                continue;
            }
            $meta = $catalog[$name];
            $kind = PolicyAclKind::kind($meta['name'], $meta['type'], $meta['storage'] ?? 'inline');
            if ($kind === $wantKind) {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    private static function cascadeAclsFromPost(array $catalog) {
        $raw = $_POST['acls'] ?? $_POST['from'] ?? [];
        if (!is_array($raw)) {
            $raw = [];
        }
        $from = [];
        $to = [];
        foreach ($raw as $name) {
            $name = trim((string)$name);
            if ($name === '' || !isset($catalog[$name])) {
                continue;
            }
            $meta = $catalog[$name];
            $kind = PolicyAclKind::kind($meta['name'], $meta['type'], $meta['storage'] ?? 'inline');
            if ($kind === 'from') {
                $from[] = $name;
            } elseif ($kind === 'to') {
                $to[] = $name;
            }
        }
        return [
            'from' => array_values(array_unique($from)),
            'to' => array_values(array_unique($to)),
        ];
    }

    private static function peerFromPost($existing = []) {
        $hostname = trim($_POST['hostname'] ?? ($existing['hostname'] ?? ''));
        $name = trim($_POST['name'] ?? ($existing['name'] ?? ''));
        $peerType = $_POST['peer_type'] ?? ($existing['peer_type'] ?? 'parent');
        if (!in_array($peerType, ['parent', 'sibling', 'multicast'], true)) {
            $peerType = 'parent';
        }
        $httpPort = (int)($_POST['http_port'] ?? $_POST['port'] ?? $existing['http_port'] ?? $existing['port'] ?? 3128);
        if ($httpPort <= 0 || $httpPort > 65535) {
            $httpPort = 3128;
        }
        $icpPort = (int)($_POST['icp_port'] ?? $existing['icp_port'] ?? 0);
        $status = ($_POST['status'] ?? ($existing['status'] ?? 'active')) === 'disabled' ? 'disabled' : 'active';
        $parsed = self::parseOptionTokens($_POST['options'] ?? ($existing['options'] ?? ''));
        $forwardClientIp = !empty($_POST['forward_client_ip']) ? 1 : 0;
        return [
            'name' => $name !== '' ? $name : $hostname,
            'hostname' => $hostname,
            'peer_type' => $peerType,
            'http_port' => $httpPort,
            'icp_port' => $icpPort,
            'proxy_only' => $parsed['proxy_only'],
            'no_query' => $parsed['no_query'],
            'no_digest' => $parsed['no_digest'],
            'weight' => $parsed['weight'],
            'login' => $parsed['login'],
            'connect_timeout' => $parsed['connect_timeout'],
            'forward_client_ip' => $forwardClientIp,
            'options' => self::composeOptionsString($parsed + ['options' => implode(' ', $parsed['extra'])]),
            'status' => $status,
        ];
    }

    private static function parseOptionTokens($options) {
        $flags = [
            'proxy_only' => 0,
            'no_query' => 0,
            'no_digest' => 0,
            'login' => '',
            'weight' => 0,
            'connect_timeout' => 0,
            'extra' => [],
        ];
        foreach (preg_split('/\s+/', trim((string)$options)) as $token) {
            if ($token === '') {
                continue;
            }
            if ($token === 'proxy-only') {
                $flags['proxy_only'] = 1;
            } elseif ($token === 'no-query') {
                $flags['no_query'] = 1;
            } elseif ($token === 'no-digest') {
                $flags['no_digest'] = 1;
            } elseif (strpos($token, 'login=') === 0) {
                $flags['login'] = substr($token, 6);
            } elseif (strpos($token, 'weight=') === 0) {
                $flags['weight'] = (int)substr($token, 7);
            } elseif (strpos($token, 'connect-timeout=') === 0) {
                $flags['connect_timeout'] = (int)substr($token, 16);
            } elseif (strpos($token, 'name=') === 0) {
                continue;
            } else {
                $flags['extra'][] = $token;
            }
        }
        return $flags;
    }

    public static function composeOptionsString($peer) {
        $parsed = self::parseOptionTokens($peer['options'] ?? '');
        $parts = [];
        if (!empty($peer['no_query']) || !empty($parsed['no_query'])) {
            $parts[] = 'no-query';
        }
        if (!empty($peer['proxy_only']) || !empty($parsed['proxy_only'])) {
            $parts[] = 'proxy-only';
        }
        if (!empty($peer['no_digest']) || !empty($parsed['no_digest'])) {
            $parts[] = 'no-digest';
        }
        $login = trim((string)($peer['login'] ?? ''));
        if ($login === '') {
            $login = $parsed['login'];
        }
        if ($login !== '') {
            $parts[] = 'login=' . $login;
        }
        $weight = (int)($peer['weight'] ?? 0);
        if ($weight <= 0) {
            $weight = $parsed['weight'];
        }
        if ($weight > 0) {
            $parts[] = 'weight=' . $weight;
        }
        $timeout = (int)($peer['connect_timeout'] ?? 0);
        if ($timeout <= 0) {
            $timeout = $parsed['connect_timeout'];
        }
        if ($timeout > 0) {
            $parts[] = 'connect-timeout=' . $timeout;
        }
        foreach ($parsed['extra'] as $token) {
            $parts[] = $token;
        }
        return implode(' ', array_values(array_unique($parts)));
    }
}
