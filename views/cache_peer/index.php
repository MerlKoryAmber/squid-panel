<?php
$isAdmin = !empty($isAdmin);
$csrf = View::csrfToken();
$ruleRows = is_array($ruleRows ?? null) ? $ruleRows : [];
$peers = is_array($peers ?? null) ? $peers : [];
$fromLists = is_array($fromLists ?? null) ? $fromLists : [];
$cascadeAclLists = is_array($cascadeAclLists ?? null) ? $cascadeAclLists : $fromLists;
$editPeer = $editPeer ?? null;
$newPeer = !empty($newPeer);
?>

<p class="text-secondary" style="margin-top:-12px; margin-bottom: var(--space-lg);">
    Send clients (IPs, subnets, logins, ACLs) to an upstream peer or Direct. First match wins; drag to reorder.
    Large destination lists belong in an ACL file (ACLs → Large list).
</p>

<div class="card">
    <div class="card-header">
        <h3>Upstream peers</h3>
    </div>
    <div class="card-body" style="padding: 0;">
        <?php if (empty($peers)): ?>
        <div class="empty-state">
            <h4>No peers configured</h4>
            <p>Add an upstream proxy before routing traffic to it.</p>
        </div>
        <?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Hostname</th>
                    <th>Port</th>
                    <th>Status</th>
                    <?php if ($isAdmin): ?><th style="width:140px;"></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($peers as $p): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($p['name'] ?: $p['hostname']) ?></strong></td>
                    <td><?= htmlspecialchars($p['hostname']) ?></td>
                    <td><?= (int)($p['http_port'] ?? 3128) ?></td>
                    <td><span class="badge badge-<?= ($p['status'] ?? 'active') === 'active' ? 'success' : 'secondary' ?>"><?= htmlspecialchars($p['status'] ?? 'active') ?></span></td>
                    <?php if ($isAdmin): ?>
                    <td>
                        <a href="/peers?peer_id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-secondary">Edit</a>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <?php if ($isAdmin): ?>
        <div class="form-actions" style="border-top: 1px solid var(--ir-border-light); margin: 0; padding: var(--space-md);">
            <a href="/peers?new_peer=1" class="btn btn-secondary">+ Add peer</a>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($editPeer): ?>
