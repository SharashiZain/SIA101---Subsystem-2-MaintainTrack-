<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/environment.php';
require_once __DIR__ . '/../../includes/admin_access.php';

function lifecycleConditionUuid(string $value): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
}

function lifecycleConditionClaims(): ?array
{
    $token = trim((string) ($_GET['token'] ?? ''));
    $parts = explode('.', $token);
    $secret = maintaintrack_env('MAINTAINTRACK_CONDITION_HMAC_SECRET');
    if ($secret === '' || count($parts) !== 2) return null;

    $payload = strtr($parts[0], '-_', '+/');
    $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
    $decoded = base64_decode($payload, true);
    $claims = $decoded === false ? null : json_decode($decoded, true);
    if (
        !is_array($claims)
        || !hash_equals(hash_hmac('sha256', $parts[0], $secret), $parts[1])
        || (int) ($claims['v'] ?? 0) !== 1
        || ($claims['iss'] ?? '') !== 'MaintainTrack'
        || ($claims['aud'] ?? '') !== 'LifeCycleTrack'
        || (int) ($claims['nbf'] ?? 0) > time()
        || (int) ($claims['exp'] ?? 0) < time()
        || !in_array(($claims['entity'] ?? ''), ['equipment', 'facility'], true)
        || !ctype_digit((string) ($claims['asset_id'] ?? ''))
        || !lifecycleConditionUuid((string) ($claims['request_id'] ?? ''))
        || !lifecycleConditionUuid((string) ($claims['admin_user_id'] ?? ''))
        || !lifecycleConditionUuid((string) ($claims['link_generation'] ?? ''))
        || !filter_var((string) ($claims['return_url'] ?? ''), FILTER_VALIDATE_URL)
    ) return null;

    return $claims;
}

