<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../Components/layout.php';
require_once __DIR__ . '/../../includes/supabase_client.php';
require_once __DIR__ . '/../../includes/bodega.php';
if (session_status() === PHP_SESSION_NONE) session_start();

function mpApi(string $method, string $endpoint, ?array $payload = null, array $extraHeaders = []): array {
    $base = defined('SUPABASE_URL') ? (string)SUPABASE_URL : '';
    $key = defined('SUPABASE_SECRET_KEY') ? (string)SUPABASE_SECRET_KEY : '';
    if ($base === '' || $key === '' || !function_exists('curl_init')) return ['success'=>false,'data'=>null,'error'=>'Supabase configuration or PHP cURL is unavailable.'];
    $ch = curl_init(rtrim($base,'/').'/rest/v1/'.ltrim($endpoint,'/'));
    $headers = ['apikey: '.$key,'Accept: application/json','Content-Type: application/json'];
    if (!str_starts_with($key,'sb_secret_')) $headers[]='Authorization: Bearer '.$key;
    foreach ($extraHeaders as $h) $headers[] = $h;
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>strtoupper($method),CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30]);
    if ($payload !== null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    $raw=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw===false) return ['success'=>false,'data'=>null,'error'=>$err ?: 'Supabase request failed.'];
    $decoded=json_decode($raw,true); $ok=$code>=200 && $code<300;
    return ['success'=>$ok,'data'=>$decoded,'error'=>$ok?null:(is_array($decoded)?($decoded['message']??$decoded['details']??$decoded['hint']??$raw):$raw),'status'=>$code];
}
function mpText($v, string $fallback='—'): string { return htmlspecialchars((string)($v ?? $fallback),ENT_QUOTES,'UTF-8'); }
function mpConditionRecommendation(array $history, string $current): array {
    $valid=['Good','Fair','Poor'];
    $trend=[];
    foreach ($history as $item) {
        if (!is_array($item)) continue;
        $label=trim(explode('·',(string)($item['label']??''),2)[0]);
        foreach ($valid as $condition) {
            if (strcasecmp($label,$condition)===0) { $trend[]=$condition; break; }
        }
    }
    $current=trim($current);
    if (!in_array($current,$valid,true)) $current=$trend[0]??'';
    $recent=array_slice($trend,0,5);
    $nonGood=count(array_filter($recent,static fn(string $value):bool=>$value!=='Good'));
    if ($current==='Poor' && $nonGood>=2) {
        $advice='Recent assessments repeatedly show deterioration. Prioritize corrective work, review earlier repair outcomes, and confirm the asset is safe before returning it to service.';
    } elseif ($current==='Poor') {
        $advice='Prioritize corrective work for the Poor condition. Inspect the asset before operation and record its observed condition after the work.';
    } elseif ($current==='Fair' && $nonGood>=2) {
        $advice='Recent assessments repeatedly show a non-good condition. Check for a recurring cause, review earlier repair outcomes, and plan a follow-up assessment.';
    } elseif ($current==='Fair') {
        $advice='Inspect for wear or an emerging fault and address it before it worsens. Record the observed condition after the work.';
    } elseif ($current==='Good' && $nonGood>0) {
        $advice='The latest condition is Good after earlier non-good assessments. Confirm the previous issue remains resolved and monitor for recurrence.';
    } elseif ($current==='Good') {
        $advice='Complete the reported maintenance, perform a routine check, and record the observed condition when the work is finished.';
    } else {
        $advice='LifeCycleTrack condition evidence is not available yet. Follow the reported issue, inspect the asset, and record your observed condition.';
    }
    return ['condition'=>$current,'count'=>count($trend),'history'=>array_slice($history,0,3),'text'=>$advice];
}
function mpIsUuid(string $value): bool { return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value); }
function mpUpload(string $path, string $tmp, string $mime): array {
    $base=rtrim((string)SUPABASE_URL,'/'); $key=(string)SUPABASE_SECRET_KEY;
    $url=$base.'/storage/v1/object/report-images/'.implode('/',array_map('rawurlencode',explode('/',$path)));
    $bytes=file_get_contents($tmp); if ($bytes===false) return ['success'=>false,'error'=>'Could not read the uploaded photo.'];
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>'POST',CURLOPT_POSTFIELDS=>$bytes,CURLOPT_HTTPHEADER=>['apikey: '.$key,'Authorization: Bearer '.$key,'Content-Type: '.$mime,'x-upsert: false'],CURLOPT_TIMEOUT=>60]);
    $raw=curl_exec($ch); $err=curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw===false || $err!=='') return ['success'=>false,'error'=>$err ?: 'Photo upload failed.'];
    if ($code<200 || $code>=300) { $j=json_decode($raw,true); return ['success'=>false,'error'=>is_array($j)?($j['message']??$j['error']??$raw):$raw]; }
    return ['success'=>true];
}
function mpSignedUrl(string $path): string {
    if ($path==='') return '';
    $url=rtrim((string)SUPABASE_URL,'/').'/storage/v1/object/sign/report-images/'.implode('/',array_map('rawurlencode',explode('/',$path)));
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['expiresIn'=>3600]),CURLOPT_HTTPHEADER=>['apikey: '.SUPABASE_SECRET_KEY,'Authorization: Bearer '.SUPABASE_SECRET_KEY,'Content-Type: application/json'],CURLOPT_TIMEOUT=>20]);
    $raw=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch); $j=json_decode((string)$raw,true);
    if ($code<200 || $code>=300 || empty($j['signedURL'])) return '';
    $s=(string)$j['signedURL']; return str_starts_with($s,'http')?$s:rtrim((string)SUPABASE_URL,'/').'/storage/v1'.$s;
}

/**
 * Resolves the logged-in account to its users.user_id. The session may hold either the users.user_id
 * or the Supabase auth_user_id, and assigned_to always stores users.user_id, so both are checked.
 */
