<?php
require_once 'config.php';
require_once 'auth_lib.php';
require_once 'work_rules.php';

$database = new Database();
$db = $database->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

// A date the organization is closed on: breaks, holidays, off-season. Stored as
// inclusive ranges, so a one-day holiday has start_date == end_date.
function validClosureDate($value) {
    $value = trim((string)$value);
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

try {
    if ($method === 'GET') {
        $session = requireOrgAdmin($db);
        $holidays = array_map(function ($h) {
            return ['name' => $h['name'], 'date' => $h['holiday_date']];
        }, publicHolidays($db));
        sendResponse([
            'closures' => orgClosures($db, orgId($session)),
            'holidays' => $holidays
        ]);
    }

    if ($method === 'POST') {
        $session = requireOrgAdmin($db);
        $data = getJsonInput();
        $name = trim((string)($data['name'] ?? ''));
        $start = validClosureDate($data['start_date'] ?? '');
        $end = validClosureDate($data['end_date'] ?? ($data['start_date'] ?? ''));
        if ($name === '' || !$start || !$end) {
            sendResponse(["error" => "A name, start date and end date are required"], 400);
        }
        if ($end < $start) {
            sendResponse(["error" => "The end date cannot be before the start date"], 400);
        }
        $stmt = $db->prepare("INSERT INTO org_closures (organization_id, name, start_date, end_date) VALUES (?, ?, ?, ?)");
        $stmt->execute([orgId($session), $name, $start, $end]);
        $id = (int)$db->lastInsertId();
        writeAudit($db, $session, 'create', 'org_closure', $id, ['name' => $name, 'start_date' => $start, 'end_date' => $end]);
        sendResponse(["message" => "Closure added", "id" => $id], 201);
    }

    if ($method === 'PUT') {
        $session = requireOrgAdmin($db);
        $data = getJsonInput();
        if (empty($data['id'])) sendResponse(["error" => "Closure ID required"], 400);
        assertOrgRow($db, 'org_closures', $data['id'], orgId($session), 'Closure');

        $cur = $db->prepare("SELECT name, start_date, end_date FROM org_closures WHERE id = ? AND organization_id = ?");
        $cur->execute([$data['id'], orgId($session)]);
        $current = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$current) sendResponse(["error" => "Closure not found"], 404);

        $name = isset($data['name']) ? trim((string)$data['name']) : $current['name'];
        if ($name === '') sendResponse(["error" => "Name cannot be empty"], 400);
        $start = isset($data['start_date']) ? validClosureDate($data['start_date']) : $current['start_date'];
        if (!$start) sendResponse(["error" => "Enter a valid start date"], 400);
        $end = isset($data['end_date']) ? validClosureDate($data['end_date']) : $current['end_date'];
        if (!$end) sendResponse(["error" => "Enter a valid end date"], 400);
        if ($end < $start) sendResponse(["error" => "The end date cannot be before the start date"], 400);

        $db->prepare("UPDATE org_closures SET name = ?, start_date = ?, end_date = ? WHERE id = ? AND organization_id = ?")
            ->execute([$name, $start, $end, $data['id'], orgId($session)]);
        writeAudit($db, $session, 'update', 'org_closure', (int)$data['id'], ['name' => $name, 'start_date' => $start, 'end_date' => $end]);
        sendResponse(["message" => "Closure updated"]);
    }

    if ($method === 'DELETE') {
        $session = requireOrgAdmin($db);
        $data = getJsonInput();
        if (empty($data['id'])) sendResponse(["error" => "Closure ID required"], 400);
        assertOrgRow($db, 'org_closures', $data['id'], orgId($session), 'Closure');
        $db->prepare("DELETE FROM org_closures WHERE id = ? AND organization_id = ?")->execute([$data['id'], orgId($session)]);
        writeAudit($db, $session, 'delete', 'org_closure', (int)$data['id']);
        sendResponse(["message" => "Closure removed"]);
    }

    sendResponse(["error" => "Method not allowed"], 405);
} catch (Exception $e) {
    sendResponse(["error" => $e->getMessage()], 500);
}
