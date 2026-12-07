<?php
/**
 * Geo-Lo — Paystack webhook.
 *
 * Paystack calls this endpoint when a transaction settles. It is the only way a plan
 * gets renewed without the owner touching the console, so two things matter:
 *
 *   1. The request really came from Paystack. The body is signed with HMAC-SHA512 using
 *      the secret key; verifying it means nobody can extend a plan by posting here.
 *   2. A retried delivery cannot extend a plan twice. Paystack retries until it gets a
 *      2xx, so each reference is recorded once in payment_events and repeats are dropped.
 *
 * Configure the URL (https://<host>/api/paystack_webhook.php) in the Paystack dashboard
 * under Settings > API Keys & Webhooks.
 */
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth_lib.php'; // also pulls in plans.php

// The signature is computed over the exact bytes Paystack sent, so read the raw body
// before anything can touch it.
$body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';
$secret = trim((string)(getenv('PAYSTACK_SECRET_KEY') ?: ''));

if ($secret === '') {
    error_log('paystack_webhook: PAYSTACK_SECRET_KEY is not set — the webhook is disabled');
    sendResponse(['error' => 'Webhook is not configured'], 500);
}

if ($signature === '' || !hash_equals(hash_hmac('sha512', (string)$body, $secret), (string)$signature)) {
    sendResponse(['error' => 'Invalid signature'], 401);
}

$payload = json_decode((string)$body, true);
if (!is_array($payload)) {
    sendResponse(['error' => 'Invalid payload'], 400);
}

$event = (string)($payload['event'] ?? '');
$data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
$reference = trim((string)($data['reference'] ?? ''));

// Paystack may send metadata as an object or as a JSON string depending on the channel.
$meta = $data['metadata'] ?? [];
if (is_string($meta)) {
    $decoded = json_decode($meta, true);
    $meta = is_array($decoded) ? $decoded : [];
}
if (!is_array($meta)) $meta = [];

$database = new Database();
$db = $database->getConnection();

// ---- Work out which organization this payment belongs to -------------------------
// Renewals carry organization_id in the metadata. A payment that came from the website's
// "Get Started" form is matched through its onboarding request, whose plan already started
// when the owner registered the organization — so that one is recorded, never re-granted.
$orgId = (int)($meta['organization_id'] ?? 0);
$signupPayment = false;

if (!$orgId && $reference !== '' && tableExists($db, 'onboarding_requests')) {
    $stmt = $db->prepare("SELECT organization_id FROM onboarding_requests WHERE paystack_ref = ? LIMIT 1");
    $stmt->execute([$reference]);
    $matched = (int)($stmt->fetchColumn() ?: 0);
    if ($matched) {
        $orgId = $matched;
        $signupPayment = true;
    }
}

if (!$orgId && trim((string)($meta['organization'] ?? '')) !== '') {
    $stmt = $db->prepare("SELECT id FROM organizations WHERE name = ? LIMIT 2");
    $stmt->execute([trim((string)$meta['organization'])]);
    $matches = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($matches) === 1) $orgId = (int)$matches[0];
}

// ---- Record the event, once ------------------------------------------------------
// A blank reference cannot be de-duplicated, so such events are processed as-is.
if ($reference !== '') {
    $stmt = $db->prepare("INSERT IGNORE INTO payment_events
        (provider, event_type, reference, organization_id, amount, currency, payload)
        VALUES ('paystack', ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $event,
        $reference,
        $orgId ?: null,
        ((float)($data['amount'] ?? 0)) / 100,
        (string)($data['currency'] ?? 'GHS'),
        json_encode($data)
    ]);
    if ($stmt->rowCount() === 0) {
        // Already seen this reference — acknowledge so Paystack stops retrying.
        sendResponse(['status' => 'success', 'message' => 'Already recorded']);
    }
}

// ---- Extend the plan on a successful charge --------------------------------------
if ($event !== 'charge.success' || !$orgId || $signupPayment) {
    sendResponse(['status' => 'success']);
}

$org = geoloOrgBilling($db, $orgId);
if (!$org) {
    sendResponse(['status' => 'success', 'message' => 'Organization not found']);
}

// Which plan did they pay for? Trust the metadata first, then the plan already on the
// account, and fall back to Pro only when neither says anything useful.
$paidPlans = ['pro', 'ultra', 'test'];
$metaPlan = strtolower(trim((string)($meta['plan'] ?? '')));
if (in_array($metaPlan, $paidPlans, true)) {
    $planKey = $metaPlan;
} elseif (geoloPlanHasExpiry($org['plan'] ?? 'free')) {
    $planKey = geoloPlanKey($org['plan']);
} else {
    $planKey = 'pro';
}

// A non-expiring plan (Test) is granted outright; a paid plan gets a fresh expiry.
if (geoloPlanHasExpiry($planKey)) {
    $expires = geoloRenewOrgPlan($db, $orgId, $planKey, geoloPlanMonths($meta['months'] ?? 1));
} else {
    geoloSetOrgPlan($db, $orgId, $planKey, null);
    $expires = null;
}

writeAudit($db, ['role' => 'system'], 'renew', 'organization', $orgId, [
    'plan' => $planKey,
    'plan_expires_at' => $expires,
    'payment_reference' => $reference,
    'months' => geoloPlanMonths($meta['months'] ?? 1),
    'amount' => ((float)($data['amount'] ?? 0)) / 100,
    'currency' => (string)($data['currency'] ?? 'GHS'),
    'organization_id' => $orgId
]);

$validity = $expires
    ? 'Your ' . geoloPlanName($planKey) . ' plan now runs until ' . date('j M Y', strtotime($expires)) . '.'
    : 'Your ' . geoloPlanName($planKey) . ' plan is active with no expiry.';

geoloSendPlanEmail($db, $org, 'Your Geo-Lo plan has been renewed', 'Payment received — your plan is renewed', [
    'We received your payment of ' . (string)($data['currency'] ?? 'GHS') . ' '
        . number_format(((float)($data['amount'] ?? 0)) / 100, 2) . '.',
    $validity,
    'Thank you for using Geo-Lo.'
]);

sendResponse(['status' => 'success', 'reference' => $reference, 'expires_at' => $expires]);