function mpResolveCurrentUser(): ?array {
    $sessionId = trim((string)($_SESSION['user_id'] ?? ''));
    $sessionUsername = trim((string)($_SESSION['username'] ?? $_SESSION['user'] ?? ''));
    $filters = [];
    if (mpIsUuid($sessionId)) {
        $filters[] = 'user_id.eq.'.$sessionId;
        $filters[] = 'auth_user_id.eq.'.$sessionId;
    }
    if ($sessionUsername !== '') $filters[] = 'username.eq.'.$sessionUsername;
    if (!$filters) return null;
    $q = mpApi('GET', 'users?or=('.rawurlencode(implode(',', $filters)).')&select=user_id,username,full_name,role,status&limit=1');
    $u = $q['success'] && !empty($q['data'][0]) ? $q['data'][0] : null;
    if (!$u) return null;
    $_SESSION['user_id'] = (string)$u['user_id'];
    $_SESSION['full_name'] = $u['full_name'] ?? '';
    $_SESSION['role'] = $u['role'] ?? ($_SESSION['role'] ?? '');
    return $u;
}

$pageError=''; $pageSuccess=''; $pageWarning=''; $request=null; $updates=[]; $showUpdateModal=false;
$showItemRequestModal=false; $itemRequestError=''; $itemRequestValues=['item_id'=>'','qty'=>'1','remarks'=>''];
$currentUser = mpResolveCurrentUser();
$currentUserId = $currentUser ? (string)$currentUser['user_id'] : '';
$bodegaItems=[];
if (empty($_SESSION['maintenance_item_request_csrf'])) {
    $_SESSION['maintenance_item_request_csrf']=bin2hex(random_bytes(32));
}
$itemRequestCsrf=(string)$_SESSION['maintenance_item_request_csrf'];
// The id may be the request UUID or the human-readable display ID (e.g. MT-00134).
$requestId=trim((string)($_GET['id']??$_POST['request_id']??''));

if ($currentUserId==='' || strtolower((string)($_SESSION['role']??''))!=='maintenance') $pageError='This page is available to logged-in Maintenance Personnel only. Please sign in again.';
if ($pageError==='' && $requestId==='') $pageError='Missing request ID. Please open this page from My Tasks.';

if ($pageError==='') {
    // Only send the value to the uuid column when it really is a UUID; otherwise match on display_id.
    $lookupColumn = mpIsUuid($requestId) ? 'request_id' : 'display_id';
    $rr=mpApi('GET','maintenance_requests?'.$lookupColumn.'=eq.'.rawurlencode($requestId).'&select=request_id,display_id,concern,description,category,equipment_category,priority,status,facility_id,floor_id,room_id,equipment_id,specific_area,reported_by,assigned_to,image_path,date_reported,date_assigned,date_started,date_completed,created_at,external_facility_id,external_facility_name,external_equipment_id,external_equipment_name,asset_review_required&limit=1');
    if (!$rr['success']) {
        $pageError='Unable to load request. '.($rr['error']??'');
    } elseif (empty($rr['data'][0])) {
        $pageError='No request with ID "'.$requestId.'" was found. Please open this page from My Tasks.';
    } else {
        $candidate=$rr['data'][0];
        $isAssigned=(string)($candidate['assigned_to']??'')===$currentUserId;
        if (!$isAssigned && mpIsUuid((string)($candidate['request_id']??''))) {
            $assignment=mpApi(
                'GET',
                'assignments?request_id=eq.'.rawurlencode((string)$candidate['request_id'])
                .'&assigned_to=eq.'.rawurlencode($currentUserId).'&select=request_id&limit=1'
            );
            if (!$assignment['success']) {
                $pageError='Unable to verify your assignment. '.($assignment['error']??'');
            } else {
                $isAssigned=!empty($assignment['data'][0]);
            }
        }
        if (!$isAssigned && $pageError==='') {
            $pageError='This request ('.($candidate['display_id']??$requestId).') is not assigned to your account.';
        } elseif ($isAssigned) {
            $request=$candidate;
            // From here on, every query uses the real request UUID.
            $requestId=(string)$request['request_id'];
        }
    }
}

/* ---- Request a bodega item for this assigned maintenance request ---- */
if ($_SERVER['REQUEST_METHOD']==='POST' && $pageError==='' && ($_POST['form_action']??'')==='request_item') {
    $itemRequestValues=[
        'item_id'=>trim((string)($_POST['item_id']??'')),
        'qty'=>(string)($_POST['qty']??'1'),
        'remarks'=>trim((string)($_POST['remarks']??'')),
    ];
    if (!hash_equals($itemRequestCsrf,(string)($_POST['csrf_token']??''))) {
        $itemRequestError='Your session token expired. Refresh the page and try again.';
    } else {
        $bodegaItems=bodegaItems();
        $itemMap=bodegaItemMap($bodegaItems);
        $item=$itemMap[$itemRequestValues['item_id']]??null;
        $qty=filter_var($itemRequestValues['qty'],FILTER_VALIDATE_INT);
        $remarks=$itemRequestValues['remarks'];

        if (!$item) {
            $itemRequestError='Select an item from the Storage Unit.';
        } elseif (!in_array((string)($item['item_type']??''),['consumable','returnable'],true)) {
            $itemRequestError='The selected item has an unsupported item type.';
        } elseif ($qty===false || $qty<1) {
            $itemRequestError='Enter a quantity of at least 1.';
        } elseif ($qty>bodegaAvailableQty($item)) {
            $itemRequestError='There is not enough stock available for that quantity.';
        } elseif (mb_strlen($remarks)>180) {
            $itemRequestError='Remarks must be 180 characters or fewer.';
        } else {
            $txnType=(string)$item['item_type']==='consumable'?'use':'borrow';
            $note='Request ID: '.$requestId.'; Remarks: '.($remarks!==''?$remarks:'None');
            $txnError=bodegaInsert('inventory_transactions',[
                'item_id'=>(string)$item['item_id'],
                'txn_type'=>$txnType,
                'qty'=>$qty,
                'status'=>'pending',
                'borrower_type'=>'staff',
                'borrower_user_id'=>$currentUserId,
                'notes'=>$note,
            ]);

            if ($txnError!==null) {
                $itemRequestError='Could not submit the item request. '.$txnError;
            } else {
                $_SESSION['maintenance_request_flash']='Item request submitted for treasurer approval.';
                header('Location: maintenance_request.php?id='.rawurlencode($requestId)); exit;
            }
        }
    }
    if ($itemRequestError!=='') {
        $showItemRequestModal=true;
    }
}

