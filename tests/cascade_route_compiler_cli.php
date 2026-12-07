<?php
/**
 * CascadeRouteCompiler::plan + CascadeRouteMembers::parse (no DB).
 * Synthetic names / TEST-NET only.
 */
require_once __DIR__ . '/../app/Services/CascadeRouteCompiler.php';
require_once __DIR__ . '/../app/Services/CascadeRouteMembers.php';

$fail = 0;
function expect($ok, $msg) {
    global $fail;
    if (!$ok) {
        fwrite(STDERR, "FAIL $msg\n");
        $fail++;
    } else {
        echo "ok $msg\n";
    }
}

/** Squid-like text of a plan, per peer in emit order (builder orders by peer id, sort_order). */
function render(array $plan) {
    $access = $plan['access'];
    usort($access, function ($a, $b) {
        return [$a['peer_id'], $a['sort_order']] <=> [$b['peer_id'], $b['sort_order']];
    });
    $out = [];
    foreach ($access as $a) {
        $out[] = 'cache_peer_access p' . $a['peer_id'] . ' ' . $a['action'] . ' ' . $a['acl_entries'];
    }
    foreach ($plan['routing'] as $r) {
        $out[] = $r['directive'] . ' ' . $r['action'] . ' ' . $r['acl_name'];
    }
    return $out;
}

$peers = [
    ['id' => 1, 'hostname' => 'p1.example', 'status' => 'active'],
    ['id' => 2, 'hostname' => 'p2.example', 'status' => 'active'],
];

// 1. Legacy routes (no new fields) compile exactly as before the change.
$legacy = [
    ['from' => ['net_a'], 'to' => [], 'channel' => 'peer', 'peer_id' => 1],
    ['from' => ['net_b'], 'to' => ['dst_x'], 'channel' => 'peer', 'peer_id' => 2],
];
$got = render(CascadeRouteCompiler::plan($legacy, $peers));
$want = [
    'cache_peer_access p1 allow net_a',
    'cache_peer_access p1 deny net_b dst_x',
    'cache_peer_access p2 deny net_a',
    'cache_peer_access p2 allow net_b dst_x',
    'never_direct allow net_a',
    'never_direct allow net_b dst_x',
];
expect($got === $want, 'legacy routes: output unchanged');

// 2. Route to a disabled peer is skipped (no never_direct → no 503).
$peersOff = [
    ['id' => 1, 'hostname' => 'p1.example', 'status' => 'disabled'],
    ['id' => 2, 'hostname' => 'p2.example', 'status' => 'active'],
];
$plan = CascadeRouteCompiler::plan($legacy, $peersOff);
$got = render($plan);
expect(!in_array('never_direct allow net_a', $got, true), 'disabled peer: no never_direct');
expect(($plan['skipped'][0] ?? '') === 'peer_disabled', 'disabled peer: reported skipped');
expect(in_array('cache_peer_access p2 allow net_b dst_x', $got, true), 'disabled peer: other routes intact');

// 3. Disabled route is skipped.
$r = $legacy;
$r[0]['enabled'] = 0;
$r[0]['id'] = 7;
$plan = CascadeRouteCompiler::plan($r, $peers);
expect(!in_array('never_direct allow net_a', render($plan), true), 'route off: not compiled');
expect(($plan['skipped'][7] ?? '') === 'disabled', 'route off: reported');

// 4. Members: IPs OR logins OR ACLs, each with destination.
$plan = CascadeRouteCompiler::plan([
    ['id' => 3, 'from' => ['net_a'], 'to' => ['dst_x'], 'channel' => 'peer', 'peer_id' => 2,
     'src_acl' => 'rt3_src', 'usr_acl' => 'rt3_usr'],
], $peers);
$got = render($plan);
expect(in_array('cache_peer_access p2 allow net_a dst_x', $got, true), 'members: ACL line');
expect(in_array('cache_peer_access p2 allow rt3_src dst_x', $got, true), 'members: src line');
expect(in_array('cache_peer_access p2 allow rt3_usr dst_x', $got, true), 'members: usr line');
expect(in_array('cache_peer_access p1 deny rt3_src dst_x', $got, true), 'members: other peer denied');
expect(in_array('never_direct allow rt3_usr dst_x', $got, true), 'members: never_direct');

