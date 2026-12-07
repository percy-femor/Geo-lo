<?php
/**
 * Geo-Lo billing plans — the server-side source of truth for what a plan allows.
 *
 * The customer-facing wording lives in website/index.html (PLANS); keep the two in step.
 * A limit of -1 means unlimited. Features are capabilities switched on or off per plan.
 *
 * Integrity features (face recognition, liveness, device binding, geofencing) are
 * deliberately NOT gated here: every plan gets them, because attendance data is only
 * worth anything when it can be trusted.
 */
require_once 'holidays.php';

function geoloPlanDefinitions() {
    $unlimited = ['workers' => -1, 'sites' => -1, 'admins' => -1];
    $everything = ['payroll_export' => true, 'alerts' => true];
    $freeTier = [
        'limits' => ['workers' => 10, 'sites' => 1, 'admins' => 1],
        'features' => ['payroll_export' => false, 'alerts' => false]
    ];
    return [
        'free' => ['name' => 'Free'] + $freeTier,
        'pro' => [
            'name' => 'Pro',
            'limits' => ['workers' => 100, 'sites' => 5, 'admins' => 3],
            'features' => ['payroll_export' => true, 'alerts' => true]
        ],
        'ultra' => [
            'name' => 'Ultra',
            'limits' => $unlimited,
            'features' => $everything
        ],
        // A live-payment smoke test rather than a product tier. It is granted unlimited
        // allowances and never lapses (see geoloPlanHasExpiry) so the whole product can
        // be exercised end-to-end from a single GHS 3 payment.
        'test' => [
            'name' => 'Test',
            'limits' => $unlimited,
            'features' => $everything
        ]
    ];
}

// Plan key => display name, as stored on organizations.plan / plan_name.
function geoloPlans() {
    $names = [];
    foreach (geoloPlanDefinitions() as $key => $plan) {
        $names[$key] = $plan['name'];
    }
    return $names;
}

function geoloPlanKey($planKey) {
    $key = is_string($planKey) ? strtolower(trim($planKey)) : '';
    return array_key_exists($key, geoloPlanDefinitions()) ? $key : 'free';
}

function geoloPlanDefinition($planKey) {
    $plans = geoloPlanDefinitions();
    return $plans[geoloPlanKey($planKey)];
}

function geoloPlanName($planKey) {
    return geoloPlanDefinition($planKey)['name'];
}

function geoloPlanLimit($planKey, $limitKey) {
    $limits = geoloPlanDefinition($planKey)['limits'];
    return isset($limits[$limitKey]) ? (int)$limits[$limitKey] : 0;
}

function geoloPlanAllows($planKey, $feature) {
    $features = geoloPlanDefinition($planKey)['features'];
    return !empty($features[$feature]);
}

