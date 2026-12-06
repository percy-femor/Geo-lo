<?php
require_once 'config.php';
require_once 'auth_lib.php';
require_once 'plans.php';

$database = new Database();
$db = $database->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

function slugifyOrgName($name) {
    $slug = strtolower(trim($name));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    return $slug !== '' ? substr($slug, 0, 80) : 'organization';
}

function uniqueOrgSlug($db, $base, $exceptId = null) {
    $slug = $base;
    $n = 2;
    while (true) {
        $sql = "SELECT id FROM organizations WHERE slug = ?";
        $params = [$slug];
        if ($exceptId) {
            $sql .= " AND id <> ?";
            $params[] = $exceptId;
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        if (!$stmt->fetch()) return $slug;
        $slug = substr($base, 0, 70) . '-' . $n;
        $n++;
    }
}

// Billing plans live in plans.php, which both this console and the API enforce from.

function emailTaken($db, $email, $exceptAdminId = null) {
    if (strtolower(trim($email)) === 'boss@geo-lo') {
        return 'This email is reserved for the Geo-Lo owner';
    }
    $stmt = $db->prepare("SELECT id FROM workers WHERE email = ? LIMIT 1");
    $stmt->execute([$email]);
    if ($stmt->fetch()) return 'This email belongs to a worker account';

    $sql = "SELECT id FROM admins WHERE email = ?";
    $params = [$email];
    if ($exceptAdminId) {
        $sql .= " AND id <> ?";
        $params[] = $exceptAdminId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetch()) return 'An admin with this email already exists';
    return null;
}

function revokeAdminSessions($db, $adminId, $keepTokenHash = null) {
    if ($keepTokenHash) {
        $stmt = $db->prepare("DELETE FROM sessions WHERE role = 'admin' AND user_id = ? AND token_hash <> ?");
        $stmt->execute([$adminId, $keepTokenHash]);
        return;
    }
    $stmt = $db->prepare("DELETE FROM sessions WHERE role = 'admin' AND user_id = ?");
    $stmt->execute([$adminId]);
}

function seedOrgShift($db, $orgId) {
    $stmt = $db->prepare("INSERT INTO shifts (name, start_time, end_time, work_days, late_grace_minutes, overtime_after_minutes, break_minutes, organization_id)
        VALUES ('Standard day', '08:00:00', '17:00:00', '1,2,3,4,5', 10, 0, 60, ?)");
    $stmt->execute([$orgId]);
}

function createOrgAdminAccount($db, $session, $orgId, $name, $email, $password) {
    // The organization's plan decides how many admins it may hold.
    assertOrgPlanCapacity($db, $orgId, 'admins', 'admin');
    $taken = emailTaken($db, $email);
    if ($taken) sendResponse(["error" => $taken], 409);
    if (strlen($password) < 8) sendResponse(["error" => "Password must be at least 8 characters"], 400);
    // The password is set by whoever creates the account, so the admin must
    // choose their own on first sign-in.
    $stmt = $db->prepare("INSERT INTO admins (name, email, password_hash, privilege, organization_id, must_change_password, is_active) VALUES (?, ?, ?, 'admin', ?, 1, 1)");
    $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $orgId]);
    $id = (int)$db->lastInsertId();
    writeAudit($db, $session, 'create', 'admin', $id, ['email' => $email, 'organization_id' => $orgId]);
    return $id;
}

