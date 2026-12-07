<?php
declare(strict_types=1);

/*
 * Admin access rules.
 *   super : sees everything, manages admins and their areas.
 *   basic : sees and handles only requests in the rooms/facilities assigned to them.
 * Load this after includes/session.php (the session must already be started).
 */

function mtIsAdmin(): bool
{
    return strtolower((string) ($_SESSION['role'] ?? '')) === 'admin';
}

function mtIsSuperAdmin(): bool
{
    return mtIsAdmin() && strtolower((string) ($_SESSION['admin_level'] ?? '')) === 'super';
}

/* Stop a page that only super admins may open. Basic admins get a clear 403 message. */
function mtRequireSuperAdmin(): void
{
    if (mtIsSuperAdmin()) {
        return;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Access denied</title>'
        . '<body style="font-family:Arial,sans-serif;padding:40px;color:#24445f">'
        . '<h2>Access denied</h2><p>This page is only available to Super Admins.</p>'
        . '<p><a href="javascript:history.back()">Go back</a></p></body>';
    exit;
}

/*
 * Read a basic admin's assigned areas from admin_areas (server-only table).
 * Returns ['facility_ids' => [...], 'room_ids' => [...]]. Super admins are not limited by this.
 */
function mtAdminAreas(string $adminUserId): array
{
    $empty = ['facility_ids' => [], 'room_ids' => []];
    if (!defined('SUPABASE_URL') || !defined('SUPABASE_SECRET_KEY')
        || SUPABASE_URL === '' || SUPABASE_SECRET_KEY === '' || !function_exists('curl_init')) {
        return $empty;
    }
    if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $adminUserId)) {
        return $empty;
    }

    $url = rtrim(SUPABASE_URL, '/') . '/rest/v1/admin_areas?select=facility_id,room_id'
        . '&admin_user_id=eq.' . rawurlencode($adminUserId);
    $headers = ['apikey: ' . SUPABASE_SECRET_KEY, 'Accept: application/json'];
    if (!str_starts_with(SUPABASE_SECRET_KEY, 'sb_secret_')) {
        $headers[] = 'Authorization: Bearer ' . SUPABASE_SECRET_KEY;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $rows = json_decode((string) $body, true);
    if ($body === false || $status < 200 || $status >= 300 || !is_array($rows)) {
        return $empty;
    }

    $areas = $empty;
    foreach ($rows as $row) {
        if (!empty($row['facility_id'])) $areas['facility_ids'][] = (string) $row['facility_id'];
        if (!empty($row['room_id'])) $areas['room_ids'][] = (string) $row['room_id'];
    }
    $areas['facility_ids'] = array_values(array_unique($areas['facility_ids']));
    $areas['room_ids'] = array_values(array_unique($areas['room_ids']));
    return $areas;
}

/*
 * Does this admin's area cover a request? Used to decide what a basic admin may see.
 * A facility assignment covers every room in that facility.
 */
function mtAdminCoversRequest(array $areas, ?string $facilityId, ?string $roomId): bool
{
    if (!empty($roomId) && in_array($roomId, $areas['room_ids'], true)) return true;
    if (!empty($facilityId) && in_array($facilityId, $areas['facility_ids'], true)) return true;
    return false;
}

/* ---------- Area scoping for request data ---------- */

function mtIsUuid(string $value): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
}

/* GET from Supabase with the server key (bypasses row security). Returns decoded rows or null. */
function mtSecretGet(string $pathAndQuery): ?array
{
    if (!defined('SUPABASE_URL') || !defined('SUPABASE_SECRET_KEY') || SUPABASE_URL === '' || SUPABASE_SECRET_KEY === '' || !function_exists('curl_init')) {
        return null;
    }
    $headers = ['apikey: ' . SUPABASE_SECRET_KEY, 'Accept: application/json'];
    if (!str_starts_with(SUPABASE_SECRET_KEY, 'sb_secret_')) {
        $headers[] = 'Authorization: Bearer ' . SUPABASE_SECRET_KEY;
    }
    $ch = curl_init(rtrim(SUPABASE_URL, '/') . '/rest/v1/' . ltrim($pathAndQuery, '/'));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $rows = json_decode((string) $body, true);
    return ($body !== false && $status >= 200 && $status < 300 && is_array($rows)) ? $rows : null;
}

/*
 * PostgREST filter that limits maintenance_requests to the logged-in admin's areas.
 *   super admin -> '' (no limit)
 *   basic admin -> only rows whose room or facility is assigned to them
 *   no areas    -> matches nothing
 * Append it to the end of a maintenance_requests query string.
 */
function mtAreaRequestFilter(): string
{
    if (mtIsSuperAdmin()) {
        return '';
    }
    $areas = mtAdminAreas((string) ($_SESSION['user_id'] ?? ''));
    $rooms = array_values(array_filter($areas['room_ids'], 'mtIsUuid'));
    $facilities = array_values(array_filter($areas['facility_ids'], 'mtIsUuid'));
    $parts = [];
    if ($rooms) $parts[] = 'room_id.in.(' . implode(',', $rooms) . ')';
    if ($facilities) $parts[] = 'facility_id.in.(' . implode(',', $facilities) . ')';
    if (!$parts) return '&request_id=is.null';
    return '&or=(' . implode(',', $parts) . ')';
}

/* Can the logged-in admin act on this one request? Super admins always can. */
function mtAdminMayAccessRequest(string $requestId): bool
{
    if (mtIsSuperAdmin()) return true;
    if (!mtIsUuid($requestId)) return false;
    $rows = mtSecretGet('maintenance_requests?select=facility_id,room_id&request_id=eq.' . rawurlencode($requestId) . '&limit=1');
    if (!$rows || !isset($rows[0])) return false;
    $areas = mtAdminAreas((string) ($_SESSION['user_id'] ?? ''));
    return mtAdminCoversRequest($areas, (string) ($rows[0]['facility_id'] ?? ''), (string) ($rows[0]['room_id'] ?? ''));
}

/*
 * Of the given request IDs, which ones may the logged-in admin see?
 * Super admins see all of them. A basic admin only sees requests in their own areas.
 * Used to hide notifications about other areas' reports. Returns the allowed IDs.
 */
function mtAdminVisibleRequestIds(array $requestIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $requestIds), 'mtIsUuid')));
    if (!$ids) return [];
    if (mtIsSuperAdmin()) return $ids;

    $filter = mtAreaRequestFilter();
    $allowed = [];
    foreach (array_chunk($ids, 50) as $chunk) {
        $rows = mtSecretGet('maintenance_requests?select=request_id&request_id=in.(' . implode(',', $chunk) . ')' . $filter . '&limit=' . count($chunk));
        if ($rows === null) continue; // lookup failed: show nothing rather than leak another area
        foreach ($rows as $row) {
            if (!empty($row['request_id'])) $allowed[] = (string) $row['request_id'];
        }
    }
    return $allowed;
}

/* Can the logged-in admin move a request to this facility/room? */
function mtAdminMayUseLocation(?string $facilityId, ?string $roomId): bool
{
    if (mtIsSuperAdmin()) return true;
    $areas = mtAdminAreas((string) ($_SESSION['user_id'] ?? ''));
    return mtAdminCoversRequest($areas, (string) $facilityId, (string) $roomId);
}