/* ---- Reject request (reason is required and saved to maintenance_rejections) ---- */
if ($_SERVER['REQUEST_METHOD']==='POST' && $pageError==='' && ($_POST['form_action']??'')==='reject') {
    $rejectReason=trim((string)($_POST['reject_reason']??''));
    $currentStatusLower=strtolower(trim((string)($request['status']??'')));
    if ($rejectReason==='') {
        $pageError='Please enter a reason for rejecting this request.';
    } elseif (in_array($currentStatusLower,['completed','rejected'],true)) {
        $pageError='This request can no longer be rejected.';
    } else {
        $savedReject=mpApi('POST','rpc/reject_maintenance_request_with_notification',[
            'p_request_id'=>$requestId,
            'p_rejected_by'=>$currentUserId,
            'p_reason'=>$rejectReason,
        ]);
        if (!$savedReject['success'] || !is_array($savedReject['data'])
            || ($savedReject['data']['rejected']??false)!==true) {
            $pageError='Unable to reject request. '.($savedReject['error']??'Supabase did not confirm the rejection.');
        } else {
            $_SESSION['maintenance_request_flash']='Maintenance request rejected.';
            header('Location: maintenance_request.php?id='.rawurlencode($requestId)); exit;
        }
    }
}

$updateCsrf = $_SESSION['maintenance_update_csrf'] ??= bin2hex(random_bytes(32));
$operationId = (string)($_POST['update_operation']??'');
if (!mpIsUuid($operationId)) $operationId = vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex(random_bytes(16)),4));
$linkedAssetId = (string)($request['external_equipment_id']??$request['external_facility_id']??'');
$linkedAsset = null;
$evidenceRows = [];
$conditionRecommendation = ['condition'=>'','count'=>0,'history'=>[],'text'=>'LifeCycleTrack condition evidence is not available yet. Follow the reported issue, inspect the asset, and record your observed condition.'];
if ($request && $linkedAssetId!=='' && empty($request['asset_review_required'])) {
    $entity = empty($request['external_equipment_id']) ? 'facility' : 'equipment';
    $snapshot = mpApi('GET','external_asset_snapshots?select=payload,source_updated_at&deleted_at=is.null&external_system=eq.LifeCycleTrack'
        .'&entity_type=eq.'.$entity.'&external_asset_id=eq.'.rawurlencode($linkedAssetId).'&limit=1');
    $linkedAsset = $snapshot['data'][0]??null;
    $payload = $linkedAsset['payload']??[];
    if (!empty($payload['disposed_at']) || strtolower((string)($payload['lifecycle_status']??''))==='disposed') $linkedAsset=null;
    $evidence = mpApi('GET','maintenance_asset_evidence?select=payload&request_id=eq.'.rawurlencode($requestId)
        .'&asset_id=eq.'.rawurlencode($linkedAssetId).'&entity_type=eq.'.$entity.'&limit=1');
    $body = $evidence['data'][0]['payload']??null;
    if (is_array($body) && $linkedAsset) {
        $conditionRecommendation = mpConditionRecommendation(is_array($body['conditions']??null)?$body['conditions']:[],(string)($body['condition']??$payload['condition']??''));
        if (!empty($body['condition'])) $evidenceRows[]=['Current condition','',(string)$body['condition']];
        foreach (['conditions'=>'Condition history','outcomes'=>'Repair outcome','anomalies'=>'Reviewed anomaly'] as $key=>$label) {
            foreach ($body[$key]??[] as $item) {
                if (is_array($item)) $evidenceRows[]=[$label,(string)($item['at']??''),(string)($item['label']??'')];
            }
        }
    }
}
if (isset($_GET['evidence_csv'])) {
    if (!$request || $pageError!=='') {
        http_response_code(403);
        exit('This task is unavailable.');
    }
    if (!$evidenceRows) {
        http_response_code(404);
        exit('Asset evidence is pending.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="maintenance-evidence.csv"');
    header('Cache-Control: no-store');
    $csv=fopen('php://output','w');
    fputcsv($csv,['Evidence','Date','Details'],',','"','');
    foreach ($evidenceRows as $row) {
        $safe=array_map(static fn(string $cell): string => preg_match('/^[\s\x00-\x1f]*[=+\-@]|^[\t\r\n]/u',$cell) ? "'".$cell : $cell,$row);
        fputcsv($csv,$safe,',','"','');
    }
    fclose($csv);
    exit;
}

if ($_SERVER['REQUEST_METHOD']==='POST' && $pageError==='' && ($_POST['form_action']??'update')==='update') {
    $status=trim((string)($_POST['update_status']??''));
    $title=trim((string)($_POST['update_title']??''));
    $description=trim((string)($_POST['update_description']??''));
    $allowed=['In Progress','Completed','Fail to Fix'];
    $observation=trim((string)($_POST['observed_condition']??''));
    $observedVersion=(string)($_POST['observed_asset_version']??'');
    if (!hash_equals($updateCsrf,(string)($_POST['update_csrf']??''))) $pageError='Reload the task and try again.';
    else if (!in_array($status,$allowed,true) || $title==='' || $description==='') $pageError='Please select a status and enter both the update title and description.';
    if ($pageError==='' && $observation!=='' && (!in_array($observation,['Good','Fair','Poor'],true) || strtotime($observedVersion)===false)) {
        $pageError='Select a valid condition for the linked asset.';
    }
    $photoPath=null;
    if ($pageError==='' && isset($_FILES['update_photo']) && $_FILES['update_photo']['error']!==UPLOAD_ERR_NO_FILE) {
        $file=$_FILES['update_photo'];
        if ($file['error']!==UPLOAD_ERR_OK) {
            $pageError = match ((int)$file['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The photo is larger than the server accepts. Ask the administrator to raise upload_max_filesize and post_max_size in php.ini, or use a smaller photo (max 5 MB).',
                UPLOAD_ERR_PARTIAL => 'The photo upload was interrupted. Please try again.',
                UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'The server could not save the photo. Please try again.',
                default => 'The photo upload did not complete.',
            };
        }
        elseif ($file['size']>5*1024*1024) $pageError='Photo must not exceed 5 MB.';
        else {
            $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->file($file['tmp_name']); $exts=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            if (!isset($exts[$mime])) $pageError='Upload a JPG, PNG, or WEBP image.';
            else { $photoPath='maintenance-updates/'.preg_replace('/[^A-Za-z0-9_-]/','',(string)($request['display_id']??'request')).'_'.bin2hex(random_bytes(8)).'.'.$exts[$mime]; $up=mpUpload($photoPath,$file['tmp_name'],$mime); if (!$up['success']) { $pageError='Photo upload failed: '.($up['error']??'Unknown error'); $photoPath=null; } }
        }
    }
    if ($pageError==='') {
        $saved=mpApi('POST','rpc/maintain_save_worker_update',[
            'p_request'=>$requestId,'p_worker'=>$currentUserId,'p_operation'=>$operationId,
            'p_status'=>$status,'p_title'=>$title,'p_note'=>$description,'p_photo'=>$photoPath,
            'p_observation'=>$observation!==''?$observation:null,
            'p_asset_version'=>$observation!==''?$observedVersion:null,
        ]);
        if (!$saved['success'] || empty($saved['data']['update_id'])) $pageError='Unable to save the maintenance update. '.($saved['error']??'Please try again.');
        else {
            $_SESSION['maintenance_request_flash']='Maintenance update saved successfully.';
            header('Location: maintenance_request.php?id='.rawurlencode($requestId),true,303);
            exit;
        }
    }
    // Keep the update modal open with the error, so the user does not lose what they typed.
    if ($pageError!=='') $showUpdateModal=true;
}
if (!empty($_SESSION['maintenance_request_flash'])) { $pageSuccess=(string)$_SESSION['maintenance_request_flash']; unset($_SESSION['maintenance_request_flash']); }
if (!empty($_SESSION['maintenance_request_warning'])) { $pageWarning=(string)$_SESSION['maintenance_request_warning']; unset($_SESSION['maintenance_request_warning']); }

if ($request && $pageError==='') {
    if (!$bodegaItems) $bodegaItems=bodegaItems();
    $lookups=[];
    foreach ([
        'facility'=>['facilities','facility_id',$request['facility_id']??'','name'],
        'floor'=>['facility_floors','floor_id',$request['floor_id']??'','name'],
        'room'=>['facility_rooms','room_id',$request['room_id']??'','name'],
        'equipment'=>['equipment','equipment_id',$request['equipment_id']??'','display_id,name'],
        'reporter'=>['users','user_id',$request['reported_by']??'','full_name,username']
    ] as $key=>$spec) {
        if (empty($spec[2])) { $lookups[$key]='—'; continue; }
        $q=mpApi('GET',$spec[0].'?'.$spec[1].'=eq.'.rawurlencode((string)$spec[2]).'&select='.$spec[3].'&limit=1');
        $x=$q['data'][0]??[];
        if ($key==='equipment') $lookups[$key]=trim((string)($x['display_id']??'').' '.(string)($x['name']??''));
        elseif ($key==='reporter') $lookups[$key]=(string)($x['full_name']??$x['username']??'—');
        else $lookups[$key]=(string)($x['name']??'—');
    }
    $ur=mpApi('GET','maintenance_updates?request_id=eq.'.rawurlencode($requestId).'&select=update_id,author_user_id,title,status,update_text,photo_path,created_at&order=created_at.desc');
    if ($ur['success'] && is_array($ur['data'])) {
        $updates=$ur['data'];
        foreach ($updates as &$up) {
            $up['photo_url'] = !empty($up['photo_path']) ? mpSignedUrl((string)$up['photo_path']) : '';
            $up['title'] = $up['title'] ?? 'Maintenance Update';
            $up['description'] = (string)($up['update_text'] ?? '');
            $up['update_status'] = $up['status'] ?? '';
            $authorId = (string)($up['author_user_id'] ?? '');
            $authorName = '';
            if ($authorId !== '') {
                $authorResult = mpApi('GET', 'users?user_id=eq.' . rawurlencode($authorId) . '&select=full_name,username&limit=1');
                $author = $authorResult['data'][0] ?? [];
                $authorName = trim((string)($author['full_name'] ?? $author['username'] ?? ''));
            }
            $up['author_name'] = $authorName !== '' ? $authorName : 'Maintenance Personnel';
        }
        unset($up);
    }
}

$currentStatusText = strtolower(trim((string)($request['status'] ?? '')));
$isRejected = $currentStatusText === 'rejected';
$canReject = $request && !$isRejected && $currentStatusText !== 'completed';

renderHead('Request Details', 'Request.css', 'maintenance');
?>
<style>
/* Photo drop zone (kept here so it works even if Request.css is cached or outdated) */
#updateModal .mp-dropzone {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 84px;
  padding: 12px;
  border: 2px dashed #9fb8cc;
  border-radius: 12px;
  background: #f7fbff;
  text-align: center;
  cursor: pointer;
  transition: border-color 0.2s ease, background 0.2s ease;
}
#updateModal .mp-dropzone:hover,
#updateModal .mp-dropzone:focus-visible,
#updateModal .mp-dropzone.is-dragover {
  border-color: #1769aa;
  background: #eaf3fb;
  outline: none;
}
#updateModal .mp-drop-inner strong {
  display: block;
  font-size: 14px;
  color: #12355f;
}
#updateModal .mp-drop-inner span {
  display: block;
  margin-top: 2px;
  font-size: 12px;
  color: #687985;
}
</style>
<div class="page mp-request-page">
  <?php if ($pageError!==''): ?><div class="mp-alert error" role="alert"><?=mpText($pageError)?></div><?php endif; ?>
  <?php if ($pageSuccess!==''): ?><div class="mp-alert success" role="status"><?=mpText($pageSuccess)?></div><?php endif; ?>
  <?php if ($pageWarning!==''): ?><div class="mp-alert warning" role="alert"><?=mpText($pageWarning)?></div><?php endif; ?>

  <?php if ($request && $pageError===''): ?>
    <a class="mp-back-top" href="maintenance_task.php"><span aria-hidden="true">←</span> Back to My Tasks</a>

    <main class="mp-request-shell">
      <header class="mp-page-banner">
        <div>
          <h1>Request Details</h1>
          <p>MAINTENANCE PERSONNEL PORTAL · BARANGAY GULOD</p>
        </div>
        <div class="mp-user-chip">
          <span><?=mpText($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Maintenance Personnel')?></span>
          <b>MAINTENANCE</b>
        </div>
      </header>

      <section class="mp-request-id-card<?= $isRejected ? ' is-rejected' : '' ?>">
        <div>
          <span class="mp-kicker">REQUEST ID</span>
          <h2><?=mpText($request['display_id'] ?? $request['request_id'])?></h2>
          <p><?=mpText($request['concern'] ?? 'Maintenance Request')?></p>
        </div>
        <div class="mp-request-id-actions">
          <button class="mp-btn" type="button" id="openUpdateModal" style="<?= $isRejected ? 'display:none' : '' ?>">Update Maintenance Request</button>
          <button class="mp-btn mp-btn-request-item" type="button" id="openItemRequestModal">Request an Item</button>
          <button class="mp-btn-reject" type="button" id="openRejectModal" style="<?= $canReject ? '' : 'display:none' ?>">Reject Request</button>
          <span class="mp-status"><?=mpText($request['status'] ?? 'Assigned')?></span>
        </div>
      </section>

      <section class="mp-progress-card">
        <h2 class="mp-section-title">Request Progress</h2>
        <?php
          $currentStatus = strtolower(trim((string)($request['status'] ?? 'Pending')));
          $steps = [
            ['label'=>'Submitted', 'done'=>true],
            ['label'=>'Assigned', 'done'=>in_array($currentStatus, ['assigned','in progress','completed','fail to fix'], true)],
            ['label'=>'In Progress', 'done'=>in_array($currentStatus, ['in progress','completed'], true), 'active'=>$currentStatus==='in progress'],
            ['label'=>'Completed', 'done'=>$currentStatus==='completed', 'active'=>$currentStatus==='completed']
          ];
        ?>
        <ol class="mp-progress-steps">
          <?php foreach ($steps as $i=>$step): ?>
            <li class="<?=!empty($step['active'])?'active':(!empty($step['done'])?'done':'')?> <?=($currentStatus==='fail to fix' && $i===2)?'failed':''?>">
              <span class="mp-step-dot"><?=!empty($step['done'])?'✓':''?></span>
              <strong><?=mpText($step['label'])?></strong>
              <small><?php
                if ($i===0) echo !empty($request['date_reported']) ? mpText(date('M j · g:i A', strtotime($request['date_reported']))) : 'Submitted';
                elseif ($i===1) echo !empty($request['date_assigned']) ? mpText(date('M j · g:i A', strtotime($request['date_assigned']))) : '—';
                elseif ($i===2) echo !empty($request['date_started']) ? mpText(date('M j · g:i A', strtotime($request['date_started']))) : '—';
                else echo !empty($request['date_completed']) ? mpText(date('M j · g:i A', strtotime($request['date_completed']))) : '—';
              ?></small>
            </li>
          <?php endforeach; ?>
        </ol>
        <?php if ($currentStatus==='fail to fix'): ?><p class="mp-fail-note">Latest result: Fail to Fix</p><?php endif; ?>
      </section>

      <div class="mp-detail-columns">
        <div class="mp-detail-main">
          <section class="mp-panel">
            <h2 class="mp-section-title">Maintenance Details</h2>
            <div class="mp-detail-grid">
              <div class="mp-detail-field"><span>Concern</span><strong><?=mpText($request['concern']??'—')?></strong></div>
              <div class="mp-detail-field"><span>Category</span><strong><?=mpText($request['equipment_category']??$request['category']??'—')?></strong></div>
              <div class="mp-detail-field"><span>Facility</span><strong><?=mpText($lookups['facility']??'—')?></strong></div>
              <div class="mp-detail-field"><span>Equipment</span><strong><?=mpText($lookups['equipment']??'—')?></strong></div>
              <div class="mp-detail-field"><span>Specific Area</span><strong><?=mpText(trim(($lookups['floor']??'').' · '.($lookups['room']??''), ' ·') . (!empty($request['specific_area']) ? ' · '.$request['specific_area'] : ''))?></strong></div>
              <div class="mp-detail-field"><span>Priority</span><strong><?=mpText($request['priority']??'—')?></strong></div>
              <div class="mp-detail-field"><span>Requested By</span><strong><?=mpText($lookups['reporter']??'—')?></strong></div>
              <div class="mp-detail-field"><span>Date Reported</span><strong><?=mpText(!empty($request['date_reported'])?date('M j, Y g:i A',strtotime($request['date_reported'])):'—')?></strong></div>
              <div class="mp-detail-field mp-detail-wide"><span>Reported Description</span><p><?=nl2br(mpText($request['description']??'No description provided.'))?></p></div>
              <?php if ($linkedAssetId!==''): ?>
                  <div class="mp-detail-field mp-detail-wide">
                      <span>LifeCycleTrack asset evidence</span>
                      <strong><?=mpText($request['external_equipment_name']??$request['external_facility_name']??'Linked asset')?></strong>
                      <?php if ($evidenceRows): ?>
                          <ul><?php foreach ($evidenceRows as [$label,$at,$detail]): ?>
                              <li><?=mpText($label)?><?= $at!==''?' · '.mpText($at):'' ?> · <?=mpText($detail)?></li>
                          <?php endforeach; ?></ul>
                          <a href="?id=<?=rawurlencode($requestId)?>&amp;evidence_csv=1">Export evidence as CSV</a>
                      <?php else: ?><p>Asset evidence is pending.</p><?php endif; ?>
                  </div>
              <?php endif; ?>
            </div>
          </section>

          <section class="mp-panel mp-maintenance-updates">
            <div class="mp-panel-heading">
              <div><h2 class="mp-section-title">Maintenance Updates</h2><p>Work progress and notes recorded for this request.</p></div>
            </div>
            <?php if (!$updates): ?>
              <div class="mp-empty">No maintenance updates have been submitted yet.</div>
            <?php else: foreach ($updates as $up): ?>
              <article class="mp-update-card">
                <div class="mp-update-meta">
                  <strong class="mp-update-author"><?=mpText($up['author_name']??'Maintenance Personnel')?></strong>
                  <div class="mp-update-meta-right">
                    <time><?=mpText(!empty($up['created_at'])?date('M j, Y · g:i A',strtotime($up['created_at'])):'')?></time>
                    <span class="mp-update-status"><?=mpText($up['update_status']?:'Update')?></span>
                  </div>
                </div>
                <h3><?=mpText($up['title'])?></h3>
                <p class="mp-update-description"><?=nl2br(mpText($up['description']))?></p>
                <?php if (!empty($up['photo_url'])): ?>
                  <a class="mp-update-photo" href="<?=mpText($up['photo_url'])?>" target="_blank" rel="noopener" aria-label="Open maintenance update picture">
                    <img src="<?=mpText($up['photo_url'])?>" alt="Maintenance progress photo">
                  </a>
                <?php endif; ?>
              </article>
            <?php endforeach; endif; ?>
          </section>
        </div>

        <aside class="mp-detail-side">
          <section class="mp-panel">
            <h2 class="mp-section-title">Tool Tip</h2>
            <div class="mp-condition-tip">
              <span class="mp-condition-tip-label">LifeCycleTrack condition recommendation</span>
              <p><?=mpText($conditionRecommendation['text'])?></p>
              <?php if ($conditionRecommendation['condition']!==''): ?><p class="mp-condition-tip-meta">Latest condition: <strong><?=mpText($conditionRecommendation['condition'])?></strong> · <?=mpText((string)$conditionRecommendation['count'])?> recorded assessment(s)</p><?php endif; ?>
              <?php if ($conditionRecommendation['history']): ?><ul><?php foreach ($conditionRecommendation['history'] as $item): ?><li><?=mpText($item['at']??'Date not provided')?> · <?=mpText($item['label']??'Condition assessment')?></li><?php endforeach; ?></ul><?php endif; ?>
              <p class="mp-condition-tip-note">Advisory only. Inspect the asset and use your professional judgment; record your observed condition in the update form.</p>
            </div>
          </section>

          <section class="mp-panel">
            <h2 class="mp-section-title">Reported Photo</h2>
            <?php if (!empty($request['image_path'])): $originalPhoto=mpSignedUrl((string)$request['image_path']); ?>
              <?php if ($originalPhoto!==''): ?>
                <a class="mp-reported-photo" href="<?=mpText($originalPhoto)?>" target="_blank" rel="noopener"><img src="<?=mpText($originalPhoto)?>" alt="Original maintenance report photo"></a>
                <p class="mp-photo-hint">Select the photo to view it in full size.</p>
              <?php else: ?><p class="mp-photo-hint">The reported photo is currently unavailable.</p><?php endif; ?>
            <?php else: ?><p class="mp-photo-hint">No photo was attached to the original request.</p><?php endif; ?>
          </section>

        </aside>
      </div>
    </main>

    <div class="mp-overlay" id="updateModal" style="display:<?= $showUpdateModal ? 'flex' : 'none' ?>" role="dialog" aria-modal="true" aria-labelledby="updateModalTitle">
      <div class="mp-modal">
        <div class="mp-modal-head"><div><h2 id="updateModalTitle">Update Maintenance Request</h2><p><?=mpText($request['display_id']??$request['request_id'])?></p></div><button type="button" class="mp-x" id="closeUpdateModal" aria-label="Close">&times;</button></div>
        <form method="POST" enctype="multipart/form-data" id="maintenanceUpdateForm">
          <input type="hidden" name="request_id" value="<?=mpText($requestId)?>">
          <input type="hidden" name="form_action" value="update">
          <label class="mp-label" for="updateStatus">Status <span>*</span></label>
          <select id="updateStatus" name="update_status" required><option value="">Select status</option><option value="In Progress">In Progress</option><option value="Completed">Completed</option><option value="Fail to Fix">Fail to Fix</option></select>
          <input type="hidden" name="update_csrf" value="<?=mpText($updateCsrf)?>">
          <input type="hidden" name="update_operation" value="<?=mpText($operationId)?>">
          <?php if ($linkedAsset): ?>
              <label for="observedCondition">Observed LifeCycleTrack condition (optional)</label>
              <select id="observedCondition" name="observed_condition">
                  <option value="">No new observation</option>
                  <?php foreach (['Good','Fair','Poor'] as $condition): ?>
                      <option value="<?=mpText($condition)?>" <?=($_POST['observed_condition']??'')===$condition?'selected':''?>><?=mpText($condition)?></option>
                  <?php endforeach; ?>
              </select>
              <input type="hidden" name="observed_asset_version" value="<?=mpText($_POST['observed_asset_version']??$linkedAsset['source_updated_at'])?>">
          <?php endif; ?>
          <label class="mp-label" for="updateTitle">Title <span>*</span></label>
          <input id="updateTitle" name="update_title" type="text" maxlength="200" required value="<?=mpText($request['concern']??'')?>" placeholder="e.g. Replaced damaged power cable">
          <label class="mp-label" for="updateDescription">Description <span>*</span></label>
          <textarea id="updateDescription" name="update_description" rows="3" required placeholder="Describe the work done, findings, or reason it could not be fixed..."></textarea>
          <span class="mp-label">Add Picture <small>(optional · JPG, PNG, WEBP · max 5 MB)</small></span>
          <div class="mp-dropzone" id="mpDropzone" tabindex="0" role="button" aria-describedby="mpPhotoName">
            <input id="updatePhoto" name="update_photo" type="file" accept="image/jpeg,image/png,image/webp" hidden>
            <div class="mp-drop-inner">
              <strong>Drag a photo here</strong>
              <span>or click to browse</span>
            </div>
          </div>
          <div id="mpPhotoName" class="mp-photo-name">No picture selected</div>
          <div class="mp-modal-actions"><button type="button" class="mp-cancel" id="cancelUpdateModal">Cancel</button><button type="submit" class="mp-btn" id="saveMaintenanceUpdate">Save Update</button></div>
        </form>
      </div>
    </div>

    <div class="mp-overlay" id="itemRequestModal" style="display:<?= $showItemRequestModal ? 'flex' : 'none' ?>" role="dialog" aria-modal="true" aria-labelledby="itemRequestModalTitle">
      <div class="mp-modal">
        <div class="mp-modal-head"><div><h2 id="itemRequestModalTitle">Request an Item</h2><p><?=mpText($request['display_id']??$request['request_id'])?></p></div><button type="button" class="mp-x" id="closeItemRequestModal" aria-label="Close">&times;</button></div>
        <?php if ($itemRequestError!==''): ?><div class="mp-alert error" role="alert"><?=mpText($itemRequestError)?></div><?php endif; ?>
        <form method="POST" id="itemRequestForm">
          <input type="hidden" name="request_id" value="<?=mpText($requestId)?>">
          <input type="hidden" name="form_action" value="request_item">
          <input type="hidden" name="csrf_token" value="<?=mpText($itemRequestCsrf)?>">
          <label class="mp-label" for="requestItemId">Item <span>*</span></label>
          <select id="requestItemId" name="item_id" required>
            <option value="">Select an item</option>
            <?php foreach ($bodegaItems as $bodegaItem): ?>
              <option value="<?=mpText($bodegaItem['item_id']??'')?>" <?=($itemRequestValues['item_id']===(string)($bodegaItem['item_id']??''))?'selected':''?>>
                <?=mpText($bodegaItem['name']??'Item')?> · <?=mpText(ucfirst((string)($bodegaItem['item_type']??'')))?> · <?= bodegaAvailableQty($bodegaItem) ?> in stock
              </option>
            <?php endforeach; ?>
          </select>
          <?php if (!$bodegaItems): ?><p class="mp-item-request-hint"><?=mpText(bodegaSetError()??'No Storage Unit items are currently available.')?></p><?php endif; ?>
          <label class="mp-label" for="requestItemQty">Quantity <span>*</span></label>
          <input id="requestItemQty" name="qty" type="number" min="1" value="<?=mpText($itemRequestValues['qty'])?>" required>
          <label class="mp-label" for="requestItemRemarks">Remarks</label>
          <textarea id="requestItemRemarks" name="remarks" rows="3" maxlength="180" placeholder="Add a note for the treasurer (optional)"><?=mpText($itemRequestValues['remarks'])?></textarea>
          <div class="mp-modal-actions"><button type="button" class="mp-cancel" id="cancelItemRequestModal">Cancel</button><button type="submit" class="mp-btn" id="submitItemRequest" <?= !$bodegaItems?'disabled':'' ?>>Submit Request</button></div>
        </form>
      </div>
    </div>

    <div class="mp-overlay" id="rejectModal" style="display:none" role="dialog" aria-modal="true" aria-labelledby="rejectModalTitle">
      <div class="mp-modal">
        <div class="mp-modal-head"><div><h2 id="rejectModalTitle">Reject Maintenance Request</h2><p><?=mpText($request['display_id']??$request['request_id'])?></p></div><button type="button" class="mp-x" id="closeRejectModal" aria-label="Close">&times;</button></div>
        <form method="POST" id="rejectRequestForm">
          <input type="hidden" name="request_id" value="<?=mpText($requestId)?>">
          <input type="hidden" name="form_action" value="reject">

          <div id="rejectStep1">
            <label class="mp-label" for="rejectReason">Why are you rejecting this request? <span>*</span></label>
            <textarea id="rejectReason" name="reject_reason" rows="5" required minlength="5" placeholder="Explain why this request cannot be accepted..."></textarea>
            <div class="mp-modal-actions"><button type="button" class="mp-cancel" id="cancelRejectModal">Cancel</button><button type="button" class="mp-btn-reject" id="rejectNext">Continue</button></div>
          </div>

          <div id="rejectStep2" style="display:none">
            <p class="mp-label">Are you sure you want to reject this request?</p>
            <div class="mp-modal-actions"><button type="button" class="mp-cancel" id="rejectBack2">Back</button><button type="button" class="mp-btn-reject" id="rejectConfirm2">Yes, continue</button></div>
          </div>

          <div id="rejectStep3" style="display:none">
            <p class="mp-label">Final confirmation: this marks the request as Rejected and saves your reason.</p>
            <div class="mp-modal-actions"><button type="button" class="mp-cancel" id="rejectBack3">Back</button><button type="submit" class="mp-btn-reject" id="saveRejectRequest">Confirm Rejection</button></div>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>
</div>
<script>
document.addEventListener('DOMContentLoaded',()=>{
 const modal=document.getElementById('updateModal'); if(!modal)return;
 const open=()=>{modal.style.display='flex';document.body.style.overflow='hidden';};
 const close=()=>{modal.style.display='none';document.body.style.overflow='';};
 if(modal.style.display==='flex') document.body.style.overflow='hidden';
 document.getElementById('openUpdateModal').addEventListener('click',open);
 document.getElementById('closeUpdateModal').addEventListener('click',close);
 document.getElementById('cancelUpdateModal').addEventListener('click',close);
 modal.addEventListener('click',e=>{if(e.target===modal)close();});
 document.addEventListener('keydown',e=>{if(e.key==='Escape')close();});
 document.getElementById('maintenanceUpdateForm').addEventListener('submit',()=>{const b=document.getElementById('saveMaintenanceUpdate');b.disabled=true;b.textContent='Saving...';});

 const itemRequestModal=document.getElementById('itemRequestModal');
 const openItemRequest=()=>{itemRequestModal.style.display='flex';document.body.style.overflow='hidden';};
 const closeItemRequest=()=>{itemRequestModal.style.display='none';document.body.style.overflow='';};
 document.getElementById('openItemRequestModal').addEventListener('click',openItemRequest);
 document.getElementById('closeItemRequestModal').addEventListener('click',closeItemRequest);
 document.getElementById('cancelItemRequestModal').addEventListener('click',closeItemRequest);
 itemRequestModal.addEventListener('click',e=>{if(e.target===itemRequestModal)closeItemRequest();});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'&&itemRequestModal.style.display==='flex')closeItemRequest();});
 if(itemRequestModal.style.display==='flex') document.body.style.overflow='hidden';
 document.getElementById('itemRequestForm').addEventListener('submit',()=>{const b=document.getElementById('submitItemRequest');b.disabled=true;b.textContent='Submitting...';});

 /* ---- Photo drop zone: drag a file in, click to browse, or press Enter ---- */
 const dropzone=document.getElementById('mpDropzone');
 const photoInput=document.getElementById('updatePhoto');
 const photoName=document.getElementById('mpPhotoName');
 const allowedTypes=['image/jpeg','image/png','image/webp'];
 const maxBytes=5*1024*1024;
 const setPhoto=file=>{
   if(!file){photoName.textContent='No picture selected';return;}
   if(!allowedTypes.includes(file.type)){photoInput.value='';photoName.textContent='Upload a JPG, PNG, or WEBP image.';return;}
   if(file.size>maxBytes){photoInput.value='';photoName.textContent='Photo must not exceed 5 MB.';return;}
   const dt=new DataTransfer(); dt.items.add(file); photoInput.files=dt.files;
   photoName.textContent=file.name;
 };
 dropzone.addEventListener('click',()=>photoInput.click());
 dropzone.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();photoInput.click();}});
 ['dragenter','dragover'].forEach(ev=>dropzone.addEventListener(ev,e=>{e.preventDefault();dropzone.classList.add('is-dragover');}));
 ['dragleave','drop'].forEach(ev=>dropzone.addEventListener(ev,e=>{e.preventDefault();dropzone.classList.remove('is-dragover');}));
 dropzone.addEventListener('drop',e=>setPhoto(e.dataTransfer.files[0]));
 photoInput.addEventListener('change',()=>setPhoto(photoInput.files[0]));
 // Stop the browser from opening a photo dropped outside the zone
 window.addEventListener('dragover',e=>e.preventDefault());
 window.addEventListener('drop',e=>e.preventDefault());

 const rejectModal=document.getElementById('rejectModal');
 const rejectForm=document.getElementById('rejectRequestForm');
 const rejectSteps=[document.getElementById('rejectStep1'),document.getElementById('rejectStep2'),document.getElementById('rejectStep3')];
 const showRejectStep=n=>rejectSteps.forEach((s,i)=>{s.style.display=i===n?'block':'none';});
 const openReject=()=>{showRejectStep(0);rejectModal.style.display='flex';document.body.style.overflow='hidden';};
 const closeReject=()=>{rejectModal.style.display='none';document.body.style.overflow='';};
 document.getElementById('openRejectModal').addEventListener('click',openReject);
 document.getElementById('closeRejectModal').addEventListener('click',closeReject);
 document.getElementById('cancelRejectModal').addEventListener('click',closeReject);
 rejectModal.addEventListener('click',e=>{if(e.target===rejectModal)closeReject();});
 document.addEventListener('keydown',e=>{if(e.key==='Escape')closeReject();});
 document.getElementById('rejectNext').addEventListener('click',()=>{if(rejectForm.reportValidity())showRejectStep(1);});
 document.getElementById('rejectBack2').addEventListener('click',()=>showRejectStep(0));
 document.getElementById('rejectConfirm2').addEventListener('click',()=>showRejectStep(2));
 document.getElementById('rejectBack3').addEventListener('click',()=>showRejectStep(1));
 rejectForm.addEventListener('submit',()=>{const b=document.getElementById('saveRejectRequest');b.disabled=true;b.textContent='Rejecting...';});
});
</script>
<?php renderFoot(); ?>
</html>
<script src="<?= e(appAssetUrl('assets/js/LoadingOverlay.js')) ?>"></script>
