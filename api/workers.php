<?php
require_once 'config.php';
require_once 'auth_lib.php';
require_once 'face_lib.php';

$database = new Database();
$db = $database->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

try {
    switch ($method) {
        case 'GET':
            $session = requireAuth($db, ['admin', 'worker']);
            if ($session['role'] === 'worker') {
                $stmt = $db->prepare("SELECT id, employee_id, name, email, phone, shift_id FROM workers WHERE id = ? AND COALESCE(is_active, 1) = 1");
                $stmt->execute([$session['user_id']]);
                $me = $stmt->fetch(PDO::FETCH_ASSOC);
                sendResponse($me ? [$me] : []);
            }
            $session = requireOrgAdmin($db);
            $stmt = $db->prepare("SELECT w.id, w.employee_id, w.name, w.email, w.phone, w.is_active, w.created_at, w.shift_id, w.device_bound, w.require_face, w.assigned_location_id, s.name AS shift_name, l.name AS location_name,
                    EXISTS(SELECT 1 FROM worker_faces f WHERE f.worker_id = w.id AND f.descriptor IS NOT NULL) AS has_face
                FROM workers w
                LEFT JOIN shifts s ON s.id = w.shift_id
                LEFT JOIN locations l ON l.id = w.assigned_location_id
                WHERE COALESCE(w.is_active, 1) = 1 AND w.organization_id = ?
                ORDER BY w.name");
            $stmt->execute([orgId($session)]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$row) {
                $row['has_face'] = (int)$row['has_face'] === 1;
            }
            unset($row);
            sendResponse($rows);

        case 'POST':
            $session = requireOrgAdmin($db);
            $oid = orgId($session);
            $data = getJsonInput();
            if (!isset($data['employee_id'], $data['name'], $data['email'], $data['pin'], $data['password'])) {
                sendResponse(["error" => "Missing required fields"], 400);
            }
            $dup = $db->prepare("SELECT id FROM workers WHERE organization_id = ? AND employee_id = ? LIMIT 1");
            $dup->execute([$oid, $data['employee_id']]);
            if ($dup->fetch()) sendResponse(["error" => "Employee ID already exists in this organization"], 409);
            // Email is unique per organization, not platform-wide, so another company
            // may legitimately register the same address for its own worker.
            $emailDup = $db->prepare("SELECT id FROM workers WHERE organization_id = ? AND email = ? LIMIT 1");
            $emailDup->execute([$oid, $data['email']]);
            if ($emailDup->fetch()) sendResponse(["error" => "This email is already used by a worker in this organization"], 409);
            $shiftId = $data['shift_id'] ?? null;
            if ($shiftId) assertOrgRow($db, 'shifts', $shiftId, $oid, 'Shift');
            // A worker belongs to exactly one work location. When the organization runs
            // several sites, the admin picks the worker's site at registration so their
            // check-in is only accepted there; leaving it empty falls back to the default.
            $assignedLocationId = $data['assigned_location_id'] ?? null;
            if ($assignedLocationId) assertOrgRow($db, 'locations', $assignedLocationId, $oid, 'Location');
            // The plan caps how many active workers the organization may hold.
            assertPlanCapacity($db, $session, 'workers', 'worker');
            $stmt = $db->prepare("INSERT INTO workers (employee_id, name, email, phone, pin_hash, password_hash, shift_id, assigned_location_id, require_face, organization_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $data['employee_id'],
                $data['name'],
                $data['email'],
                $data['phone'] ?? null,
                password_hash($data['pin'], PASSWORD_DEFAULT),
                password_hash($data['password'], PASSWORD_DEFAULT),
                $shiftId,
                $assignedLocationId ?: null,
                !empty($data['require_face']) ? 1 : 0,
                $oid
            ]);
            writeAudit($db, $session, 'create', 'worker', (int)$db->lastInsertId(), ['email' => $data['email']]);
            sendResponse(["message" => "Worker registered successfully"], 201);

        case 'PUT':
            $session = requireOrgAdmin($db);
            $oid = orgId($session);
            $data = getJsonInput();
            if (!isset($data['id'])) sendResponse(["error" => "Worker ID required"], 400);
            assertOrgRow($db, 'workers', $data['id'], $oid, 'Worker');

            if (!empty($data['reset_device'])) {
                $db->prepare("UPDATE workers SET device_fingerprint = NULL, device_bound = 0 WHERE id = ? AND organization_id = ?")->execute([$data['id'], $oid]);
                writeAudit($db, $session, 'reset_device', 'worker', (int)$data['id']);
                sendResponse(["message" => "Device binding reset"]);
            }

            $fields = [];
            $values = [];
            foreach (['name' => 'name', 'email' => 'email', 'phone' => 'phone'] as $key => $col) {
                if (isset($data[$key])) { $fields[] = "$col = ?"; $values[] = $data[$key]; }
            }
            if (isset($data['pin'])) { $fields[] = "pin_hash = ?"; $values[] = password_hash($data['pin'], PASSWORD_DEFAULT); }
            if (isset($data['password'])) { $fields[] = "password_hash = ?"; $values[] = password_hash($data['password'], PASSWORD_DEFAULT); }
            if (isset($data['shift_id'])) {
                if ($data['shift_id']) assertOrgRow($db, 'shifts', $data['shift_id'], $oid, 'Shift');
                $fields[] = "shift_id = ?";
                $values[] = $data['shift_id'] ?: null;
            }
            if (array_key_exists('assigned_location_id', $data)) {
                if ($data['assigned_location_id']) assertOrgRow($db, 'locations', $data['assigned_location_id'], $oid, 'Location');
                $fields[] = "assigned_location_id = ?";
                $values[] = $data['assigned_location_id'] ?: null;
            }
            if (isset($data['require_face'])) { $fields[] = "require_face = ?"; $values[] = $data['require_face'] ? 1 : 0; }
            if (empty($fields)) sendResponse(["message" => "No fields to update"]);
            $values[] = $data['id'];
            $values[] = $oid;
            $db->prepare("UPDATE workers SET " . implode(', ', $fields) . " WHERE id = ? AND organization_id = ?")->execute($values);
            writeAudit($db, $session, 'update', 'worker', (int)$data['id']);
            sendResponse(["message" => "Worker updated successfully"]);

        case 'DELETE':
            $session = requireOrgAdmin($db);
            $data = getJsonInput();
            if (!isset($data['id'])) sendResponse(["error" => "Worker ID required"], 400);
            assertOrgRow($db, 'workers', $data['id'], orgId($session), 'Worker');
            $db->prepare("UPDATE workers SET is_active = 0 WHERE id = ? AND organization_id = ?")->execute([$data['id'], orgId($session)]);
            writeAudit($db, $session, 'delete', 'worker', (int)$data['id']);
            sendResponse(["message" => "Worker deleted successfully"]);

        default:
            sendResponse(["error" => "Method not allowed"], 405);
    }
} catch (Exception $e) {
    sendResponse(["error" => $e->getMessage()], 500);
}