function lifecycleConditionDatabase(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'LifeCycleTrack' . DIRECTORY_SEPARATOR . '.env';
    $env = is_file($path) ? parse_ini_file($path, false, INI_SCANNER_RAW) : false;
    if (!is_array($env)) {
        throw new RuntimeException('LifeCycleTrack database configuration is unavailable.');
    }

    $dsn = 'pgsql:host=' . (string) ($env['DB_HOST'] ?? '')
        . ';port=' . (string) ($env['DB_PORT'] ?? '5432')
        . ';dbname=' . (string) ($env['DB_DATABASE'] ?? 'postgres')
        . ';sslmode=require';
    $pdo = new PDO($dsn, (string) ($env['DB_USERNAME'] ?? ''), (string) ($env['DB_PASSWORD'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    return $pdo;
}

function lifecycleConditionReceipt(array $claims): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    $assessmentReference = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
        . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);

    $receiptClaims = [
        'v' => 1,
        'iss' => 'LifeCycleTrack',
        'aud' => 'MaintainTrack',
        'entity' => (string) $claims['entity'],
        'asset_id' => (string) $claims['asset_id'],
        'request_id' => (string) $claims['request_id'],
        'link_generation' => (string) $claims['link_generation'],
        'admin_user_id' => (string) $claims['admin_user_id'],
        'assessment_reference' => $assessmentReference,
        'exp' => time() + 300,
    ];
    $json = json_encode($receiptClaims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    return $payload . '.' . hash_hmac('sha256', $payload, maintaintrack_env('MAINTAINTRACK_CONDITION_HMAC_SECRET'));
}

$claims = lifecycleConditionClaims();
if (!$claims || !mtIsAdmin() || (string) ($_SESSION['user_id'] ?? '') !== (string) $claims['admin_user_id']) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><title>Invalid assessment link</title>'
        . '<body style="font-family:Arial,sans-serif;padding:40px;color:#24445f">'
        . '<h2>This assessment link is invalid or expired.</h2>'
        . '<p><a href="admin_assignment.php">Reopen it from MaintainTrack Assignments</a>.</p></body>';
    exit;
}

$_SESSION['lifecycle_condition_csrf'] ??= bin2hex(random_bytes(32));
$error = '';
$success = false;
$entity = (string) $claims['entity'];
$assetId = (int) $claims['asset_id'];
$table = $entity === 'equipment' ? 'equipment' : 'facilities';
$assessmentTable = $entity === 'equipment' ? 'equipment_condition_assessments' : 'facility_condition_assessments';
$assetKey = $entity === 'equipment' ? 'equipment_id' : 'facility_id';

try {
    $pdo = lifecycleConditionDatabase();
    $statement = $pdo->prepare("SELECT id, name, condition, status, remarks, image_url FROM {$table} WHERE id = :id");
    $statement->execute([':id' => $assetId]);
    $asset = $statement->fetch();
    if (!$asset) throw new RuntimeException('The linked asset is no longer available.');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals((string) ($_SESSION['lifecycle_condition_csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('This form expired. Reopen the assessment link from Assignments.');
        }

        $condition = trim((string) ($_POST['condition'] ?? ''));
        $status = trim((string) ($_POST['status'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));
        $allowedStatuses = [
            'Serviceable (functioning)',
            'Unserviceable: for maintenance',
            'Unserviceable: for repair',
            'Unserviceable: for inspection',
            'Beyond repair (irreparable)',
            'Subject for disposal or condemnation',
            'Disposed',
        ];
        if (!in_array($condition, ['Good', 'Fair', 'Poor'], true) || !in_array($status, $allowedStatuses, true)) {
            throw new RuntimeException('Choose a valid condition and status.');
        }

        $pdo->beginTransaction();
        $update = $pdo->prepare(
            "UPDATE {$table} SET condition = :condition, status = :status,
             disposed_at = CASE WHEN :status2 = 'Disposed' THEN COALESCE(disposed_at, now()) ELSE disposed_at END,
             updated_at = now() WHERE id = :id"
        );
        $update->execute([
            ':condition' => $condition,
            ':status' => $status,
            ':status2' => $status,
            ':id' => $assetId,
        ]);
        $insert = $pdo->prepare(
            "INSERT INTO {$assessmentTable} ({$assetKey}, condition, status, notes, assessed_by)
             VALUES (:asset_id, :condition, :status, :notes, :actor)"
        );
        $insert->execute([
            ':asset_id' => $assetId,
            ':condition' => $condition,
            ':status' => $status,
            ':notes' => $notes !== '' ? $notes : null,
            ':actor' => (string) ($_SESSION['username'] ?? $_SESSION['full_name'] ?? 'MaintainTrack Admin'),
        ]);
        $activity = $pdo->prepare(
            "INSERT INTO activity_log ({$assetKey}, action, details, actor)
             VALUES (:asset_id, 'condition_assessment', :details, :actor)"
        );
        $activity->execute([
            ':asset_id' => $assetId,
            ':details' => 'Condition: ' . $condition . '; Status: ' . $status,
            ':actor' => (string) ($_SESSION['username'] ?? $_SESSION['full_name'] ?? 'MaintainTrack Admin'),
        ]);
        $pdo->commit();

        $receipt = lifecycleConditionReceipt($claims);
        $returnUrl = (string) $claims['return_url'];
        $separator = str_contains($returnUrl, '?') ? '&' : '?';
        header('Location: ' . $returnUrl . $separator . 'condition_receipt=' . rawurlencode($receipt), true, 303);
        exit;
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('MaintainTrack lifecycle condition failed: ' . $exception->getMessage());
    $error = $exception->getMessage();
}

$assetName = (string) ($asset['name'] ?? 'Linked asset');
$assetCondition = (string) ($asset['condition'] ?? 'Good');
$assetStatus = (string) ($asset['status'] ?? '');
$assetNotes = (string) ($asset['remarks'] ?? '');
$assetImage = (string) ($asset['image_url'] ?? '');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Update LifeCycleTrack Condition</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; background: #edf3f8; color: #17324d; font-family: Arial, sans-serif; }
        .panel { width: min(520px, 100%); padding: 24px; background: #fff; border: 1px solid #d8e4ef; border-radius: 14px; box-shadow: 0 16px 40px rgba(24, 58, 92, .14); }
        .kicker { color: #1769aa; font-size: 12px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
        h1 { margin: 8px 0 4px; font-size: 22px; }
        .asset { margin: 0 0 20px; color: #64748b; font-size: 14px; }
        .error { margin: 0 0 16px; padding: 11px 13px; border-radius: 8px; background: #fdecec; color: #9f2f2f; font-size: 13px; }
        label { display: block; margin: 14px 0 6px; font-size: 13px; font-weight: 700; }
        select, textarea { width: 100%; border: 1px solid #bfd0df; border-radius: 8px; padding: 10px 11px; background: #fff; color: #17324d; font: inherit; }
        textarea { min-height: 92px; resize: vertical; }
        button { width: 100%; margin-top: 18px; border: 0; border-radius: 9px; padding: 12px 16px; background: #1769aa; color: #fff; font-size: 14px; font-weight: 800; cursor: pointer; }
        button:hover { background: #10588f; }
        .back { display: block; margin-top: 14px; text-align: center; color: #1769aa; font-size: 13px; text-decoration: none; }
    </style>
</head>
<body>
    <main class="panel">
        <span class="kicker">LifeCycleTrack condition</span>
        <h1><?= htmlspecialchars($assetName, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="asset"><?= $entity === 'equipment' ? 'Equipment' : 'Facility' ?> · <?= htmlspecialchars((string) $assetId, ENT_QUOTES, 'UTF-8') ?></p>
        <?php if ($error !== ''): ?><p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) $_SESSION['lifecycle_condition_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <label for="condition">Condition</label>
            <select id="condition" name="condition" required>
                <?php foreach (['Good', 'Fair', 'Poor'] as $option): ?>
                    <option value="<?= $option ?>" <?= $assetCondition === $option ? 'selected' : '' ?>><?= $option ?></option>
                <?php endforeach; ?>
            </select>
            <label for="status">Status</label>
            <select id="status" name="status" required>
                <?php foreach ([
                    'Serviceable (functioning)',
                    'Unserviceable: for maintenance',
                    'Unserviceable: for repair',
                    'Unserviceable: for inspection',
                    'Beyond repair (irreparable)',
                    'Subject for disposal or condemnation',
                    'Disposed',
                ] as $option): ?>
                    <option value="<?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?>" <?= $assetStatus === $option ? 'selected' : '' ?>><?= htmlspecialchars($option, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <label for="notes">Notes</label>
            <textarea id="notes" name="notes" placeholder="Add assessment notes"><?= htmlspecialchars($assetNotes, ENT_QUOTES, 'UTF-8') ?></textarea>
            <button type="submit">Save condition and return to Assignments</button>
        </form>
        <a class="back" href="admin_assignment.php">Back to Assignments</a>
    </main>
</body>
</html>
