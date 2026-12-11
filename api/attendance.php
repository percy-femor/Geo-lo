<?php
require_once 'config.php';
require_once 'auth_lib.php';
require_once 'face_lib.php';
require_once 'work_rules.php';

$database = new Database();
$db = $database->getConnection();
$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'POST') {
        $session = requireWorker($db);
        $data = getJsonInput();
        if (!is_array($data) || $data === []) {
            sendResponse(["error" => "Invalid check-in request. Try again with a smaller photo."], 400);
        }
        $workerId = (int)$session['user_id'];

        $required = ['action', 'latitude', 'longitude'];
        foreach ($required as $field) {
            if (!isset($data[$field])) {
                sendResponse(["error" => "Missing required field: $field"], 400);
            }
        }

        $fingerprint = $data['device_fingerprint'] ?? null;
        $stmt = $db->prepare("SELECT id, name, device_bound, device_fingerprint, require_face, organization_id, assigned_location_id FROM workers WHERE id = ? AND COALESCE(is_active, 1) = 1");
        $stmt->execute([$workerId]);
        $worker = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$worker) sendResponse(["error" => "Worker not found"], 401);

        if ((int)$worker['device_bound'] === 1 && !empty($worker['device_fingerprint']) && $fingerprint && $worker['device_fingerprint'] !== $fingerprint) {
            logPunchAttempt($db, $workerId, $data['action'], $data, false, 'device mismatch');
            sendResponse(["error" => "This account is bound to another device. Ask an admin to reset it."], 403);
        }

        $accuracy = isset($data['accuracy']) ? (float)$data['accuracy'] : null;
        $gpsError = gpsSanityCheck($db, $workerId, $data['latitude'], $data['longitude'], $accuracy);
        if ($gpsError) {
            logPunchAttempt($db, $workerId, $data['action'], $data, false, $gpsError);
            createAlert($db, 'gps_anomaly', $worker['name'] . ': ' . $gpsError, $workerId, null);
            sendResponse(["error" => $gpsError], 400);
        }

        autoCloseMissedCheckouts($db, $workerId);

        // A worker checks in at exactly one site. Multi-location organizations assign each
        // worker a location at registration, so only that geofence is loaded here — a
        // worker cannot punch at a colleague's site. A worker with no assignment (or whose
        // site was removed) falls back to the organization's default location.
        $orgIdValue = (int)($worker['organization_id'] ?? 0);
        $locations = [];
        $assignedLocationId = !empty($worker['assigned_location_id']) ? (int)$worker['assigned_location_id'] : null;
        if ($assignedLocationId) {
            $stmt = $db->prepare("SELECT l.* FROM locations l WHERE l.id = ? AND l.organization_id = ? AND l.is_active = 1");
            $stmt->execute([$assignedLocationId, $orgIdValue]);
            $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if (!$locations) {
            $stmt = $db->prepare("SELECT l.* FROM locations l WHERE l.organization_id = ? AND l.is_active = 1 AND l.is_default = 1 ORDER BY l.id LIMIT 1");
            $stmt->execute([$orgIdValue]);
            $locations = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // Accuracy-aware tolerance: a fix is only as trustworthy as its reported accuracy.
        // Outdoors that is a few metres; indoors (Wi-Fi/cell triangulation) it can be tens of
        // metres, so the effective boundary is expanded by the reported accuracy (capped) instead
        // of a flat 10m. Kept in step with the client so the server never rejects a position the
        // app accepted. (Fixes worse than 100m are already rejected by gpsSanityCheck above.)
        $accuracyGrace = $accuracy !== null ? min((float)$accuracy, 35.0) : 20.0;
        $withinGeofence = false;
        $validLocation = null;
        $nearestDistance = null;
        foreach ($locations as $location) {
            $polygon = decodeLocationPolygon($location['polygon'] ?? null);
            if ($polygon && polygonAreaSquareMeters($polygon) >= 1.0) {
                $inside = geoPointInPolygon($data['latitude'], $data['longitude'], $polygon);
                $edgeDistance = geoDistanceToPolygon($data['latitude'], $data['longitude'], $polygon);
                if ($edgeDistance !== null && ($nearestDistance === null || $edgeDistance < $nearestDistance)) {
                    $nearestDistance = $edgeDistance;
                }
                if (!$inside && $edgeDistance !== null && $edgeDistance <= $accuracyGrace) {
                    $inside = true;
                }
                if ($inside) {
                    $withinGeofence = true;
                    $validLocation = $location;
                    break;
                }
                continue;
            }
            $distance = calculateDistance(
                $data['latitude'],
                $data['longitude'],
                $location['latitude'],
                $location['longitude']
            );
            if ($nearestDistance === null || $distance < $nearestDistance) {
                $nearestDistance = $distance;
            }
            $radius = (float)$location['radius_meters'] + $accuracyGrace;
            if ($distance <= $radius) {
                $withinGeofence = true;
                $validLocation = $location;
                break;
            }
        }

        $shift = getWorkerShift($db, $workerId);
        // The organization may be closed today (semester break, holiday). Check-in stays
        // open on those days: the punch is never "late" and the hours count as optional.
        $orgClosedToday = isOrgClosedOn($db, (int)($worker['organization_id'] ?? 0), date('Y-m-d'));

        // Face check on every punch — check-in and check-out alike — because that is now
        // the only place a worker's face is confirmed. A face is no longer captured at
        // login, so the first punch records the reference and every punch after is matched
        // against it. When the admin marks the worker "require face", a punch without a
        // usable face is refused instead of silently recorded.
        $descriptor = $data['descriptor'] ?? null;
        $hasFace = workerHasFace($db, $workerId);
        if ($hasFace) {
            if (!$descriptor) {
                logPunchAttempt($db, $workerId, $data['action'], $data, false, 'face required');
                sendResponse(["error" => "Face verification required"], 400);
            }
            $face = verifyFaceDescriptor($db, $workerId, $descriptor);
            if (!$face['ok']) {
                logPunchAttempt($db, $workerId, $data['action'], $data, false, 'face ' . $face['reason']);
                createAlert($db, 'face_fail', $worker['name'] . ' failed face verification', $workerId, null);
                sendResponse(["error" => faceFailureMessage($face['reason'] ?? '')], 400);
            }
        } elseif ((int)$worker['require_face'] === 1) {
            if (!$descriptor) {
                logPunchAttempt($db, $workerId, $data['action'], $data, false, 'face required');
                sendResponse(["error" => "Face verification required"], 400);
            }
            $enrolledOk = enrollFaceDescriptor($db, $workerId, $descriptor);
            if ($enrolledOk !== true) {
                sendResponse(["error" => faceFailureMessage(is_string($enrolledOk) ? $enrolledOk : 'invalid_face')], 400);
            }
        } elseif ($descriptor) {
            // Face is not enforced for this worker, but the app captured one anyway: keep
            // it as the reference so their later punches can be verified. A poor capture is
            // not fatal here — nothing is being checked against it yet.
            enrollFaceDescriptor($db, $workerId, $descriptor);
        }

        if ($data['action'] === 'checkin') {
            $periodEnd = shiftPeriodEnd($shift);
            if (!$orgClosedToday && $periodEnd !== null && time() > $periodEnd) {
                logPunchAttempt($db, $workerId, 'checkin', $data, false, 'work period over');
                sendResponse([
                    "success" => false,
                    "message" => "Your working period for today has ended (" . substr($shift['start_time'], 0, 5) . "–" . substr($shift['end_time'], 0, 5) . "). Check-in is closed."
                ], 400);
            }

            if (!$withinGeofence || !$validLocation) {
                logPunchAttempt($db, $workerId, 'checkin', $data, false, 'outside geofence');
                sendResponse([
                    "success" => false,
                    "message" => "You are outside all workplace areas. Please move to a designated work location."
                ], 400);
            }

            $open = $db->prepare("SELECT id FROM attendance WHERE worker_id = ? AND check_out IS NULL LIMIT 1");
            $open->execute([$workerId]);
            if ($open->fetch()) {
                sendResponse(["error" => "You already have an open check-in. Check out first."], 400);
            }

            $status = $orgClosedToday ? 'present' : classifyAttendanceStatus($shift, date('Y-m-d H:i:s'));
            $stmt = $db->prepare("INSERT INTO attendance (worker_id, organization_id, location_id, check_in, check_in_lat, check_in_lng, status, accuracy_meters, device_fingerprint) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?)");
            $stmt->execute([
                $workerId,
                $worker['organization_id'] ?: null,
                $validLocation['id'],
                $data['latitude'],
                $data['longitude'],
                $status,
                $accuracy !== null ? (int)$accuracy : null,
                $fingerprint
            ]);
            $attendanceId = (int)$db->lastInsertId();
            if ($status === 'late') {
                createAlert($db, 'late', $worker['name'] . ' checked in late', $workerId, $attendanceId);
            }
            logPunchAttempt($db, $workerId, 'checkin', $data, true, 'ok');
            writeAudit($db, $session, 'checkin', 'attendance', $attendanceId, ['status' => $status, 'location_id' => $validLocation['id']]);
            sendResponse(["success" => true, "message" => $status === 'late' ? "Checked in (late)" : "Check-in successful", "status" => $status]);
        }

        if ($data['action'] === 'checkout') {
            if (!$withinGeofence || !$validLocation) {
                logPunchAttempt($db, $workerId, 'checkout', $data, false, 'outside geofence');
                sendResponse([
                    "success" => false,
                    "message" => "You are outside all workplace areas. Move to a designated work location to check out."
                ], 400);
            }

            $stmt = $db->prepare("SELECT * FROM attendance WHERE worker_id = ? AND check_out IS NULL ORDER BY check_in DESC LIMIT 1");
            $stmt->execute([$workerId]);
            $attendance = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$attendance) {
                sendResponse(["error" => "No active check-in found"], 400);
            }
            $checkOutAt = date('Y-m-d H:i:s');
            // Work on a non-operating day is optional, so all of it counts as overtime.
            $dayClosed = isOrgClosedOn($db, (int)($attendance['organization_id'] ?? 0), date('Y-m-d', strtotime($attendance['check_in'])));
            $overtime = $dayClosed
                ? max(0, (int)round((strtotime($checkOutAt) - strtotime($attendance['check_in'])) / 60))
                : computeOvertimeMinutes($shift, $attendance['check_in'], $checkOutAt);
            $upd = $db->prepare("UPDATE attendance SET check_out = ?, check_out_lat = ?, check_out_lng = ?, overtime_minutes = ? WHERE id = ?");
            $upd->execute([
                $checkOutAt,
                $data['latitude'],
                $data['longitude'],
                $overtime,
                $attendance['id']
            ]);
            logPunchAttempt($db, $workerId, 'checkout', $data, true, 'ok');
            writeAudit($db, $session, 'checkout', 'attendance', $attendance['id'], ['overtime_minutes' => $overtime, 'location_id' => $validLocation['id']]);
            sendResponse(["success" => true, "message" => "Check-out successful", "overtime_minutes" => $overtime]);
        }

        sendResponse(["error" => "Invalid action"], 400);
    }

    if ($method === 'PUT') {
        $session = requireOrgAdmin($db);
        $data = getJsonInput();
        if (empty($data['id'])) sendResponse(["error" => "Attendance ID required"], 400);
        if (empty($data['reason']) || strlen(trim($data['reason'])) < 3) {
            sendResponse(["error" => "A correction reason is required"], 400);
        }
        $stmt = $db->prepare("SELECT a.* FROM attendance a JOIN workers w ON w.id = a.worker_id WHERE a.id = ? AND w.organization_id = ?");
        $stmt->execute([$data['id'], orgId($session)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) sendResponse(["error" => "Record not found"], 404);

        $fields = [];
        $values = [];
        if (!empty($data['check_in'])) { $fields[] = "check_in = ?"; $values[] = $data['check_in']; }
        if (array_key_exists('check_out', $data)) { $fields[] = "check_out = ?"; $values[] = $data['check_out'] ?: null; }
        if (isset($data['status'])) { $fields[] = "status = ?"; $values[] = $data['status']; }
        $fields[] = "is_manual = 1";
        $fields[] = "corrected_by = ?";
        $values[] = $session['user_id'];
        $fields[] = "notes = ?";
        $values[] = trim($data['reason']);
        $fields[] = "missed_checkout = 0";

        if (empty($data['check_in']) && !array_key_exists('check_out', $data) && empty($data['status'])) {
            sendResponse(["error" => "Nothing to correct"], 400);
        }

        $checkIn = $data['check_in'] ?? $row['check_in'];
        $checkOut = array_key_exists('check_out', $data) ? ($data['check_out'] ?: null) : $row['check_out'];
        if ($checkIn && $checkOut) {
            $shift = getWorkerShift($db, $row['worker_id']);
            $fields[] = "overtime_minutes = ?";
            $values[] = computeOvertimeMinutes($shift, $checkIn, $checkOut);
        }

        $sql = "UPDATE attendance SET " . implode(', ', $fields) . " WHERE id = ?";
        $values[] = $data['id'];
        $db->prepare($sql)->execute($values);
        writeAudit($db, $session, 'correct', 'attendance', (int)$data['id'], [
            'reason' => $data['reason'],
            'before' => $row,
            'after' => ['check_in' => $checkIn, 'check_out' => $checkOut]
        ]);
        sendResponse(["message" => "Attendance corrected"]);
    }

    sendResponse(["error" => "Method not allowed"], 405);
} catch (Throwable $e) {
    sendResponse(["error" => "Check-in failed: " . $e->getMessage()], 500);
}
