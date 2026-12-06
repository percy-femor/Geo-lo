<?php
require_once 'config.php';
require_once 'auth_lib.php';

$database = new Database();
$db = $database->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

function locationsWithPolygon(array $rows) {
    foreach ($rows as &$row) {
        $row['polygon'] = decodeLocationPolygon($row['polygon'] ?? null);
    }
    return $rows;
}

try {
    switch ($method) {
        case 'GET':
            $session = requireAuth($db, ['admin', 'worker']);
            if ($session['role'] === 'worker') {
                $oid = workerOrganizationId($db, $session['user_id']);
                // A worker checks in at exactly one site, so the app only receives their
                // assigned location — keeping the client geofence in step with the server
                // (attendance.php). Falls back to the organization's default site.
                $stmt = $db->prepare("SELECT assigned_location_id FROM workers WHERE id = ?");
                $stmt->execute([$session['user_id']]);
                $assignedId = (int)($stmt->fetchColumn() ?: 0);
                $rows = [];
                if ($assignedId) {
                    $sel = $db->prepare("SELECT * FROM locations WHERE id = ? AND organization_id <=> ? AND is_active = 1");
                    $sel->execute([$assignedId, $oid]);
                    $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
                }
                if (!$rows) {
                    $sel = $db->prepare("SELECT * FROM locations WHERE organization_id <=> ? AND is_active = 1 AND is_default = 1 ORDER BY id LIMIT 1");
                    $sel->execute([$oid]);
                    $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
                }
                sendResponse(locationsWithPolygon($rows));
            }
            $session = requireOrgAdmin($db);
            $stmt = $db->prepare("SELECT * FROM locations WHERE organization_id = ? ORDER BY is_default DESC, name ASC");
            $stmt->execute([orgId($session)]);
            sendResponse(locationsWithPolygon($stmt->fetchAll(PDO::FETCH_ASSOC)));

        case 'POST':
            $session = requireOrgAdmin($db);
            $oid = orgId($session);
            $data = getJsonInput();
            if (empty($data['name'])) sendResponse(["error" => "Missing required field: name"], 400);

            $polygon = array_key_exists('polygon', $data) ? normalizeLocationPolygon($data['polygon']) : null;
            if ($polygon === false) {
                sendResponse(["error" => "A workspace geofence needs at least 4 distinct points that outline a real area."], 400);
            }

            $latitude = $data['latitude'] ?? null;
            $longitude = $data['longitude'] ?? null;
            if ($polygon) {
                $center = polygonCentroid($polygon);
                if ($latitude === null || $latitude === '') $latitude = $center['lat'];
                if ($longitude === null || $longitude === '') $longitude = $center['lng'];
            }
            if ($latitude === null || $longitude === null || $latitude === '' || $longitude === '' || !is_numeric($latitude) || !is_numeric($longitude)) {
                sendResponse(["error" => "Missing required field: latitude"], 400);
            }

            // The plan caps how many work sites the organization may hold.
            assertPlanCapacity($db, $session, 'sites', 'work site');
            if (!empty($data['is_default'])) {
                $db->prepare("UPDATE locations SET is_default = 0 WHERE organization_id = ?")->execute([$oid]);
            }
            $stmt = $db->prepare("INSERT INTO locations (name, latitude, longitude, radius_meters, polygon, is_default, organization_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $data['name'],
                $latitude,
                $longitude,
                $data['radius_meters'] ?? 100,
                $polygon ? json_encode($polygon) : null,
                $data['is_default'] ?? false,
                $oid
            ]);
            writeAudit($db, $session, 'create', 'location', (int)$db->lastInsertId(), $data);
            sendResponse(["message" => "Location added successfully"], 201);

        case 'PUT':
            $session = requireOrgAdmin($db);
            $oid = orgId($session);
            $data = getJsonInput();
            if (!isset($data['id'])) sendResponse(["error" => "Location ID required"], 400);
            assertOrgRow($db, 'locations', $data['id'], $oid, 'Location');
            if (!empty($data['is_default'])) {
                $db->prepare("UPDATE locations SET is_default = 0 WHERE organization_id = ?")->execute([$oid]);
            }
            $fields = [];
            $values = [];
            foreach (['name', 'latitude', 'longitude', 'radius_meters', 'is_default'] as $field) {
                if (isset($data[$field])) { $fields[] = "$field = ?"; $values[] = $data[$field]; }
            }
            if (array_key_exists('polygon', $data)) {
                $polygon = normalizeLocationPolygon($data['polygon']);
                if ($polygon === false) {
                    sendResponse(["error" => "A workspace geofence needs at least 4 distinct points that outline a real area."], 400);
                }
                $fields[] = "polygon = ?";
                $values[] = $polygon ? json_encode($polygon) : null;
                if ($polygon && (!isset($data['latitude']) || !isset($data['longitude']))) {
                    $center = polygonCentroid($polygon);
                    if (!isset($data['latitude'])) { $fields[] = "latitude = ?"; $values[] = $center['lat']; }
                    if (!isset($data['longitude'])) { $fields[] = "longitude = ?"; $values[] = $center['lng']; }
                }
            }
            if (empty($fields)) sendResponse(["message" => "No fields to update"]);
            $values[] = $data['id'];
            $values[] = $oid;
            $db->prepare("UPDATE locations SET " . implode(', ', $fields) . " WHERE id = ? AND organization_id = ?")->execute($values);
            writeAudit($db, $session, 'update', 'location', (int)$data['id']);
            sendResponse(["message" => "Location updated successfully"]);

        case 'DELETE':
            $session = requireOrgAdmin($db);
            $oid = orgId($session);
            $data = getJsonInput();
            if (!isset($data['id'])) sendResponse(["error" => "Location ID required"], 400);
            assertOrgRow($db, 'locations', $data['id'], $oid, 'Location');
            $stmt = $db->prepare("SELECT is_default FROM locations WHERE id = ? AND organization_id = ?");
            $stmt->execute([$data['id'], $oid]);
            $location = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($location && $location['is_default']) {
                sendResponse(["error" => "Cannot delete the default location"], 400);
            }
            $stmt = $db->prepare("SELECT COUNT(*) as cnt FROM attendance WHERE location_id = ?");
            $stmt->execute([$data['id']]);
            $ref = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($ref && intval($ref['cnt']) > 0) {
                sendResponse(["error" => "Cannot delete location with existing attendance records"], 400);
            }
            $db->prepare("DELETE FROM locations WHERE id = ? AND organization_id = ?")->execute([$data['id'], $oid]);
            writeAudit($db, $session, 'delete', 'location', (int)$data['id']);
            sendResponse(["message" => "Location deleted successfully"]);

        default:
            sendResponse(["error" => "Method not allowed"], 405);
    }
} catch (Exception $e) {
    sendResponse(["error" => $e->getMessage()], 500);
}
