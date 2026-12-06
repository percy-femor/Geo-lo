<?php
/**
 * Automatic public holidays.
 *
 * An organization is closed on public holidays, so the app pulls the country's
 * statutory holidays from a public holidays web service (Nager.Date) and caches them
 * in the public_holidays table. Enforcement (work_rules.php orgClosedRanges) reads only
 * that cache, so a check-in never waits on the network — the cache is refreshed in the
 * background by the hourly sweep in plans.php (geoloRefreshHolidaysIfStale).
 *
 * All organizations currently use Ghana (GHS / Paystack).
 */
if (!defined('GEOLO_HOLIDAY_COUNTRY')) define('GEOLO_HOLIDAY_COUNTRY', 'GH');

function geoloHolidayCountry() {
    return GEOLO_HOLIDAY_COUNTRY;
}

// Cached public holidays for a country, oldest first. Optionally limited to one year.
// Returns [] if the cache table does not exist yet.
function publicHolidays($db, $country = null, $year = null) {
    if (!$db) return [];
    $country = strtoupper($country ?: geoloHolidayCountry());
    try {
        if ($year) {
            $stmt = $db->prepare("SELECT holiday_date, name, country_code FROM public_holidays WHERE country_code = ? AND YEAR(holiday_date) = ? ORDER BY holiday_date");
            $stmt->execute([$country, (int)$year]);
        } else {
            $stmt = $db->prepare("SELECT holiday_date, name, country_code FROM public_holidays WHERE country_code = ? ORDER BY holiday_date");
            $stmt->execute([$country]);
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// The country's public holidays as closure-style ranges (a single day each).
function publicHolidayRanges($db, $country = null) {
    $ranges = [];
    foreach (publicHolidays($db, $country) as $h) {
        $ranges[] = ['name' => $h['name'], 'start_date' => $h['holiday_date'], 'end_date' => $h['holiday_date'], 'auto' => true];
    }
    return $ranges;
}

// Download one country/year from the service and store it. Returns true on success.
function refreshPublicHolidays($db, $country, $year, $force = false) {
    $country = strtoupper($country ?: geoloHolidayCountry());
    $year = (int)$year;
    if (!$db || $year < 2000) return false;

    try {
        if ($force) {
            $db->prepare("DELETE FROM public_holidays WHERE country_code = ? AND YEAR(holiday_date) = ?")->execute([$country, $year]);
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM public_holidays WHERE country_code = ? AND YEAR(holiday_date) = ?");
            $stmt->execute([$country, $year]);
            if ((int)$stmt->fetchColumn() > 0) return true; // already cached
        }
    } catch (Exception $e) {
        return false;
    }

    $json = geoloHttpGetJson('https://date.nager.at/api/v3/PublicHolidays/' . $year . '/' . rawurlencode($country));
    if (!$json) return false;

    try {
        $stmt = $db->prepare("INSERT INTO public_holidays (country_code, holiday_date, name, year) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE name = VALUES(name), year = VALUES(year), fetched_at = CURRENT_TIMESTAMP");
        $count = 0;
        foreach ($json as $item) {
            $date = $item['date'] ?? null;
            if (!$date) continue;
            $name = $item['localName'] ?? ($item['name'] ?? 'Public holiday');
            $stmt->execute([$country, $date, $name, (int)substr($date, 0, 4)]);
            $count++;
        }
        return $count > 0;
    } catch (Exception $e) {
        return false;
    }
}

// Refresh the cache when the current year is missing or more than a week old. Also
// pulls next year's list late in the year. Cheap once cached; safe to call repeatedly.
function geoloRefreshHolidaysIfStale($db) {
    if (!$db) return;
    $country = geoloHolidayCountry();
    $year = (int)date('Y');
    try {
        $stmt = $db->prepare("SELECT COUNT(*) AS n, MAX(fetched_at) AS last FROM public_holidays WHERE country_code = ? AND YEAR(holiday_date) = ?");
        $stmt->execute([$country, $year]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'last' => null];
    } catch (Exception $e) {
        return;
    }
    $missing = ((int)$row['n'] === 0) || empty($row['last']);
    if ($missing || (time() - strtotime($row['last'])) > 7 * 86400) {
        refreshPublicHolidays($db, $country, $year, true);
    }
    if ((int)date('n') >= 11) refreshPublicHolidays($db, $country, $year + 1);
}

// Small JSON GET with a short timeout; returns null on any failure.
function geoloHttpGetJson($url, $timeout = 6) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'Geo-Lo/1.0 (+attendance)'
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($body === false || $code >= 400) return null;
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'header' => "User-Agent: Geo-Lo/1.0\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) return null;
    }
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}