try {
    $session = requireSuperAdmin($db);

    if ($method === 'GET') {
        $type = $_GET['type'] ?? 'overview';

        if ($type === 'overview') {
            $orgs = (int)$db->query("SELECT COUNT(*) FROM organizations")->fetchColumn();
            $orgsActive = (int)$db->query("SELECT COUNT(*) FROM organizations WHERE COALESCE(is_active, 1) = 1")->fetchColumn();
            $orgAdmins = (int)$db->query("SELECT COUNT(*) FROM admins WHERE privilege <> 'super_admin' AND COALESCE(is_active, 1) = 1")->fetchColumn();
            $workersActive = (int)$db->query("SELECT COUNT(*) FROM workers WHERE COALESCE(is_active, 1) = 1")->fetchColumn();
            $sessions = (int)$db->query("SELECT COUNT(*) FROM sessions WHERE expires_at > NOW()")->fetchColumn();
            $onSite = (int)$db->query("SELECT COUNT(*) FROM attendance WHERE check_out IS NULL")->fetchColumn();
            $failedToday = tableExists($db, 'punch_attempts')
                ? (int)$db->query("SELECT COUNT(*) FROM punch_attempts WHERE success = 0 AND DATE(created_at) = CURDATE()")->fetchColumn()
                : 0;

            $recentOrgs = $db->query("SELECT id, name, is_active, created_at FROM organizations ORDER BY created_at DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
            $recentAudit = decorateAuditRows($db, $db->query("SELECT * FROM audit_log ORDER BY created_at DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC));

            sendResponse([
                'counts' => [
                    'organizations' => $orgs,
                    'organizations_active' => $orgsActive,
                    'org_admins' => $orgAdmins,
                    'workers_active' => $workersActive,
                    'sessions_active' => $sessions,
                    'on_site' => $onSite,
                    'failed_punches_today' => $failedToday
                ],
                'recent_organizations' => $recentOrgs,
                'recent_audit' => $recentAudit,
                'you' => ['id' => (int)$session['user_id'], 'privilege' => 'super_admin']
            ]);
        }

        if ($type === 'organizations') {
            // Alongside the counts, surface the company's primary admin so the owner can
            // see and fix the name that its login requires.
            $primaryAdmin = "(SELECT a.%s FROM admins a WHERE a.organization_id = o.id AND a.privilege <> 'super_admin' ORDER BY COALESCE(a.is_active,1) DESC, a.id ASC LIMIT 1)";
            $stmt = $db->query("SELECT o.*,
                (SELECT COUNT(*) FROM admins a WHERE a.organization_id = o.id AND COALESCE(a.is_active,1)=1) AS admin_count,
                (SELECT COUNT(*) FROM workers w WHERE w.organization_id = o.id AND COALESCE(w.is_active,1)=1) AS worker_count,
                (SELECT COUNT(*) FROM locations l WHERE l.organization_id = o.id) AS location_count,
                " . sprintf($primaryAdmin, 'id') . " AS admin_id,
                " . sprintf($primaryAdmin, 'name') . " AS admin_name,
                " . sprintf($primaryAdmin, 'email') . " AS admin_email
                FROM organizations o ORDER BY o.name");
            // `SELECT o.*` already brings plan_expires_at along; add the derived picture so
            // the console can flag a plan that is running out, in grace, or already lapsed.
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $index => $row) {
                $status = geoloPlanStatus($row['plan_expires_at'] ?? null);
                $rows[$index]['plan_expires_at'] = $status['expires_at'];
                $rows[$index]['plan_days_left'] = $status['days_left'];
                $rows[$index]['plan_expired'] = $status['expired'];
                $rows[$index]['plan_in_grace'] = $status['in_grace'];
            }
            sendResponse($rows);
        }

        if ($type === 'admins') {
            $orgFilter = isset($_GET['organization_id']) ? (int)$_GET['organization_id'] : 0;
            $sql = "SELECT a.id, a.name, a.email, a.privilege, a.is_active, a.created_at, a.organization_id, o.name AS organization_name,
                (SELECT MAX(s.last_seen) FROM sessions s WHERE s.role = 'admin' AND s.user_id = a.id) AS last_seen
                FROM admins a LEFT JOIN organizations o ON o.id = a.organization_id
                WHERE a.privilege <> 'super_admin'";
            $params = [];
            if ($orgFilter) {
                $sql .= " AND a.organization_id = ?";
                $params[] = $orgFilter;
            }
            $sql .= " ORDER BY o.name, a.name";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            sendResponse($stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        if ($type === 'sessions') {
            $stmt = $db->query("SELECT s.id, s.role, s.user_id, s.device_fingerprint, s.expires_at, s.last_seen, s.created_at,
                CASE WHEN s.role = 'admin' THEN ad.name WHEN s.role = 'worker' THEN w.name ELSE NULL END AS user_name,
                CASE WHEN s.role = 'admin' THEN ad.email WHEN s.role = 'worker' THEN w.email ELSE NULL END AS user_email,
                CASE WHEN s.role = 'admin' THEN ad.privilege ELSE NULL END AS privilege,
                CASE WHEN s.role = 'admin' THEN o.name WHEN s.role = 'worker' THEN wo.name ELSE NULL END AS organization_name
                FROM sessions s
                LEFT JOIN admins ad ON s.role = 'admin' AND ad.id = s.user_id
                LEFT JOIN organizations o ON s.role = 'admin' AND o.id = ad.organization_id
                LEFT JOIN workers w ON s.role = 'worker' AND w.id = s.user_id
                LEFT JOIN organizations wo ON s.role = 'worker' AND wo.id = w.organization_id
                WHERE s.expires_at > NOW()
                ORDER BY s.last_seen DESC, s.created_at DESC");
            sendResponse($stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        if ($type === 'workers') {
            $stmt = $db->query("SELECT w.id, w.employee_id, w.name, w.email, w.phone, w.is_active, w.created_at,
                w.device_bound, w.require_face, s.name AS shift_name, o.name AS organization_name, o.id AS organization_id,
                (SELECT COUNT(*) FROM attendance a WHERE a.worker_id = w.id) AS punch_count
                FROM workers w
                LEFT JOIN shifts s ON s.id = w.shift_id
                LEFT JOIN organizations o ON o.id = w.organization_id
                ORDER BY o.name, w.name");
            sendResponse($stmt->fetchAll(PDO::FETCH_ASSOC));
        }

        if ($type === 'audit') {
            $limit = min(500, max(20, (int)($_GET['limit'] ?? 200)));
            $action = trim($_GET['action'] ?? '');
            $entity = trim($_GET['entity'] ?? '');
            $sql = "SELECT * FROM audit_log WHERE 1=1";
            $params = [];
            if ($action !== '') {
                $sql .= " AND action LIKE ?";
                $params[] = '%' . $action . '%';
            }
            if ($entity !== '') {
                $sql .= " AND entity = ?";
                $params[] = $entity;
            }
            $sql .= " ORDER BY created_at DESC LIMIT " . $limit;
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            sendResponse(decorateAuditRows($db, $stmt->fetchAll(PDO::FETCH_ASSOC)));
        }

        if ($type === 'security') {
            $failedToday = 0;
            $failedWeek = 0;
            $attempts = [];
            if (tableExists($db, 'punch_attempts')) {
                $failedToday = (int)$db->query("SELECT COUNT(*) FROM punch_attempts WHERE success = 0 AND DATE(created_at) = CURDATE()")->fetchColumn();
                $failedWeek = (int)$db->query("SELECT COUNT(*) FROM punch_attempts WHERE success = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
                $attempts = $db->query("SELECT p.*, w.name AS worker_name, w.employee_id, o.name AS organization_name
                    FROM punch_attempts p
                    LEFT JOIN workers w ON w.id = p.worker_id
                    LEFT JOIN organizations o ON o.id = w.organization_id
                    ORDER BY p.created_at DESC LIMIT 150")->fetchAll(PDO::FETCH_ASSOC);
            }
            $bound = (int)$db->query("SELECT COUNT(*) FROM workers WHERE COALESCE(device_bound, 0) = 1 AND COALESCE(is_active, 1) = 1")->fetchColumn();
            $faceRequired = columnExists($db, 'workers', 'require_face')
                ? (int)$db->query("SELECT COUNT(*) FROM workers WHERE COALESCE(require_face, 0) = 1 AND COALESCE(is_active, 1) = 1")->fetchColumn()
                : 0;
            sendResponse([
                'failed_today' => $failedToday,
                'failed_week' => $failedWeek,
                'device_bound_workers' => $bound,
                'face_required_workers' => $faceRequired,
                'attempts' => $attempts
            ]);
        }

        if ($type === 'onboarding_requests') {
            if (!tableExists($db, 'onboarding_requests')) {
                sendResponse(['requests' => [], 'counts' => ['total' => 0, 'pending' => 0, 'registered' => 0]]);
            }
            $rows = $db->query("SELECT r.*, o.name AS registered_organization_name
                FROM onboarding_requests r
                LEFT JOIN organizations o ON o.id = r.organization_id
                ORDER BY r.created_at DESC, r.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);

            $pending = 0;
            $registered = 0;
            foreach ($rows as $index => $row) {
                $isRegistered = !empty($row['organization_id']);
                if ($isRegistered) {
                    $registered++;
                } elseif ($row['status'] === 'new') {
                    $pending++;
                }
                $rows[$index]['plan_name'] = $row['plan_name'] ?: (geoloPlans()[$row['plan']] ?? 'Free');
            }
            sendResponse([
                'requests' => $rows,
                'counts' => ['total' => count($rows), 'pending' => $pending, 'registered' => $registered]
            ]);
        }

        sendResponse(["error" => "Unknown resource"], 400);
    }

    $data = getJsonInput() ?: [];
    $action = $data['action'] ?? '';

    if ($method === 'POST') {
        if ($action === 'create_organization') {
            $plans = geoloPlans();

            // A company that filled in the website's "Get Started" form supplies
            // its own details and the plan it paid for; the owner only confirms.
            $requestId = (int)($data['onboarding_request_id'] ?? 0);
            $request = null;
            if ($requestId) {
                if (!tableExists($db, 'onboarding_requests')) {
                    sendResponse(["error" => "Onboarding requests are not available in this database"], 400);
                }
                $stmt = $db->prepare("SELECT * FROM onboarding_requests WHERE id = ?");
                $stmt->execute([$requestId]);
                $request = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$request) sendResponse(["error" => "Onboarding request not found"], 404);
                if (!empty($request['organization_id'])) {
                    sendResponse(["error" => "This onboarding request is already registered to an organization"], 409);
                }
            }

            $name = trim($data['name'] ?? '');
            if ($name === '') $name = trim((string)($request['organization'] ?? ''));
            if ($name === '') sendResponse(["error" => "Organization name is required"], 400);

            $contactEmail = trim($data['contact_email'] ?? '') ?: trim((string)($request['contact_email'] ?? ''));
            $phone = trim($data['phone'] ?? '') ?: trim((string)($request['phone'] ?? ''));
            $notes = trim($data['notes'] ?? '') ?: trim((string)($request['description'] ?? ''));

            // The plan always comes from the request; it is never trusted from the browser.
            $planKey = null;
            if ($request) {
                $planKey = isset($plans[$request['plan']]) ? (string)$request['plan'] : 'free';
            } elseif (isset($data['plan']) && isset($plans[strtolower((string)$data['plan'])])) {
                $planKey = strtolower((string)$data['plan']);
            }

            // Validate the admin account before anything is written, so a taken email
            // cannot leave an organization behind with no admin.
            $adminName = trim($data['admin_name'] ?? '') ?: trim((string)($request['admin_name'] ?? ''));
            $adminEmail = trim($data['admin_email'] ?? '') ?: trim((string)($request['admin_email'] ?? ''));
            $adminPassword = $data['admin_password'] ?? '';
            $wantsAdmin = $adminName !== '' && $adminEmail !== '' && $adminPassword !== '';
            if ($wantsAdmin) {
                if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                    sendResponse(["error" => "Enter a valid admin email"], 400);
                }
                $taken = emailTaken($db, $adminEmail);
                if ($taken) sendResponse(["error" => $taken], 409);
                if (strlen($adminPassword) < 8) {
                    sendResponse(["error" => "Password must be at least 8 characters"], 400);
                }
            } elseif ($adminName !== '' || $adminEmail !== '' || $adminPassword !== '') {
                // A half-filled admin would create an organization nobody can sign in to.
                sendResponse(["error" => "To create the first admin, fill in the admin name, email, and password — or leave all three blank and add the admin later."], 400);
            }

            $slug = uniqueOrgSlug($db, slugifyOrgName($name));
            $stmt = $db->prepare("INSERT INTO organizations (name, slug, contact_email, phone, notes, plan, plan_name, onboarding_request_id, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $stmt->execute([
                $name,
                $slug,
                $contactEmail ?: null,
                $phone ?: null,
                $notes ?: null,
                $planKey,
                $planKey ? $plans[$planKey] : null,
                $request ? (int)$request['id'] : null
            ]);
            $orgId = (int)$db->lastInsertId();
            seedOrgShift($db, $orgId);

            // A paid plan starts with the number of months the company paid for; a Free
            // (or unset) plan never lapses.
            if ($planKey && geoloPlanHasExpiry($planKey)) {
                $months = geoloPlanMonths($request['plan_months'] ?? $data['plan_months'] ?? 1);
                geoloRenewOrgPlan($db, $orgId, $planKey, $months);
            }

            if ($request) {
                $db->prepare("UPDATE onboarding_requests SET status = 'onboarded', organization_id = ? WHERE id = ?")
                    ->execute([$orgId, (int)$request['id']]);
            }

            $adminId = null;
            if ($wantsAdmin) {
                $adminId = createOrgAdminAccount($db, $session, $orgId, $adminName, $adminEmail, $adminPassword);
            }
            writeAudit($db, $session, 'create', 'organization', $orgId, [
                'name' => $name,
                'plan' => $planKey,
                'onboarding_request_id' => $request ? (int)$request['id'] : null,
                'organization_id' => $orgId
            ]);
            sendResponse([
                "message" => $request ? "Organization registered from the onboarding request" : "Organization hooked onto Geo-Lo",
                "id" => $orgId,
                "plan" => $planKey,
                "plan_name" => $planKey ? $plans[$planKey] : null,
                "admin_id" => $adminId
            ], 201);
        }

        if ($action === 'create_admin') {
            $orgId = (int)($data['organization_id'] ?? 0);
            $name = trim($data['name'] ?? '');
            $email = trim($data['email'] ?? '');
            $password = $data['password'] ?? '';
            if (!$orgId || $name === '' || $email === '' || $password === '') {
                sendResponse(["error" => "Organization, name, email, and password are required"], 400);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                sendResponse(["error" => "Enter a valid email address"], 400);
            }
            $org = $db->prepare("SELECT id FROM organizations WHERE id = ?");
            $org->execute([$orgId]);
            if (!$org->fetch()) sendResponse(["error" => "Organization not found"], 404);
            $id = createOrgAdminAccount($db, $session, $orgId, $name, $email, $password);
            sendResponse(["message" => "Organization admin created", "id" => $id], 201);
        }

        sendResponse(["error" => "Unsupported action"], 400);
    }

    if ($method === 'PUT') {
        if ($action === 'update_organization') {
            $id = (int)($data['id'] ?? 0);
            if (!$id) sendResponse(["error" => "Organization ID required"], 400);
            $org = geoloOrgBilling($db, $id);
            if (!$org) sendResponse(["error" => "Organization not found"], 404);
            $fields = [];
            $values = [];
            $details = [];
            if (isset($data['name'])) {
                $name = trim($data['name']);
                if ($name === '') sendResponse(["error" => "Name cannot be empty"], 400);
                $fields[] = "name = ?";
                $values[] = $name;
                $details['name'] = $name;
            }
            foreach (['contact_email', 'phone', 'notes'] as $field) {
                if (isset($data[$field])) {
                    $fields[] = "$field = ?";
                    $values[] = trim((string)$data[$field]) ?: null;
                    $details[$field] = $data[$field];
                }
            }
            // The owner moves an organization between plans and/or renews it. The plan
            // choice, its display name, the expiry and pending reminders all move together,
            // so this goes through plans.php rather than the generic field update below —
            // except for `renew_months`, which extends the paid period it already has.
            $planChoice = array_key_exists('plan', $data) && trim((string)$data['plan']) !== '';
            $renewMonths = max(0, min(60, (int)($data['renew_months'] ?? 0)));
            if ($planChoice || $renewMonths > 0) {
                $planKey = $planChoice ? geoloPlanKey($data['plan']) : geoloPlanKey($org['plan'] ?? 'free');
                if (geoloPlanHasExpiry($planKey)) {
                    // Renewing counts from whichever is later: now, or the day the paid
                    // period already ends, so an early renewal never loses paid time.
                    $months = $renewMonths > 0 ? $renewMonths : 1;
                    $details['plan_expires_at'] = geoloRenewOrgPlan($db, $id, $planKey, $months);
                    if ($renewMonths > 0) $details['renewed_months'] = $renewMonths;
                } else {
                    geoloSetOrgPlan($db, $id, $planKey, null);
                    $details['plan_expires_at'] = null;
                }
                $details['plan'] = $planKey;
            }
            if (isset($data['is_active'])) {
                $active = !empty($data['is_active']) ? 1 : 0;
                $fields[] = "is_active = ?";
                $values[] = $active;
                $details['is_active'] = $active;
                if ($active === 0) {
                    $admins = $db->prepare("SELECT id FROM admins WHERE organization_id = ?");
                    $admins->execute([$id]);
                    foreach ($admins as $row) {
                        revokeAdminSessions($db, $row['id']);
                    }
                    $workers = $db->prepare("SELECT id FROM workers WHERE organization_id = ?");
                    $workers->execute([$id]);
                    $workerIds = $workers->fetchAll(PDO::FETCH_COLUMN);
                    if ($workerIds) {
                        $in = implode(',', array_map('intval', $workerIds));
                        $db->exec("DELETE FROM sessions WHERE role = 'worker' AND user_id IN ($in)");
                    }
                }
            }
            // The organization's admin signs in with the admin name, so the owner can add
            // or fix it here. This only runs when the edit modal actually sends admin fields.
            $adminName = trim((string)($data['admin_name'] ?? ''));
            $adminEmail = trim((string)($data['admin_email'] ?? ''));
            $adminPassword = (string)($data['admin_password'] ?? '');
            $adminId = (int)($data['admin_id'] ?? 0);
            $adminTouched = array_key_exists('admin_name', $data) || array_key_exists('admin_email', $data) || $adminPassword !== '';
            if ($adminTouched) {
                if ($adminId) {
                    $stmt = $db->prepare("SELECT * FROM admins WHERE id = ? AND organization_id = ?");
                    $stmt->execute([$adminId, $id]);
                    $admin = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$admin) sendResponse(["error" => "Organization admin not found"], 404);
                    if (normalizeAdminPrivilege($admin['privilege'] ?? 'admin') === 'super_admin') {
                        sendResponse(["error" => "Geo-Lo owner accounts are not managed here"], 400);
                    }
                    $adminFields = [];
                    $adminValues = [];
                    if ($adminName !== '' && $adminName !== $admin['name']) {
                        $adminFields[] = "name = ?";
                        $adminValues[] = $adminName;
                    }
                    if ($adminEmail !== '' && strcasecmp($adminEmail, (string)$admin['email']) !== 0) {
                        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                            sendResponse(["error" => "Enter a valid admin email"], 400);
                        }
                        $taken = emailTaken($db, $adminEmail, $adminId);
                        if ($taken) sendResponse(["error" => $taken], 409);
                        $adminFields[] = "email = ?";
                        $adminValues[] = $adminEmail;
                    }
                    if ($adminPassword !== '') {
                        if (strlen($adminPassword) < 8) {
                            sendResponse(["error" => "Password must be at least 8 characters"], 400);
                        }
                        $adminFields[] = "password_hash = ?";
                        $adminValues[] = password_hash($adminPassword, PASSWORD_DEFAULT);
                    }
                    if ($adminFields) {
                        $adminValues[] = $adminId;
                        $db->prepare("UPDATE admins SET " . implode(', ', $adminFields) . " WHERE id = ?")->execute($adminValues);
                        if ($adminPassword !== '') revokeAdminSessions($db, $adminId);
                        $details['admin'] = ['id' => $adminId, 'name' => $adminName !== '' ? $adminName : $admin['name']];
                    }
                } elseif ($adminName !== '' && $adminEmail !== '') {
                    // The organization was hooked without an admin; create one now so its
                    // people can actually sign in.
                    if ($adminPassword === '') {
                        sendResponse(["error" => "Set a password for the new admin"], 400);
                    }
                    $details['admin_id'] = createOrgAdminAccount($db, $session, $id, $adminName, $adminEmail, $adminPassword);
                } elseif ($adminName !== '' || $adminEmail !== '' || $adminPassword !== '') {
                    sendResponse(["error" => "Enter the admin name and email to create the account"], 400);
                }
            }

            // A plan change or renewal already wrote to the database above, so any detail
            // at all means there was something to do.
            if (!$fields && !$details) {
                sendResponse(["message" => "No fields to update"]);
            }
            if ($fields) {
                $values[] = $id;
                $db->prepare("UPDATE organizations SET " . implode(', ', $fields) . " WHERE id = ?")->execute($values);
            }
            $details['organization_id'] = $id;
            writeAudit($db, $session, 'update', 'organization', $id, $details);
            sendResponse(["message" => "Organization updated"]);
        }

        if ($action === 'update_admin') {
            $id = (int)($data['id'] ?? 0);
            if (!$id) sendResponse(["error" => "Admin ID required"], 400);
            $stmt = $db->prepare("SELECT * FROM admins WHERE id = ?");
            $stmt->execute([$id]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target) sendResponse(["error" => "Admin not found"], 404);
            if (normalizeAdminPrivilege($target['privilege'] ?? 'admin') === 'super_admin') {
                sendResponse(["error" => "Geo-Lo owner accounts are not managed here"], 400);
            }

            $fields = [];
            $values = [];
            $details = [];
            if (isset($data['name'])) {
                $name = trim($data['name']);
                if ($name === '') sendResponse(["error" => "Name cannot be empty"], 400);
                $fields[] = "name = ?";
                $values[] = $name;
                $details['name'] = $name;
            }
            if (isset($data['email'])) {
                $email = trim($data['email']);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    sendResponse(["error" => "Enter a valid email address"], 400);
                }
                $taken = emailTaken($db, $email, $id);
                if ($taken) sendResponse(["error" => $taken], 409);
                $fields[] = "email = ?";
                $values[] = $email;
                $details['email'] = $email;
            }
            if (!empty($data['password'])) {
                if (strlen($data['password']) < 8) {
                    sendResponse(["error" => "Password must be at least 8 characters"], 400);
                }
                $fields[] = "password_hash = ?";
                $values[] = password_hash($data['password'], PASSWORD_DEFAULT);
                $details['password'] = 'reset';
            }
            if (isset($data['organization_id'])) {
                $orgId = (int)$data['organization_id'];
                $org = $db->prepare("SELECT id FROM organizations WHERE id = ?");
                $org->execute([$orgId]);
                if (!$org->fetch()) sendResponse(["error" => "Organization not found"], 404);
                $fields[] = "organization_id = ?";
                $values[] = $orgId;
                $details['organization_id'] = $orgId;
            }
            if (isset($data['is_active'])) {
                $active = !empty($data['is_active']) ? 1 : 0;
                $fields[] = "is_active = ?";
                $values[] = $active;
                $details['is_active'] = $active;
                if ($active === 0) revokeAdminSessions($db, $id);
            }
            if (!$fields) sendResponse(["message" => "No fields to update"]);
            $values[] = $id;
            $db->prepare("UPDATE admins SET " . implode(', ', $fields) . " WHERE id = ?")->execute($values);
            if (!empty($data['password'])) {
                revokeAdminSessions($db, $id);
            }
            if (empty($details['organization_id']) && !empty($target['organization_id'])) {
                $details['organization_id'] = (int)$target['organization_id'];
            }
            writeAudit($db, $session, 'update', 'admin', $id, $details);
            sendResponse(["message" => "Organization admin updated"]);
        }

        if ($action === 'restore_worker') {
            $id = (int)($data['id'] ?? 0);
            if (!$id) sendResponse(["error" => "Worker ID required"], 400);
            $db->prepare("UPDATE workers SET is_active = 1 WHERE id = ?")->execute([$id]);
            writeAudit($db, $session, 'restore', 'worker', $id, ['organization_id' => workerOrganizationId($db, $id)]);
            sendResponse(["message" => "Worker restored"]);
        }

        if ($action === 'deactivate_worker') {
            $id = (int)($data['id'] ?? 0);
            if (!$id) sendResponse(["error" => "Worker ID required"], 400);
            $db->prepare("UPDATE workers SET is_active = 0 WHERE id = ?")->execute([$id]);
            $db->prepare("DELETE FROM sessions WHERE role = 'worker' AND user_id = ?")->execute([$id]);
            writeAudit($db, $session, 'delete', 'worker', $id, ['organization_id' => workerOrganizationId($db, $id)]);
            sendResponse(["message" => "Worker deactivated"]);
        }

        sendResponse(["error" => "Unsupported action"], 400);
    }

    if ($method === 'DELETE') {
        if ($action === 'delete_organization') {
            $id = (int)($data['id'] ?? 0);
            if (!$id) sendResponse(["error" => "Organization ID required"], 400);

            $stmt = $db->prepare("SELECT id, name FROM organizations WHERE id = ?");
            $stmt->execute([$id]);
            $org = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$org) sendResponse(["error" => "Organization not found"], 404);

            $workerIds = $db->prepare("SELECT id FROM workers WHERE organization_id = ?");
            $workerIds->execute([$id]);
            $workers = array_map('intval', $workerIds->fetchAll(PDO::FETCH_COLUMN));

            $adminIds = $db->prepare("SELECT id FROM admins WHERE organization_id = ?");
            $adminIds->execute([$id]);
            $admins = array_map('intval', $adminIds->fetchAll(PDO::FETCH_COLUMN));

            $locationIds = $db->prepare("SELECT id FROM locations WHERE organization_id = ?");
            $locationIds->execute([$id]);
            $locations = array_map('intval', $locationIds->fetchAll(PDO::FETCH_COLUMN));

            $shiftIds = $db->prepare("SELECT id FROM shifts WHERE organization_id = ?");
            $shiftIds->execute([$id]);
            $shifts = array_map('intval', $shiftIds->fetchAll(PDO::FETCH_COLUMN));

            $workerIn = $workers ? implode(',', $workers) : '';
            $adminIn = $admins ? implode(',', $admins) : '';
            $locationIn = $locations ? implode(',', $locations) : '';
            $shiftIn = $shifts ? implode(',', $shifts) : '';

            $db->beginTransaction();
            try {
                // Attendance references locations without cascade, so clear it first.
                if ($workerIn && $locationIn) {
                    $db->exec("DELETE FROM attendance WHERE worker_id IN ($workerIn) OR location_id IN ($locationIn)");
                } elseif ($workerIn) {
                    $db->exec("DELETE FROM attendance WHERE worker_id IN ($workerIn)");
                } elseif ($locationIn) {
                    $db->exec("DELETE FROM attendance WHERE location_id IN ($locationIn)");
                }

                $alertConds = ["organization_id = $id"];
                if ($workerIn) $alertConds[] = "worker_id IN ($workerIn)";
                $db->exec("DELETE FROM alerts WHERE " . implode(' OR ', $alertConds));

                if ($workerIn) {
                    if (tableExists($db, 'punch_attempts')) {
                        $db->exec("DELETE FROM punch_attempts WHERE worker_id IN ($workerIn)");
                    }
                    if (tableExists($db, 'worker_faces')) {
                        $db->exec("DELETE FROM worker_faces WHERE worker_id IN ($workerIn)");
                    }
                    if (tableExists($db, 'password_resets')) {
                        $db->exec("DELETE FROM password_resets WHERE worker_id IN ($workerIn)");
                    }
                }

                $sessionConds = [];
                if ($workerIn) $sessionConds[] = "(role = 'worker' AND user_id IN ($workerIn))";
                if ($adminIn) $sessionConds[] = "(role = 'admin' AND user_id IN ($adminIn))";
                if ($sessionConds) {
                    $db->exec("DELETE FROM sessions WHERE " . implode(' OR ', $sessionConds));
                }

                $db->exec("DELETE FROM workers WHERE organization_id = $id");
                // Clear dangling references held by workers of other organizations.
                if ($locationIn) {
                    $db->exec("UPDATE workers SET assigned_location_id = NULL WHERE assigned_location_id IN ($locationIn)");
                }
                if ($shiftIn) {
                    $db->exec("UPDATE workers SET shift_id = NULL WHERE shift_id IN ($shiftIn)");
                }
                $db->exec("DELETE FROM locations WHERE organization_id = $id");
                $db->exec("DELETE FROM shifts WHERE organization_id = $id");
                $db->exec("DELETE FROM admins WHERE organization_id = $id");
                $db->exec("DELETE FROM audit_log WHERE organization_id = $id");
                $db->exec("DELETE FROM organizations WHERE id = $id");

                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                throw $e;
            }

            writeAudit($db, $session, 'delete', 'organization', $org['id'], [
                'name' => $org['name'],
                'workers_removed' => count($workers),
                'admins_removed' => count($admins),
                'locations_removed' => count($locations)
            ]);
            sendResponse([
                "message" => "Organization deleted",
                "deleted" => [
                    "workers" => count($workers),
                    "admins" => count($admins),
                    "locations" => count($locations)
                ]
            ]);
        }

        if ($action === 'revoke_session') {
            $id = (int)($data['id'] ?? 0);
            if (!$id) sendResponse(["error" => "Session ID required"], 400);
            $stmt = $db->prepare("SELECT id, role, user_id FROM sessions WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) sendResponse(["error" => "Session not found"], 404);
            $db->prepare("DELETE FROM sessions WHERE id = ?")->execute([$id]);
            writeAudit($db, $session, 'revoke_session', $row['role'], (int)$row['user_id'], ['session_id' => $id]);
            sendResponse(["message" => "Session revoked"]);
        }

        if ($action === 'run_plan_sweep') {
            // The owner runs the billing check by hand. The automatic sweep rides on an
            // authenticated request, so a dormant organization would otherwise never get
            // its renewal reminder; this covers exactly those. Reminders already sent are
            // remembered, so running it cannot double up on an active organization.
            $summary = geoloSweepPlans($db, true);
            writeAudit($db, $session, 'update', 'organization', null, ['action' => 'run_plan_sweep'] + $summary);
            $parts = [];
            if ($summary['reminders']) $parts[] = $summary['reminders'] . ' renewal reminder(s) sent';
            if ($summary['lapsed']) $parts[] = $summary['lapsed'] . ' lapse notice(s) sent';
            if ($summary['downgraded']) $parts[] = $summary['downgraded'] . ' organization(s) moved to Free';
            sendResponse([
                'message' => $parts
                    ? implode(', ', $parts) . '.'
                    : 'No plan reminders were due — nothing to send.',
                'summary' => $summary
            ]);
        }

        sendResponse(["error" => "Unsupported action"], 400);
    }

    sendResponse(["error" => "Method not allowed"], 405);
} catch (Exception $e) {
    sendResponse(["error" => $e->getMessage()], 500);
}
