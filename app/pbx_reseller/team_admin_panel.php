<?php
if (!defined('PROJECT_ROOT')) {
    http_response_code(404);
    return;
}
?>
<section id="team-admin" class="portal-card" aria-labelledby="team-admin-heading">
    <h2 id="team-admin-heading">Team Admin</h2>
    <p>Manage where calls go, who answers and what happens after hours. Team Admin costs US$10 per month plus seats, with a minimum of two Standard or Premium Team seats.</p>
    <p>Your provider arranges billing before activating Team Admin.</p>
    <details>
        <summary>Included features</summary>
        <ul>
            <?php foreach (pbx_team_admin::FEATURES as $feature): ?>
                <li><?= $escape($feature) ?></li>
            <?php endforeach; ?>
        </ul>
    </details>
    <?php if (!$policy['hosted']): ?>
        <p>Self-hosted PBXs already include these administration tools.</p>
    <?php endif; ?>
    <div class="service-grid">
        <?php foreach ($services as $service): ?>
            <?php
            if (!$service['enabled']) continue;
            try {
                $offer = $teamAdmin->status($service['domain_uuid']);
            } catch (pbx_api_access_denied) {
                continue;
            } catch (PDOException) {
                continue;
            }
            $order = $offer['order'];
            if (!$offer['hosted'] && !$order) continue;
            $status = $order['status'] ?? 'none';
            ?>
            <article class="service-card">
                <h3><?= $escape($service['service_name']) ?></h3>
                <p><?= $escape($service['tenant_name']) ?> · <?= $escape($service['domain_name']) ?></p>
                <?php if ($offer['team_tier'] && $offer['eligible_seats'] > 0): ?>
                    <p><?= (int)$offer['eligible_seats'] ?> allocated <?= $escape(ucfirst($offer['team_tier'])) ?> Team seats</p>
                <?php endif; ?>
                <?php if ($status === 'pending'): ?>
                    <p>Request submitted. Awaiting provider approval.</p>
                <?php elseif ($status === 'approved'): ?>
                    <p><?= $offer['active'] ? 'Team Admin is active.' : 'The approved add-on no longer meets the seat or hosting requirements. Contact your provider.' ?></p>
                <?php elseif ($status === 'cancelled'): ?>
                    <p>Previous request cancelled.</p>
                <?php endif; ?>
                <?php if ($offer['reason']): ?><p><?= $escape($offer['reason']) ?></p><?php endif; ?>
                <?php if ($offer['restore_in_progress']): ?><p>A backup restore is in progress. Try again when it finishes.</p><?php endif; ?>
                <?php if ($offer['can_request']): ?>
                    <form method="post" class="portal-form">
                        <?php $csrf(); ?>
                        <input type="hidden" name="domain_uuid" value="<?= $escape($service['domain_uuid']) ?>">
                        <input type="hidden" name="idempotency_key" value="<?= uuid() ?>">
                        <button class="portal-button primary" type="submit" name="action" value="team_admin_request">Request Team Admin</button>
                    </form>
                <?php endif; ?>
                <?php if (($offer['can_cancel_request'] || ($offer['can_decide'] && in_array($status, ['pending', 'approved'], true))) && !$offer['restore_in_progress']): ?>
                    <form method="post" class="portal-form">
                        <?php $csrf(); ?>
                        <input type="hidden" name="domain_uuid" value="<?= $escape($service['domain_uuid']) ?>">
                        <input type="hidden" name="request_uuid" value="<?= $escape($order['request_uuid']) ?>">
                        <button class="portal-button" type="submit" name="action" value="<?= $offer['can_decide'] ? 'team_admin_stop' : 'team_admin_cancel' ?>"><?= $status === 'approved' ? 'End Team Admin' : 'Cancel request' ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($offer['can_decide'] && $offer['eligible'] && !$offer['restore_in_progress'] && $status === 'pending'): ?>
                    <form method="post" class="portal-form">
                        <?php $csrf(); ?>
                        <input type="hidden" name="domain_uuid" value="<?= $escape($service['domain_uuid']) ?>">
                        <input type="hidden" name="request_uuid" value="<?= $escape($order['request_uuid']) ?>">
                        <label><input type="checkbox" name="billing_arranged" value="1" required> Billing has been arranged</label>
                        <button class="portal-button primary" type="submit" name="action" value="team_admin_approve">Approve Team Admin</button>
                    </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>