<div class="card" id="peer-edit">
    <div class="card-header">
        <h3><?= $newPeer ? 'New peer' : 'Edit peer' ?></h3>
        <?php if (!$newPeer): ?>
        <span class="subtitle"><?= htmlspecialchars($editPeer['hostname'] ?? '') ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="POST" action="/peers/<?= $newPeer ? 'store' : 'update' ?>">
            <?= View::csrf() ?>
            <?php if (!$newPeer): ?>
            <input type="hidden" name="id" value="<?= (int)$editPeer['id'] ?>">
            <?php endif; ?>
            <div class="form-row">
                <div class="form-group">
                    <label>Name</label>
                    <input type="text" name="name" value="<?= htmlspecialchars($editPeer['name'] ?? '') ?>" placeholder="e.g. parent1" <?= $isAdmin ? 'required' : 'disabled' ?>>
                </div>
                <div class="form-group">
                    <label>Hostname / IP</label>
                    <input type="text" name="hostname" value="<?= htmlspecialchars($editPeer['hostname'] ?? '') ?>" placeholder="e.g. 192.0.2.10" <?= $isAdmin ? 'required' : 'disabled' ?>>
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label>Type</label>
                    <select name="peer_type" <?= $isAdmin ? '' : 'disabled' ?>>
                        <option value="parent" <?= ($editPeer['peer_type'] ?? 'parent') === 'parent' ? 'selected' : '' ?>>parent</option>
                        <option value="sibling" <?= ($editPeer['peer_type'] ?? '') === 'sibling' ? 'selected' : '' ?>>sibling</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>HTTP port</label>
                    <input type="number" name="http_port" min="1" max="65535" value="<?= (int)($editPeer['http_port'] ?? 3128) ?>" <?= $isAdmin ? 'required' : 'disabled' ?>>
                </div>
                <div class="form-group">
                    <label>ICP port</label>
                    <input type="number" name="icp_port" min="0" max="65535" value="<?= (int)($editPeer['icp_port'] ?? 0) ?>" <?= $isAdmin ? '' : 'disabled' ?>>
                </div>
                <div class="form-group">
                    <label>Status</label>
                    <select name="status" <?= $isAdmin ? '' : 'disabled' ?>>
                        <option value="active" <?= ($editPeer['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>active</option>
                        <option value="disabled" <?= ($editPeer['status'] ?? '') === 'disabled' ? 'selected' : '' ?>>disabled</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>Options</label>
                <input type="text" name="options" value="<?= htmlspecialchars($editPeer['options'] ?? '') ?>" placeholder="no-query proxy-only login=PASSTHRU" <?= $isAdmin ? '' : 'disabled' ?>>
            </div>
            <div class="form-group">
                <label style="display:flex; align-items:center; gap:8px; font-weight:normal;">
                    <input type="checkbox" name="forward_client_ip" value="1" <?= !empty($editPeer['forward_client_ip']) ? 'checked' : '' ?> <?= $isAdmin ? '' : 'disabled' ?>>
                    Forward client IP (X-Forwarded-For) to this peer only
                </label>
                <p style="color:var(--ir-text-muted); font-size:0.82rem; margin-top:6px;">
                    Other peers and origin keep Settings <code>X-Forwarded-For deny all</code>. Parent must trust this proxy for XFF.
                </p>
            </div>
            <?php if ($isAdmin): ?>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= $newPeer ? 'Create peer' : 'Save peer' ?></button>
                <a href="/peers" class="btn btn-secondary">Cancel</a>
                <?php if (!$newPeer): ?>
                <button type="submit" form="deletePeerForm" class="btn btn-danger" data-confirm="Delete this peer?">Delete</button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </form>
        <?php if ($isAdmin && !$newPeer): ?>
        <form id="deletePeerForm" method="POST" action="/peers/delete">
            <?= View::csrf() ?>
            <input type="hidden" name="id" value="<?= (int)$editPeer['id'] ?>">
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php
$editRoute = $editRoute ?? null;
$cascadeDefault = (string)($cascadeDefault ?? '');
$cascadeDefaultEffective = (string)($cascadeDefaultEffective ?? '');
$authConfigured = !empty($authConfigured);
$chipList = function (array $items, $class, $limit = 6) {
    $out = '';
    foreach (array_slice($items, 0, $limit) as $it) {
        $out .= '<span class="badge ' . $class . ' route-chip">' . htmlspecialchars($it) . '</span> ';
    }
    if (count($items) > $limit) {
        $rest = htmlspecialchars(implode(', ', array_slice($items, $limit)), ENT_QUOTES, 'UTF-8');
        $out .= '<span class="route-more" title="' . $rest . '">+' . (count($items) - $limit) . ' more</span>';
    }
    return $out;
};
$peerName = function ($p) {
    return (string)($p['name'] !== '' ? $p['name'] : $p['hostname']);
};
?>
<div class="card">
    <div class="card-header">
        <h3>Rules</h3>
        <span class="subtitle">First match wins · drag to reorder</span>
    </div>
    <div class="card-body" style="padding: 0;">
        <?php if (empty($ruleRows)): ?>
        <div class="empty-state">
            <h4>No cascade rules yet</h4>
            <p>Add a rule below: who (IPs, subnets, logins or ACLs) and which peer.</p>
        </div>
        <?php else: ?>
        <table class="data-table" id="cascadeRulesTable">
            <thead>
                <tr>
                    <?php if ($isAdmin): ?><th style="width:32px;"></th><?php endif; ?>
                    <th style="width:36px;">#</th>
                    <th>Who</th>
                    <th style="width:18%;">Destination</th>
                    <th style="width:110px;">Via</th>
                    <th style="width:90px;">State</th>
                    <?php if ($isAdmin): ?><th style="width:210px;"></th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($ruleRows as $rule): ?>
                <tr data-id="<?= (int)$rule['id'] ?>" class="<?= ($rule['enabled'] && $rule['skipped'] === '') ? '' : 'route-inactive' ?><?= ($editRoute && $editRoute['id'] === $rule['id']) ? ' route-editing' : '' ?>">
                    <?php if ($isAdmin): ?><td class="drag-handle">⋮⋮</td><?php endif; ?>
                    <td class="text-secondary"><?= (int)$rule['n'] ?></td>
                    <td>
                        <?php
                        $whoEmpty = empty($rule['from']) && empty($rule['members_src']) && empty($rule['members_usr']);
                        if ($whoEmpty) {
                            echo '<span class="text-secondary">everyone</span>';
                        }
                        echo $chipList($rule['members_src'], 'badge-default');
                        echo $chipList($rule['members_usr'], 'badge-info');
                        foreach ($rule['from'] as $acl) {
                            echo View::aclBadge($acl);
                        }
                        if ($rule['note'] !== '') {
                            echo '<div class="route-note">' . htmlspecialchars($rule['note']) . '</div>';
                        }
                        ?>
                    </td>
                    <td class="route-nowrap">
                        <?php if (empty($rule['to'])): ?>
                        <span class="text-secondary">any</span>
                        <?php else: foreach ($rule['to'] as $acl) { echo View::aclBadge($acl); } endif; ?>
                    </td>
                    <td class="route-nowrap">
                        <?php if ($rule['channel'] === 'direct'): ?>
                        <span class="badge badge-info">Direct</span>
                        <?php else: ?>
                        <strong><?= htmlspecialchars($rule['peer_label']) ?></strong>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!$rule['enabled']): ?>
                        <span class="badge badge-secondary">off</span>
                        <?php elseif ($rule['skipped'] === 'peer_disabled'): ?>
                        <span class="badge badge-warning" title="Peer is disabled: rule is skipped, traffic falls through to the next rule">peer disabled</span>
                        <?php elseif ($rule['skipped'] === 'missing_peer'): ?>
                        <span class="badge badge-danger">peer missing</span>
                        <?php else: ?>
                        <span class="badge badge-success">on</span>
                        <?php endif; ?>
                    </td>
                    <?php if ($isAdmin): ?>
                    <td class="route-actions">
                        <a href="/peers?route_id=<?= (int)$rule['id'] ?>#cascade-add-rule" class="btn btn-sm btn-secondary">Edit</a>
                        <form method="POST" action="/peers/routes/toggle">
                            <?= View::csrf() ?>
                            <input type="hidden" name="id" value="<?= (int)$rule['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-secondary"><?= $rule['enabled'] ? 'Off' : 'On' ?></button>
                        </form>
                        <form method="POST" action="/peers/routes/delete" data-confirm="Delete this rule?">
                            <?= View::csrf() ?>
                            <input type="hidden" name="id" value="<?= (int)$rule['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <div class="route-default">
            <form method="POST" action="/peers/default" class="route-default-form">
                <?= View::csrf() ?>
                <strong>Everyone else →</strong>
                <select name="default" <?= $isAdmin ? '' : 'disabled' ?>>
                    <?php if ($cascadeDefault === ''): ?>
                    <option value="" selected>— not set —</option>
                    <?php endif; ?>
                    <option value="direct" <?= $cascadeDefault === 'direct' ? 'selected' : '' ?>>Direct</option>
                    <?php foreach ($peers as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $cascadeDefault === 'peer:' . (int)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($peerName($p)) ?><?= ($p['status'] ?? 'active') !== 'active' ? ' (disabled)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($isAdmin): ?><button type="submit" class="btn btn-sm btn-primary">Save</button><?php endif; ?>
                <?php if ($cascadeDefault === ''): ?>
                <span class="badge badge-warning">not set</span>
                <span class="text-secondary route-default-hint">Clients matching no rule may go to the first peer. Choose Direct or a peer.</span>
                <?php elseif ($cascadeDefault !== $cascadeDefaultEffective): ?>
                <span class="badge badge-warning">peer disabled → Direct</span>
                <?php endif; ?>
            </form>
        </div>
    </div>
</div>

<?php if ($isAdmin): ?>
<?php
$editSel = [];
if ($editRoute) {
    foreach (array_merge($editRoute['from'], $editRoute['to']) as $a) {
        $editSel[$a] = true;
    }
}
$editTarget = $editRoute ? ($editRoute['channel'] === 'direct' ? 'direct' : (string)$editRoute['peer_id']) : '';
?>
<div class="card" id="cascade-add-rule">
    <div class="card-header">
        <h3><?= $editRoute ? 'Edit rule #' . (int)$editRoute['n'] : 'New rule' ?></h3>
    </div>
    <div class="card-body">
        <form method="POST" action="/peers/routes/<?= $editRoute ? 'update' : 'store' ?>">
            <?= View::csrf() ?>
            <?php if ($editRoute): ?>
            <input type="hidden" name="id" value="<?= (int)$editRoute['id'] ?>">
            <?php endif; ?>
            <div class="cascade-rule-row cascade-rule-row-3">
                <div class="form-group">
                    <label>Who — IPs, subnets, logins</label>
                    <textarea name="members" rows="6" spellcheck="false" placeholder="192.0.2.15&#10;198.51.100.0/24&#10;2001:db8::/64&#10;ivanov"><?= htmlspecialchars($editRoute['members_text'] ?? '') ?></textarea>
                    <p class="form-hint">One per line (or space / comma). Any of them matches.
                        <?php if (!$authConfigured): ?>Logins need Auth configured.<?php else: ?>Logins as in access.log.<?php endif; ?></p>
                </div>
                <div class="form-group">
                    <label>And/or ACLs (optional)</label>
                    <select name="acls[]" multiple size="8" class="acl-pick">
                        <?php foreach ($cascadeAclLists as $item): ?>
                        <option value="<?= htmlspecialchars($item['name']) ?>" <?= isset($editSel[$item['name']]) ? 'selected' : '' ?>><?= htmlspecialchars(PolicyAclKind::label($item, true)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="form-hint">Source ACLs (src, AD group) = another "who", all selected must match together. Destination ACLs (dstdomain, dst) limit where. Ctrl/Cmd for multiple.</p>
                </div>
                <div class="form-group">
                    <label>Via</label>
                    <select name="peer_id" required>
                        <option value="">— select —</option>
                        <option value="direct" <?= $editTarget === 'direct' ? 'selected' : '' ?>>Direct</option>
                        <?php foreach ($peers as $p): ?>
                        <option value="<?= (int)$p['id'] ?>" <?= $editTarget === (string)(int)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($peerName($p)) ?> (<?= htmlspecialchars($p['hostname']) ?>)<?= ($p['status'] ?? 'active') !== 'active' ? ' — disabled' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label style="margin-top: var(--space-md);">Note</label>
                    <input type="text" name="note" maxlength="200" value="<?= htmlspecialchars($editRoute['note'] ?? '') ?>" placeholder="e.g. accounting dept">
                </div>
            </div>
            <div class="form-actions" style="border:0; margin-top: var(--space-md); padding-top:0;">
                <button type="submit" class="btn btn-primary"><?= $editRoute ? 'Save rule' : 'Add rule' ?></button>
                <?php if ($editRoute): ?>
                <a href="/peers" class="btn btn-secondary">Cancel</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($isAdmin && !empty($ruleRows)): ?>
<script src="/assets/js/sortable.js"></script>
<script>
(function () {
    const table = document.getElementById('cascadeRulesTable');
    if (!table) return;
    const tbody = table.querySelector('tbody');
    if (!tbody) return;
    new Sortable(tbody, {
        handle: '.drag-handle',
        animation: 150,
        onEnd: function () {
            const order = Array.from(tbody.querySelectorAll('tr')).map(r => r.dataset.id);
            fetch('/peers/routes/reorder', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': <?= json_encode($csrf) ?>
                },
                body: JSON.stringify({
                    order: order,
                    <?= json_encode(CSRF_TOKEN_NAME) ?>: <?= json_encode($csrf) ?>
                })
            }).then(function () { window.location.reload(); });
        }
    });
})();
</script>
<?php endif; ?>