// 5. Direct after a peer route: first match wins (always_direct deny before allow).
$plan = CascadeRouteCompiler::plan([
    ['from' => ['net_a'], 'to' => [], 'channel' => 'peer', 'peer_id' => 1],
    ['from' => ['ad_vip'], 'to' => [], 'channel' => 'peer', 'peer_id' => 1],
    ['from' => [], 'to' => ['dst_x'], 'channel' => 'direct', 'peer_id' => null],
], $peers, '', ['ad_vip' => true]);
$routing = array_values(array_filter(render($plan), function ($l) { return strpos($l, 'always_direct') === 0; }));
expect($routing === ['always_direct deny net_a', 'always_direct allow dst_x'], 'direct after peer: deny earlier, skip proxy_auth');

// 5b. Direct first, peer after: no deny needed.
$plan = CascadeRouteCompiler::plan([
    ['from' => [], 'to' => ['dst_x'], 'channel' => 'direct', 'peer_id' => null],
    ['from' => ['net_a'], 'to' => [], 'channel' => 'peer', 'peer_id' => 1],
], $peers);
$routing = array_values(array_filter(render($plan), function ($l) { return strpos($l, 'always_direct') === 0; }));
expect($routing === ['always_direct allow dst_x'], 'direct first: plain allow');

// 6. Default route.
$got = render(CascadeRouteCompiler::plan($legacy, $peers, 'direct'));
expect(end($got) === 'never_direct allow net_b dst_x', 'default direct: no never_direct all');
expect(in_array('cache_peer_access p1 deny all', $got, true) && in_array('cache_peer_access p2 deny all', $got, true), 'default direct: deny all on every peer');
$p1 = array_values(array_filter($got, function ($l) { return strpos($l, 'cache_peer_access p1') === 0; }));
expect(end($p1) === 'cache_peer_access p1 deny all', 'default direct: deny all is last for peer');

$got = render(CascadeRouteCompiler::plan($legacy, $peers, 'peer:2'));
expect(in_array('cache_peer_access p2 allow all', $got, true), 'default peer: allow all on it');
expect(in_array('cache_peer_access p1 deny all', $got, true), 'default peer: deny all on others');
expect(in_array('never_direct allow all', $got, true), 'default peer: never_direct all');

$got = render(CascadeRouteCompiler::plan($legacy, $peersOff, 'peer:1'));
expect(!in_array('never_direct allow all', $got, true) && in_array('cache_peer_access p2 deny all', $got, true), 'default disabled peer → direct');
expect(CascadeRouteCompiler::effectiveDefault('garbage', []) === '', 'default garbage → legacy');

$got = render(CascadeRouteCompiler::plan([], $peers, 'direct'));
expect($got === ['cache_peer_access p1 deny all', 'cache_peer_access p2 deny all'], 'default with no routes');

// 6b. Members typed but managed ACL missing → route skipped, never widened to everyone.
$plan = CascadeRouteCompiler::plan([
    ['id' => 9, 'from' => [], 'to' => ['dst_x'], 'channel' => 'direct', 'peer_id' => null,
     'src_acl' => null, 'src_expected' => true],
], $peers);
expect(($plan['skipped'][9] ?? '') === 'members_missing' && $plan['routing'] === [], 'members ACL missing: skipped');

// 7. Members parsing.
$p = CascadeRouteMembers::parse("192.0.2.15, 198.51.100.0/24\n2001:DB8::/64 fe80::215:5dff:fe12:2100 ivanov user@EXAMPLE.COM DOMAIN\\petrov");
expect($p['src'] === ['192.0.2.15', '198.51.100.0/24', '2001:db8::/64', 'fe80::215:5dff:fe12:2100'], 'parse ips v4/v6');
expect($p['usr'] === ['ivanov', 'user@EXAMPLE.COM', 'DOMAIN\\petrov'], 'parse logins');
expect($p['bad'] === [], 'parse: nothing bad');
$p = CascadeRouteMembers::parse('192.0.2.1/33 10.0.0.300 a"b 2001:db8::/129 ivanov ivanov IVANOV');
expect($p['bad'] === ['192.0.2.1/33', '10.0.0.300', 'a"b', '2001:db8::/129'], 'parse: rejects bad prefix/ip/quote');
expect($p['usr'] === ['ivanov'], 'parse: logins dedup case-insensitive');
expect(CascadeRouteMembers::parse('REQUIRED required')['bad'] === ['REQUIRED', 'required'], 'parse: REQUIRED rejected');
expect(CascadeRouteMembers::loginValues(['DOMAIN\petrov', 'u@EXAMPLE.COM']) === ['DOMAIN\petrov', 'u@EXAMPLE.COM'], 'loginValues: qualified kept');
expect(CascadeRouteMembers::canonical(CascadeRouteMembers::parse('ivanov 192.0.2.1')) === "192.0.2.1\nivanov", 'canonical: ips then logins');

if ($fail > 0) {
    exit(1);
}
echo "PASS\n";
