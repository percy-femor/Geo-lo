<?php
require_once 'config.php';
require_once 'auth_lib.php';
require_once 'face_lib.php';

$database = new Database();
$db = $database->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET') {
        $session = requireAuth($db);
        if ($session['role'] === 'admin') {
            $session = attachAdminContext($db, $session);
            $admin = $session['admin'];
            if ($session['privilege'] !== 'super_admin') {
                if (empty($session['organization_id'])) {
                    sendResponse(["error" => "This account is not linked to an organization"], 403);
                }
                if ((int)$session['organization_active'] !== 1) {
                    sendResponse(["error" => "This organization is suspended. Contact Geo-Lo."], 403);
                }
            }
            $user = publicAdminUser($admin);
            sendResponse(["role" => "admin", "privilege" => $user['privilege'], "user" => $user]);
        }
        $stmt = $db->prepare("SELECT w.id, w.employee_id, w.name, w.email, w.phone, w.shift_id, w.require_face, w.device_bound, s.name AS shift_name, s.start_time, s.end_time
            FROM workers w LEFT JOIN shifts s ON s.id = w.shift_id
            WHERE w.id = ? AND COALESCE(w.is_active, 1) = 1");
        $stmt->execute([$session['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) sendResponse(["error" => "Worker not found"], 401);
        $user['has_face'] = workerHasFace($db, $user['id']);
        sendResponse(["role" => "worker", "user" => $user]);
    }

    if ($method === 'POST') {
        $data = getJsonInput() ?: [];
        if (($data['action'] ?? '') === 'logout') {
            destroySession($db, getRequestToken());
            sendResponse(["message" => "Logged out"]);
        }

        $role = $data['role'] ?? 'worker';
        $fingerprint = $data['device_fingerprint'] ?? null;

        if ($role === 'admin') {
            $console = $data['console'] ?? '';

            if ($console === 'org') {
                // Organization admins sign in with their organization, their own name and
                // their password. The organization is resolved first, then the name.
                $orgInput = trim((string)($data['organization'] ?? ''));
                $nameInput = trim((string)($data['name'] ?? ''));
                $password = (string)($data['password'] ?? '');
                if ($orgInput === '' || $nameInput === '' || $password === '') {
                    sendResponse(["error" => "Organization, name and password required"], 400);
                }
                $adminIdentifier = strtolower($orgInput . '|' . $nameInput);
                assertLoginAllowed($db, 'admin', $adminIdentifier);

                $orgStmt = $db->prepare("SELECT id, is_active FROM organizations WHERE LOWER(name) = LOWER(?) OR LOWER(slug) = LOWER(?) LIMIT 1");
                $orgStmt->execute([$orgInput, $orgInput]);
                $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
                if (!$org) {
                    recordLoginFailure($db, 'admin', $adminIdentifier);
                    sendResponse(["error" => "Invalid organization, name or password"], 401);
                }
                if ((int)$org['is_active'] !== 1) {
                    sendResponse(["error" => "This organization is suspended. Contact Geo-Lo."], 403);
                }
                // Admin names are not unique, so match every same-named admin in the
                // organization and let the password decide which account signs in.
                $stmt = $db->prepare("SELECT a.id, a.name, a.email, a.password_hash, a.privilege, a.organization_id, a.must_change_password, o.name AS organization_name, o.is_active AS organization_active, o.plan AS organization_plan, o.plan_name AS organization_plan_name, o.plan_expires_at AS organization_plan_expires_at
                    FROM admins a LEFT JOIN organizations o ON o.id = a.organization_id
                    WHERE a.organization_id = ? AND LOWER(a.name) = LOWER(?) AND COALESCE(a.is_active, 1) = 1 AND a.privilege <> 'super_admin'");
                $stmt->execute([$org['id'], $nameInput]);
                $admin = null;
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
                    if (password_verify($password, $candidate['password_hash'])) {
                        $admin = $candidate;
                        break;
                    }
                }
                if (!$admin) {
                    recordLoginFailure($db, 'admin', $adminIdentifier);
                    sendResponse(["error" => "Invalid organization, name or password"], 401);
                }
                clearLoginFailures($db, 'admin', $adminIdentifier);
            } else {
                // The Geo-Lo owner (console: super) and any legacy caller: email + password.
                if (empty($data['email']) || empty($data['password'])) {
                    sendResponse(["error" => "Email and password required"], 400);
                }
                $adminIdentifier = strtolower(trim((string)$data['email']));
                assertLoginAllowed($db, 'admin', $adminIdentifier);
                $stmt = $db->prepare("SELECT id FROM workers WHERE email = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
                $stmt->execute([$data['email']]);
                if ($stmt->fetch()) {
                    sendResponse(["error" => "This is a worker account. Use the worker login."], 403);
                }
                $stmt = $db->prepare("SELECT a.id, a.name, a.email, a.password_hash, a.privilege, a.organization_id, a.must_change_password, o.name AS organization_name, o.is_active AS organization_active, o.plan AS organization_plan, o.plan_name AS organization_plan_name, o.plan_expires_at AS organization_plan_expires_at
                    FROM admins a LEFT JOIN organizations o ON o.id = a.organization_id
                    WHERE LOWER(a.email) = LOWER(?) AND COALESCE(a.is_active, 1) = 1");
                $stmt->execute([$data['email']]);
                $admin = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$admin || !password_verify($data['password'], $admin['password_hash'])) {
                    recordLoginFailure($db, 'admin', $adminIdentifier);
                    sendResponse(["error" => "Invalid admin credentials"], 401);
                }
                clearLoginFailures($db, 'admin', $adminIdentifier);
            }

            $privilege = normalizeAdminPrivilege($admin['privilege'] ?? 'admin');
            if ($console === 'super' && $privilege !== 'super_admin') {
                sendResponse(["error" => "This is an organization admin account. Use the organization login."], 403);
            }
            if ($console === 'org' && $privilege === 'super_admin') {
                sendResponse(["error" => "Geo-Lo owner accounts sign in on the owner login page."], 403);
            }
            if ($privilege !== 'super_admin') {
                if (empty($admin['organization_id'])) {
                    sendResponse(["error" => "This account is not linked to an organization"], 403);
                }
                if ((int)$admin['organization_active'] !== 1) {
                    sendResponse(["error" => "This organization is suspended. Contact Geo-Lo."], 403);
                }
            }
            $user = publicAdminUser($admin);
            $token = createSession($db, 'admin', $admin['id'], $fingerprint);
            writeAudit($db, ['role' => 'admin', 'user_id' => $admin['id'], 'organization_id' => $user['organization_id']], 'login', 'admin', $admin['id'], ['privilege' => $privilege]);
            sendResponse([
                "token" => $token,
                "role" => "admin",
                "privilege" => $privilege,
                "user" => $user
            ]);
        }

        if (empty($data['email']) || empty($data['pin'])) {
            sendResponse(["error" => "Organization, email and PIN required"], 400);
        }
        $workerIdentifier = strtolower(trim((string)$data['email']));
        assertLoginAllowed($db, 'worker', $workerIdentifier);
        $orgInput = trim((string)($data['organization'] ?? ''));
        if ($orgInput === '') {
            sendResponse(["error" => "Enter your organization name"], 400);
        }
        // The organization is part of the worker's credentials and is resolved first:
        // worker emails are unique per organization rather than globally, so the typed
        // name decides which account is being signed into on a shared device.
        $orgStmt = $db->prepare("SELECT id, is_active FROM organizations WHERE LOWER(name) = LOWER(?) OR LOWER(slug) = LOWER(?) LIMIT 1");
        $orgStmt->execute([$orgInput, $orgInput]);
        $org = $orgStmt->fetch(PDO::FETCH_ASSOC);
        if (!$org) {
            sendResponse(["error" => "No organization matches that name"], 401);
        }
        if ((int)$org['is_active'] !== 1) {
            sendResponse(["error" => "This organization is suspended. Contact your admin."], 403);
        }
        $stmt = $db->prepare("SELECT id, employee_id, name, email, pin_hash, device_fingerprint, device_bound, organization_id FROM workers WHERE email = ? AND organization_id = ? AND COALESCE(is_active, 1) = 1 LIMIT 1");
        $stmt->execute([$data['email'], $org['id']]);
        $worker = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$worker || empty($worker['pin_hash']) || !password_verify($data['pin'], $worker['pin_hash'])) {
            recordLoginFailure($db, 'worker', $workerIdentifier);
            sendResponse(["error" => "Invalid credentials"], 401);
        }
        clearLoginFailures($db, 'worker', $workerIdentifier);
        if ((int)$worker['device_bound'] === 1 && !empty($worker['device_fingerprint']) && $fingerprint && $worker['device_fingerprint'] !== $fingerprint) {
            sendResponse(["error" => "This account is bound to another device. Ask an admin to reset it."], 403);
        }

        // Credentials are all a worker login needs. The face is confirmed at check-in and
        // check-out instead of here, so the session is created now and the device is
        // claimed for this worker on the first sign-in (later logins must match it).
        if ($fingerprint && (int)$worker['device_bound'] === 0) {
            $db->prepare("UPDATE workers SET device_fingerprint = ?, device_bound = 1 WHERE id = ? AND COALESCE(device_bound, 0) = 0")
                ->execute([$fingerprint, $worker['id']]);
        }
        $hasFace = workerHasFace($db, $worker['id']);
        $token = createSession($db, 'worker', $worker['id'], $fingerprint);
        writeAudit($db, ['role' => 'worker', 'user_id' => $worker['id'], 'organization_id' => $worker['organization_id'] ?: null], 'login', 'worker', $worker['id'], []);
        $user = [
            "id" => $worker['id'],
            "employee_id" => $worker['employee_id'],
            "name" => $worker['name'],
            "email" => $worker['email'],
            "has_face" => $hasFace
        ];
        sendResponse([
            "token" => $token,
            "role" => "worker",
            "id" => $worker['id'],
            "employee_id" => $worker['employee_id'],
            "name" => $worker['name'],
            "email" => $worker['email'],
            "has_face" => $hasFace,
            "user" => $user
        ]);
    }

    if ($method === 'PUT') {
        $session = requireAuth($db);
        $data = getJsonInput() ?: [];
        if (($data['action'] ?? '') !== 'password') {
            sendResponse(["error" => "Unsupported action"], 400);
        }
        $current = $data['current_password'] ?? '';
        $next = $data['new_password'] ?? '';
        if (!$next || strlen($next) < 8) {
            sendResponse(["error" => "A new password of at least 8 characters is required"], 400);
        }
        if ($session['role'] === 'admin') {
            $stmt = $db->prepare("SELECT password_hash, must_change_password FROM admins WHERE id = ?");
            $stmt->execute([$session['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                sendResponse(["error" => "Admin not found"], 401);
            }
            // An account still carrying an issued/default password may set its own
            // without re-typing it; everyone else must confirm the current one.
            if (empty($row['must_change_password'])) {
                if (!$current || !password_verify($current, $row['password_hash'])) {
                    sendResponse(["error" => "Current password is incorrect"], 401);
                }
            }
            $db->prepare("UPDATE admins SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?")
                ->execute([password_hash($next, PASSWORD_DEFAULT), $session['user_id']]);
            sendResponse(["message" => "Password updated"]);
        }
        sendResponse(["error" => "Workers should use PIN reset"], 400);
    }

    sendResponse(["error" => "Method not allowed"], 405);
} catch (Exception $e) {
    // Never hand internal exception text to a client in production: it can expose SQL,
    // paths and table names. Log it instead.
    if (!isProductionEnvironment()) {
        sendResponse(["error" => $e->getMessage()], 500);
    }
    error_log('auth.php: ' . $e->getMessage());
    sendResponse(["error" => "Something went wrong. Please try again."], 500);
}