// What an organization is using right now, counted exactly the way the caps are checked.
function geoloPlanUsage($db, $organizationId) {
    $usage = ['workers' => 0, 'sites' => 0, 'admins' => 0];
    if (!$organizationId) return $usage;
    $stmt = $db->prepare("SELECT
        (SELECT COUNT(*) FROM workers WHERE organization_id = ? AND COALESCE(is_active, 1) = 1) AS workers,
        (SELECT COUNT(*) FROM locations WHERE organization_id = ?) AS sites,
        (SELECT COUNT(*) FROM admins WHERE organization_id = ? AND COALESCE(is_active, 1) = 1 AND privilege <> 'super_admin') AS admins");
    $stmt->execute([$organizationId, $organizationId, $organizationId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach (array_keys($usage) as $key) {
        $usage[$key] = (int)($row[$key] ?? 0);
    }
    return $usage;
}

// Rejects a create once the organization has used its whole allowance for that kind of
// record. The 402 carries the limit and current usage so the console can explain it.
function geoloAssertCapacity($db, $organizationId, $planKey, $limitKey, $noun) {
    $limit = geoloPlanLimit($planKey, $limitKey);
    if ($limit < 0) return;
    $usage = geoloPlanUsage($db, $organizationId);
    if (($usage[$limitKey] ?? 0) < $limit) return;
    sendResponse([
        'error' => 'Your ' . geoloPlanName($planKey) . ' plan includes ' . $limit . ' '
            . ($limit === 1 ? $noun : $noun . 's') . '. Upgrade your plan to add more.',
        'plan' => geoloPlanKey($planKey),
        'limit' => $limit,
        'usage' => $usage,
        'upgrade' => true
    ], 402);
}

// Caps a create made by an organization's own admin, whose session carries the plan.
function assertPlanCapacity($db, $session, $limitKey, $noun) {
    geoloAssertCapacity($db, orgId($session), $session['organization_plan'] ?? null, $limitKey, $noun);
}

// The plan an organization is on, read straight from the database. Used where the caller
// is the Geo-Lo owner and therefore has no plan of its own in the session.
function geoloOrgPlanKey($db, $organizationId) {
    $stmt = $db->prepare("SELECT plan FROM organizations WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$organizationId]);
    return geoloPlanKey($stmt->fetchColumn() ?: null);
}

// Caps a create an owner makes on an organization's behalf, against that organization's plan.
function assertOrgPlanCapacity($db, $organizationId, $limitKey, $noun) {
    geoloAssertCapacity($db, (int)$organizationId, geoloOrgPlanKey($db, $organizationId), $limitKey, $noun);
}

// Rejects a request when the organization's plan does not include the feature.
function requirePlanFeature($session, $feature, $label) {
    $planKey = $session['organization_plan'] ?? null;
    if (geoloPlanAllows($planKey, $feature)) return;
    sendResponse([
        'error' => $label . ' is not included in your ' . geoloPlanName($planKey)
            . ' plan. Upgrade your plan to use it.',
        'plan' => geoloPlanKey($planKey),
        'upgrade' => true
    ], 402);
}

/**
 * Billing lifecycle — what happens when a paid plan ends.
 *
 * There is no scheduler on the free deployment, so the sweep runs lazily from
 * requireAuth() and throttles itself to once an hour, in place of cron.
 */

// How long a lapsed plan keeps working before it drops to Free. A payment that is
// a day or two late should not lock a team out on the morning its plan is due.
function geoloPlanGraceDays() {
    return 3;
}

// Days before expiry that a renewal reminder goes out. Largest first.
function geoloPlanReminderDays() {
    return [7, 3, 1];
}

// Free is the floor of the ladder, so it never lapses; Test is a non-expiring smoke-test
// tier. Everything else is paid and carries an expiry that the owner console or a payment
// webhook keeps pushing out.
function geoloPlanHasExpiry($planKey) {
    $key = geoloPlanKey($planKey);
    return $key !== 'free' && $key !== 'test';
}

// How many months a single payment may buy. A company picks any whole number of
// months from 1 to this cap (website/index.html mirrors it for display).
function geoloPlanMonthCap() {
    return 60;
}

// Clamps a requested number of months into the allowed range.
function geoloPlanMonths($months) {
    $months = (int)$months;
    if ($months < 1) return 1;
    return $months > geoloPlanMonthCap() ? geoloPlanMonthCap() : $months;
}

function geoloOrgBilling($db, $organizationId) {
    $stmt = $db->prepare("SELECT id, name, contact_email, plan, plan_name, plan_expires_at, plan_reminder_sent, is_active
        FROM organizations WHERE id = ? LIMIT 1");
    $stmt->execute([(int)$organizationId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Who hears about a renewal: the organization's contact address first, then each
// active admin. Duplicates are dropped and the list is capped.
function geoloOrgBillingRecipients($db, $organizationId, $contactEmail = '') {
    $emails = [];
    if (trim((string)$contactEmail) !== '') $emails[] = trim((string)$contactEmail);
    try {
        $stmt = $db->prepare("SELECT email FROM admins WHERE organization_id = ? AND COALESCE(is_active, 1) = 1 AND privilege <> 'super_admin' ORDER BY id ASC");
        $stmt->execute([(int)$organizationId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $email) {
            $emails[] = trim((string)$email);
        }
    } catch (Exception $e) {}
    $unique = [];
    foreach ($emails as $email) {
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !in_array($email, $unique, true)) {
            $unique[] = $email;
        }
    }
    return array_slice($unique, 0, 5);
}

// Where a plan stands right now. An empty expiry means it never lapses.
function geoloPlanStatus($expiresAt) {
    if (empty($expiresAt)) {
        return ['expires_at' => null, 'days_left' => null, 'expired' => false, 'in_grace' => false];
    }
    $expires = strtotime((string)$expiresAt);
    if (!$expires) {
        return ['expires_at' => null, 'days_left' => null, 'expired' => false, 'in_grace' => false];
    }
    $expired = $expires < time();
    $graceEnds = $expires + (geoloPlanGraceDays() * 86400);
    return [
        'expires_at' => date('Y-m-d H:i:s', $expires),
        'days_left' => max(1, (int)ceil(($expires - time()) / 86400)),
        'expired' => $expired,
        'in_grace' => $expired && time() < $graceEnds
    ];
}

// Puts an organization on a plan with a fresh expiry and clears old reminders.
// A null expiry means the plan does not lapse (Free, or a plan granted by hand).
function geoloSetOrgPlan($db, $organizationId, $planKey, $expiresAt = null) {
    $planKey = geoloPlanKey($planKey);
    $stmt = $db->prepare("UPDATE organizations SET plan = ?, plan_name = ?, plan_expires_at = ?, plan_reminder_sent = NULL WHERE id = ?");
    $stmt->execute([$planKey, geoloPlanName($planKey), $expiresAt ?: null, (int)$organizationId]);
}

// Extends a plan by whole months, counting from whichever is later: now, or the
// day the current period ends — so renewing early never loses paid time.
function geoloRenewOrgPlan($db, $organizationId, $planKey, $months = 1) {
    $months = max(1, (int)$months);
    $billing = geoloOrgBilling($db, $organizationId);
    $base = time();
    if ($billing && !empty($billing['plan_expires_at'])) {
        $current = strtotime((string)$billing['plan_expires_at']);
        if ($current && $current > $base) $base = $current;
    }
    $expires = date('Y-m-d H:i:s', strtotime("+{$months} month", $base));
    geoloSetOrgPlan($db, $organizationId, $planKey, $expires);
    return $expires;
}

function geoloMarkPlanReminder($db, $organizationId, array $sent) {
    $db->prepare("UPDATE organizations SET plan_reminder_sent = ? WHERE id = ?")
        ->execute([implode(',', $sent), (int)$organizationId]);
}

function geoloPlanEmailBody($organizationName, $heading, array $lines) {
    $name = htmlspecialchars((string)$organizationName, ENT_QUOTES);
    $paragraphs = '';
    foreach ($lines as $line) {
        $paragraphs .= '<p style="margin:0 0 12px;color:#334155;font-size:15px;line-height:1.6">' . $line . '</p>';
    }
    return '<div style="font-family:Arial,Helvetica,sans-serif;background:#f1f5f9;padding:24px">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:14px;padding:24px">'
        . '<h2 style="margin:0 0 16px;color:#065f46;font-size:19px">' . $heading . '</h2>'
        . $paragraphs
        . '<p style="margin:20px 0 0;color:#64748b;font-size:13px">Geo-Lo — trusted attendance for ' . $name . '</p>'
        . '</div></div>';
}

// Sends one renewal message to everyone who should hear about it. A send failure is
// logged by geoloSendMail and never blocks the sweep.
function geoloSendPlanEmail($db, array $org, $subject, $heading, array $lines) {
    $recipients = geoloOrgBillingRecipients($db, (int)$org['id'], (string)($org['contact_email'] ?? ''));
    $html = geoloPlanEmailBody($org['name'] ?? 'your organization', $heading, $lines);
    foreach ($recipients as $email) {
        geoloSendMail($email, $subject, $html);
    }
    return count($recipients);
}

// Once an hour is often enough for day-granularity reminders. The marker lives in
// schema_meta, which already exists, so the sweep needs no table of its own.
function geoloPlanSweepDue($db, $seconds = 3600) {
    try {
        $stmt = $db->prepare("SELECT meta_value FROM schema_meta WHERE meta_key = 'plan_sweep_at'");
        $stmt->execute();
        $last = (int)($stmt->fetchColumn() ?: 0);
        if ($last > 0 && (time() - $last) < $seconds) return false;
        $db->prepare("INSERT INTO schema_meta (meta_key, meta_value) VALUES ('plan_sweep_at', ?)
            ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)")->execute([time()]);
    } catch (Exception $e) {
        // Marker unavailable — run anyway rather than skip reminders entirely.
        return true;
    }
    return true;
}

// Drops an organization to Free after its grace period has run out. Nothing is
// deleted: the records stay, only new workers, sites and admins past the Free
// limits stop being allowed.
function geoloDowngradePlan($db, array $org, $planKey) {
    $fromName = geoloPlanName($planKey);
    $stmt = $db->prepare("UPDATE organizations SET plan = 'free', plan_name = ?, plan_expires_at = NULL, plan_reminder_sent = NULL WHERE id = ?");
    $stmt->execute([geoloPlanName('free'), (int)$org['id']]);

    writeAudit($db, ['role' => 'system'], 'downgrade', 'organization', (int)$org['id'], [
        'from_plan' => geoloPlanKey($planKey),
        'to_plan' => 'free',
        'reason' => 'plan_expired',
        'organization_id' => (int)$org['id']
    ]);

    geoloSendPlanEmail($db, $org, 'Your Geo-Lo plan has moved to Free', 'Your plan moved to the Free plan', [
        'Your <strong>' . htmlspecialchars($fromName, ENT_QUOTES) . '</strong> plan ended and the grace period is over, so this organization is now on the <strong>Free</strong> plan.',
        'Nothing was deleted — your workers, sites and attendance history are all still here.',
        'Renew at any time and your previous plan is restored immediately.'
    ]);
}

// Reminds organizations whose plan is running out, and downgrades the ones whose
// grace period has passed. Safe to call on every request; it throttles itself to once
// an hour. Pass $force = true to run it immediately ignoring the throttle — that is what
// the Geo-Lo owner's "send reminders" button uses, so an organization whose own traffic
// never triggered a check (a dormant account) still gets its mail.
function geoloSweepPlans($db, $force = false) {
    $summary = ['checked' => 0, 'reminders' => 0, 'lapsed' => 0, 'downgraded' => 0];
    if (!$db) return $summary;
    static $ran = false;
    if ($ran && !$force) return $summary;
    $ran = true;
    if (!$force && !geoloPlanSweepDue($db)) return $summary;

    // The same hourly tick keeps the public-holiday cache fresh (no scheduler on the
    // free deployment). Enforcement reads only the cache, never the network.
    geoloRefreshHolidaysIfStale($db);

    try {
        $rows = $db->query("SELECT id, name, contact_email, plan, plan_name, plan_expires_at, plan_reminder_sent
            FROM organizations WHERE plan_expires_at IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return $summary;
    }

    foreach ($rows as $org) {
        $planKey = geoloPlanKey($org['plan']);
        if ($planKey === 'free') continue; // nothing to lapse on a free plan
        $expires = strtotime((string)$org['plan_expires_at']);
        if (!$expires) continue;
        $summary['checked']++;

        $sent = array_values(array_filter(array_map('trim', explode(',', (string)$org['plan_reminder_sent'])), 'strlen'));
        $status = geoloPlanStatus($org['plan_expires_at']);
        $planName = geoloPlanName($planKey);
        $endsOn = date('j M Y', $expires);

        if (!$status['expired']) {
            // Send only the most urgent reminder that has not gone out yet, so a sweep
            // that first runs late does not fire three emails at once.
            $stamp = null;
            foreach (geoloPlanReminderDays() as $threshold) {
                if ($status['days_left'] <= $threshold) $stamp = (string)$threshold;
            }
            if ($stamp !== null && !in_array($stamp, $sent, true)) {
                geoloSendPlanEmail($db, $org, "Your Geo-Lo plan renews in {$status['days_left']} day(s)",
                    'Time to renew ' . $planName, [
                        'Your <strong>' . htmlspecialchars($planName, ENT_QUOTES) . '</strong> plan ends on <strong>' . $endsOn . '</strong>.',
                        'Renew before then to keep your plan and everything in it. If it lapses it stays active for a '
                            . geoloPlanGraceDays() . '-day grace period, then the organization moves to the Free plan.'
                    ]);
                $sent[] = $stamp;
                geoloMarkPlanReminder($db, (int)$org['id'], $sent);
                $summary['reminders']++;
            }
            continue;
        }

        if ($status['in_grace']) {
            if (!in_array('lapsed', $sent, true)) {
                geoloSendPlanEmail($db, $org, 'Your Geo-Lo plan has lapsed',
                    'Your plan is in its grace period', [
                        'Your <strong>' . htmlspecialchars($planName, ENT_QUOTES) . '</strong> plan ended on <strong>' . $endsOn . '</strong>.',
                        'Everything still works for ' . geoloPlanGraceDays() . ' more days. Renew now to avoid dropping to the Free plan.'
                    ]);
                $sent[] = 'lapsed';
                geoloMarkPlanReminder($db, (int)$org['id'], $sent);
                $summary['lapsed']++;
            }
            continue;
        }

        geoloDowngradePlan($db, $org, $planKey);
        $summary['downgraded']++;
    }
    return $summary;
}
