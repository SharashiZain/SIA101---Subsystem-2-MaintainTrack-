<?php
declare(strict_types=1);
require_once __DIR__ . '/../../Components/layout.php';
require_once __DIR__ . '/../../includes/supabase_client.php';
require_once __DIR__ . '/../../includes/PriorityScore.php';
require_once __DIR__ . '/../../includes/DuplicateReport.php';
if (session_status() === PHP_SESSION_NONE) session_start();

function maintenanceRequest(string $method, string $endpoint, ?array $payload = null, array $extraHeaders = []): array {
    if (SUPABASE_URL === '' || SUPABASE_SECRET_KEY === '' || !function_exists('curl_init')) {
        return ['success'=>false,'status'=>0,'data'=>null,'error'=>'Supabase configuration or PHP cURL is missing.'];
    }
    $url = rtrim(SUPABASE_URL, '/') . '/rest/v1/' . ltrim($endpoint, '/');
    $headers = ['apikey: '.SUPABASE_SECRET_KEY, 'Content-Type: application/json', 'Accept: application/json'];
    if (!str_starts_with(SUPABASE_SECRET_KEY, 'sb_secret_')) $headers[] = 'Authorization: Bearer '.SUPABASE_SECRET_KEY;
    foreach ($extraHeaders as $header) $headers[] = $header;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CUSTOMREQUEST=>strtoupper($method), CURLOPT_HTTPHEADER=>$headers, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>45]);
    if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES));
    $body = curl_exec($ch); $curlError = curl_error($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false || $curlError !== '') return ['success'=>false,'status'=>$status,'data'=>null,'error'=>$curlError ?: 'Request failed.'];
    $decoded = json_decode($body, true);
    return ['success'=>$status>=200 && $status<300,'status'=>$status,'data'=>$decoded,'error'=>($status<200 || $status>=300) ? (is_array($decoded) ? ($decoded['message']??$decoded['hint']??$decoded['details']??$body) : $body) : null];
}
function mrEscape($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function mrGet(string $endpoint): array { $r=maintenanceRequest('GET',$endpoint); return ($r['success'] && is_array($r['data'])) ? $r['data'] : []; }
function mrSubmissionId(): string {
    $hex = bin2hex(random_bytes(16));
    return substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20);
}
function mrSavedCatalog(string $entity): array {
    $records = [];
    $after = '';
    do {
        $path = 'external_asset_snapshots?select=external_asset_id,external_asset_tag,payload,received_at'
            . '&external_system=eq.LifeCycleTrack&entity_type=eq.' . $entity
            . '&deleted_at=is.null&order=external_asset_id.asc&limit=250';
        if ($after !== '') $path .= '&external_asset_id=gt.' . rawurlencode($after);
        $result = maintenanceRequest('GET',$path);
        if (!$result['success'] || !is_array($result['data'])) {
            error_log('MaintainTrack could not read its saved ' . $entity . ' catalog.');
            break;
        }
        $page = $result['data'];
        foreach ($page as $row) {
            $after = (string) $row['external_asset_id'];
            $payload = $row['payload'] ?? [];
            if (strtolower((string)($payload['lifecycle_status'] ?? '')) === 'disposed'
                || !empty($payload['disposed_at']) || empty($payload['name'])) continue;
            $records[] = $row;
        }
    } while ($page !== [] && $after !== '');
    return $records;
}
function reportNormalizeCategory($category): string {
    $value = trim((string) $category);
    return strtolower(preg_replace('/[^a-z]/i', '', $value)) === 'nonelectrical' ? 'Non-Electrical' : $value;
}
function reportFloorChoice($value): string {
    $text = strtolower(trim((string) $value));
    $text = preg_replace('/[^a-z0-9]+/i', ' ', $text) ?? '';
    if (preg_match('/\bground\b|\bground floor\b|\bgf\b/', $text)) return 'ground';
    if (preg_match('/\b(?:2nd|second|2)\s*(?:floor|f)?\b/', $text)) return '2nd';
    if (preg_match('/\b(?:3rd|third|3)\s*(?:floor|f)?\b/', $text)) return '3rd';
    if (preg_match('/\b(?:4th|fourth|4)\s*(?:floor|f)?\b/', $text)) return '4th';
    return '';
}
function mrUpload(string $path, string $tmp, string $mime): array {
    $url=rtrim(SUPABASE_URL,'/').'/storage/v1/object/report-images/'.implode('/',array_map('rawurlencode',explode('/',$path)));
    $bytes=file_get_contents($tmp); if ($bytes===false) return ['success'=>false,'error'=>'Unable to read uploaded image.'];
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>'POST',CURLOPT_POSTFIELDS=>$bytes,CURLOPT_HTTPHEADER=>['apikey: '.SUPABASE_SECRET_KEY,'Authorization: Bearer '.SUPABASE_SECRET_KEY,'Content-Type: '.$mime,'x-upsert: false'],CURLOPT_TIMEOUT=>60]);
    $body=curl_exec($ch); $err=curl_error($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body===false || $err!=='') return ['success'=>false,'error'=>$err ?: 'Storage upload failed.'];
    if ($status<200 || $status>=300) { $j=json_decode($body,true); return ['success'=>false,'error'=>is_array($j)?($j['message']??$j['error']??$body):$body]; }
    return ['success'=>true];
}
// Removes an uploaded image from storage (used when the database insert fails after the photo was already uploaded).
function mrDeleteUpload(string $path): bool {
    if (!defined('SUPABASE_URL') || !defined('SUPABASE_SECRET_KEY')) return false;
    $url=rtrim(SUPABASE_URL,'/').'/storage/v1/object/report-images/'.implode('/',array_map('rawurlencode',explode('/',$path)));
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_HTTPHEADER=>['apikey: '.SUPABASE_SECRET_KEY,'Authorization: Bearer '.SUPABASE_SECRET_KEY],CURLOPT_TIMEOUT=>30]);
    curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    return $status>=200 && $status<300;
}

$error=''; $success=$_SESSION['maintenance_request_success']??''; unset($_SESSION['maintenance_request_success']);
$_SESSION['report_csrf'] ??= bin2hex(random_bytes(32));
$submittedId = (string) ($_POST['submission_id'] ?? '');
$validSubmissionId = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $submittedId);
$submissionId = $validSubmissionId ? $submittedId : mrSubmissionId();

/* Pre-check called by the page's JavaScript before the form is sent (keeps the chosen photo). */
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_GET['check_duplicate'])) {
    if (($_SESSION['role'] ?? '') !== 'regular' || !hash_equals($_SESSION['report_csrf'], (string) ($_POST['report_csrf'] ?? ''))) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['check_failed'=>true]);
        exit;
    }
    $dup=findDuplicateReport(function(string $e): ?array { $r=maintenanceRequest('GET',$e); return ($r['success'] && is_array($r['data'])) ? $r['data'] : null; },trim((string)($_POST['room_id']??'')),trim((string)($_POST['equipment_id']??'')),(string)($_POST['concern']??''));
    header('Content-Type: application/json');
    echo json_encode($dup ? ['duplicate'=>true,'label'=>duplicateReportLabel($dup),'concern'=>$dup['concern'],'display_id'=>$dup['display_id'],'progress'=>duplicateReportProgress($dup),'handled'=>duplicateReportIsHandled($dup)] : ['duplicate'=>false,'check_failed'=>!empty($GLOBALS['duplicateCheckFailed'])]);
    exit;
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    $concern=reportUppercase((string)($_POST['concern']??''));
    $equipmentCategory=reportNormalizeCategory($_POST['equipment_category']??'');
    $facilitySelection=trim((string)($_POST['facility_id']??''));
    $manualLocation=$facilitySelection==='unlisted';
    $reportedLocation=trim((string)($_POST['reported_location']??''));
    $reportedEquipment=trim((string)($_POST['reported_equipment']??''));
    $isExternalFacility=str_starts_with($facilitySelection,'external:');
    $externalFacilityId=$isExternalFacility?substr($facilitySelection,9):'';
    $facilityId=$isExternalFacility||$manualLocation?'':$facilitySelection;
    $mappedFacilityId='';
    $floorId=trim((string)($_POST['floor_id']??''));
    $floorChoice=trim((string)($_POST['floor_choice']??''));
    $roomId=trim((string)($_POST['room_id']??''));
    $equipmentSelection=trim((string)($_POST['equipment_id']??''));
    $isExternalEquipment=str_starts_with($equipmentSelection,'external:');
    $externalEquipmentId=$isExternalEquipment?substr($equipmentSelection,9):'';
    $equipmentId=$isExternalEquipment?'':$equipmentSelection;
    $description=reportUppercase((string)($_POST['description']??''));
    $date=trim((string)($_POST['date_reported']??date('Y-m-d')));

    if (!$validSubmissionId || !hash_equals($_SESSION['report_csrf'], (string) ($_POST['report_csrf'] ?? ''))) {
        $error='This form expired. Review your entries and submit again.';
    } elseif ($concern==='' || !in_array($equipmentCategory,['Electrical','Non-Electrical'],true) || $facilitySelection==='' || !in_array($floorChoice,['ground','2nd','3rd','4th'],true) || (!$isExternalFacility && !$manualLocation && !$floorId) || $description==='' || $date==='') {
        $error='Please complete all required fields.';
    }
    if ($error==='' && $manualLocation && ($reportedLocation==='' || mb_strlen($reportedLocation)>200 || mb_strlen($reportedEquipment)>120
        || $floorId!=='' || $roomId!=='' || $equipmentSelection!=='')) {
        $error='Describe the unlisted location in up to 200 characters and the optional equipment in up to 120 characters.';
    }
    if ($equipmentCategory!=='Electrical' && ($equipmentId!=='' || $isExternalEquipment)) $error='Equipment can only be selected for an Electrical concern.';
    if ($isExternalEquipment && !$isExternalFacility) $error='LifeCycleTrack equipment must be selected with its LifeCycleTrack facility.';

    $currentUsername=(string)($_SESSION['username']??$_SESSION['user']??''); $currentUser=null;
    if ($error==='' && $currentUsername==='') $error='Your session has expired. Please log in again.';
    if ($error==='') {
        $user=maintenanceRequest('GET','users?username=eq.'.rawurlencode($currentUsername).'&select=user_id,username,full_name,role,status&limit=1');
        if (!$user['success'] || empty($user['data'][0])) $error='Unable to identify the logged-in user. Please sign in again.';
        else {
            $currentUser=$user['data'][0];
            if (($currentUser['role']??'')!=='regular') $error='Only Regular Users can submit maintenance requests.';
            elseif (($currentUser['status']??'')!=='Active') $error='Your account is inactive. Contact the administrator.';
        }
    }

    if ($error==='') {
        $existing=mrGet('maintenance_requests?select=display_id&reported_by=eq.'.rawurlencode($currentUser['user_id'])
            .'&submission_id=eq.'.rawurlencode($submissionId).'&limit=1');
        if (!empty($existing[0]['display_id'])) {
            $_SESSION['maintenance_request_success']='Maintenance request '.$existing[0]['display_id'].' submitted successfully.';
            header('Location: '.$_SERVER['PHP_SELF'], true, 303);
            exit;
        }
    }

    $facility=$floor=$room=$selectedEquipment=$selectedExternalEquipment=null;
    $externalEquipmentName=null;
    if ($error==='' && $isExternalFacility) {
        $r=maintenanceRequest('GET','external_asset_snapshots?select=external_asset_id,payload&external_system=eq.LifeCycleTrack&entity_type=eq.facility&external_asset_id=eq.'.rawurlencode($externalFacilityId).'&deleted_at=is.null&limit=1');
        $externalFacility=$r['data'][0]??null;
        $externalPayload=is_array($externalFacility['payload']??null)?$externalFacility['payload']:[];
        $externalFacilityName=trim((string)($externalPayload['name']??''));
        if (!$externalFacility || $externalFacilityName==='' || reportFloorChoice($externalPayload['location']??'')!==$floorChoice
            || strtolower((string)($externalPayload['lifecycle_status']??''))==='disposed' || !empty($externalPayload['disposed_at'])) {
            $error='The saved facility changed. Select another location or choose Asset or location not listed.';
        }
        else $facility=['name'=>$externalFacilityName];
        if ($error==='' && ($floorId!=='' || $roomId!=='')) $error='LifeCycleTrack locations are matched at facility level; refresh and select the facility again.';
        if ($error==='' && $isExternalEquipment) {
            $r=maintenanceRequest('GET','external_asset_snapshots?select=external_asset_id,external_asset_tag,payload,deleted_at&external_system=eq.LifeCycleTrack&entity_type=eq.equipment&external_asset_id=eq.'.rawurlencode($externalEquipmentId).'&deleted_at=is.null&limit=1');
            $selectedExternalEquipment=$r['data'][0]??null;
            $externalEquipmentPayload=is_array($selectedExternalEquipment['payload']??null)?$selectedExternalEquipment['payload']:[];
            if (!$selectedExternalEquipment || (string)($externalEquipmentPayload['facility_id']??'')!==$externalFacilityId
                || strtolower((string)($externalEquipmentPayload['lifecycle_status']??''))==='disposed'
                || !empty($externalEquipmentPayload['disposed_at'])) {
                $error='The selected LifeCycleTrack equipment is no longer available at this facility. Refresh and select it again.';
            } else {
                $externalEquipmentName=trim((string)($externalEquipmentPayload['name']??''));
                if ($externalEquipmentName==='') $error='The selected LifeCycleTrack equipment has no valid name.';
            }
        }
    } elseif ($error==='' && !$manualLocation) {
        $r=maintenanceRequest('GET','facilities?select=facility_id,name&facility_id=eq.'.rawurlencode($facilityId).'&limit=1');
        $facility=$r['data'][0]??null;
        $r=maintenanceRequest('GET','facility_floors?select=floor_id,facility_id,name,code&floor_id=eq.'.rawurlencode($floorId).'&facility_id=eq.'.rawurlencode($facilityId).'&limit=1');
        $floor=$r['data'][0]??null;
        if ($roomId!=='') {
            $r=maintenanceRequest('GET','facility_rooms?select=room_id,floor_id,name&room_id=eq.'.rawurlencode($roomId).'&floor_id=eq.'.rawurlencode($floorId).'&limit=1');
            $room=$r['data'][0]??null;
        }
        if ($floor && reportFloorChoice(($floor['name']??'').' '.($floor['code']??''))!==$floorChoice) $floor=null;
        $mappedFacilityId=$facilityId;
        if ($equipmentId!=='') {
            $roomFilter=$roomId!==''?'room_id=eq.'.rawurlencode($roomId):'room_id=is.null';
            $r=maintenanceRequest('GET','equipment?select=equipment_id,display_id,name,type,category,facility_id,floor_id,room_id,status&equipment_id=eq.'.rawurlencode($equipmentId).'&facility_id=eq.'.rawurlencode($facilityId).'&floor_id=eq.'.rawurlencode($floorId).'&'.$roomFilter.'&status=eq.Active&limit=1');
            $selectedEquipment=$r['data'][0]??null;
        }
        if (!$facility || !$floor || ($roomId!=='' && !$room) || ($equipmentId!=='' && !$selectedEquipment)) $error='The selected Facility / Room, Floor, or Equipment does not match the Registry. Please select again.';
    }

    $dateTimestamp=null;
    if ($error==='') {
        $dt=DateTime::createFromFormat('!Y-m-d',$date,new DateTimeZone('Asia/Manila'));
        if (!$dt || $dt->format('Y-m-d')!==$date) $error='Please enter a valid date.';
        else $dateTimestamp=$dt->format('Y-m-d\T00:00:00+08:00');
    }

    // Same concern already open for this equipment/room? Ask the user to confirm (the page normally asks first via JavaScript).
    if ($error==='' && ($_POST['confirm_duplicate']??'')!=='1') {
        $dup=findDuplicateReport(function(string $e): ?array { $r=maintenanceRequest('GET',$e); return ($r['success'] && is_array($r['data'])) ? $r['data'] : null; },$roomId,$equipmentId,$concern);
        if ($dup) $error='This concern was already reported: '.duplicateReportLabel($dup).'. '.duplicateReportProgress($dup).' If your problem is different, press Submit Request again and choose "Submit anyway".';
    }

    $imagePath=null;
    if ($error==='' && isset($_FILES['photo']) && $_FILES['photo']['error']!==UPLOAD_ERR_NO_FILE) {
        $file=$_FILES['photo'];
        if ($file['error']!==UPLOAD_ERR_OK) $error='The photo could not be uploaded.';
        elseif ($file['size']>5*1024*1024) $error='Photo must not exceed 5 MB.';
        else {
            $finfo=new finfo(FILEINFO_MIME_TYPE); $mime=$finfo->file($file['tmp_name']);
            $exts=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            if (!isset($exts[$mime])) $error='Photo must be JPG, PNG, or WEBP.';
            else {
                $imagePath='maintenance-reports/'.$submissionId.'_'.bin2hex(random_bytes(8)).'.'.$exts[$mime];
                $up=mrUpload($imagePath,$file['tmp_name'],$mime);
                if (!$up['success']) { $error='Photo upload failed: '.($up['error']??'Unknown storage error.'); $imagePath=null; }
            }
        }
    }

    if ($error==='') {
        // Preserve the existing request_category enum while storing the user's exact equipment category separately.
        $requestCategory=$equipmentCategory==='Electrical'?'Electrical':'Equipment';
        $saved=null;

        // Priority level comes from the priority score (Components/PriorityScore.php), not a fixed value.
        // If anything goes wrong while scoring, fall back to Medium so the report can still be submitted.
        $autoPriority='Medium';
        try {
            $since=gmdate('Y-m-d\TH:i:s\Z', time() - PRIORITY_RECURRENCE_WINDOW_DAYS * 86400);
            $recentRows=[];
            // Recurrence is counted per equipment, so with no equipment selected there is nothing to compare.
            $recent=$equipmentId!=='' ? maintenanceRequest('GET','maintenance_requests?select=request_id,equipment_id,date_reported&equipment_id=eq.'.rawurlencode($equipmentId).'&date_reported=gte.'.rawurlencode($since)) : ['success'=>false,'data'=>[]];
            foreach (($recent['success'] && is_array($recent['data'])) ? $recent['data'] : [] as $rr) {
                $recentRows[]=['id'=>(string)($rr['request_id']??''),'equipment_id'=>(string)($rr['equipment_id']??''),'date_reported'=>$rr['date_reported']??''];
            }
            $scored=priorityAutoLevel([
                'id'=>'NEW','facility'=>(string)($facility['name']??''),'room'=>(string)($room['name']??''),
                'equipment_id'=>$equipmentId,'date_reported'=>$dateTimestamp,
                'equipment_name'=>(string)($selectedEquipment['name']??''),'equipment_type'=>(string)($selectedEquipment['type']??''),
                'concern'=>$concern
            ],$recentRows);
            $autoPriority=$scored['level'];
        } catch (Throwable $e) { $autoPriority='Medium'; }

        $payload=[
                'concern'=>$concern, 'description'=>$description,
                'category'=>$requestCategory, 'equipment_category'=>$equipmentCategory,
                'priority'=>$autoPriority, 'facility_id'=>$facilityId!==''?$facilityId:null,
                'external_facility_id'=>$isExternalFacility?$externalFacilityId:null,
                'external_equipment_id'=>$isExternalEquipment?$externalEquipmentId:null,
                'floor_id'=>$floorId!==''?$floorId:null, 'room_id'=>$roomId!==''?$roomId:null,
                'equipment_id'=>$equipmentId!==''?$equipmentId:null,
                'image_path'=>$imagePath, 'date_reported'=>$dateTimestamp, 'reported_floor'=>$floorChoice,
                'reported_location'=>$manualLocation?$reportedLocation:null,
                'reported_equipment'=>$manualLocation && $equipmentCategory==='Electrical' && $reportedEquipment!==''?$reportedEquipment:null,
        ];
        $saved=maintenanceRequest('POST','rpc/maintain_submit_report',[
            'p_reporter'=>$currentUser['user_id'], 'p_submission'=>$submissionId, 'p_report'=>$payload,
        ]);
        if (!$saved['success']) {
            $error='Unable to submit maintenance request. '.($saved['error']??'Please check the database migration and try again.');
            // A transport failure can occur after commit. Preserve any potentially linked upload.
            if ($imagePath && $saved['status']>=400 && $saved['status']<500) mrDeleteUpload($imagePath);
        } else {
            $created=$saved['data'];
            if ($imagePath && ($created['duplicate']??false) && ($created['image_path']??null)!==$imagePath) mrDeleteUpload($imagePath);
            $_SESSION['maintenance_request_success']='Maintenance request '.$created['display_id'].' submitted successfully.';
            header('Location: '.$_SERVER['PHP_SELF'], true, 303); exit;
        }
    }
}

$facilities=mrGet('facilities?select=facility_id,name,code&order=name.asc');
$externalFacilities=mrSavedCatalog('facility');
$externalEquipment=mrSavedCatalog('equipment');
$floors=mrGet('facility_floors?select=floor_id,facility_id,name,code&order=name.asc');
$rooms=mrGet('facility_rooms?select=room_id,floor_id,name,code&order=name.asc');
$equipment=mrGet('equipment?select=equipment_id,display_id,name,type,category,facility_id,floor_id,room_id,status&status=eq.Active&order=name.asc');

?>
<!DOCTYPE html>
<html lang="en" <?= function_exists('rolePreferenceAttributes') ? rolePreferenceAttributes('regular') : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MaintainTrack | Maintenance Request</title>
    <link rel="stylesheet" href="<?= e(appAssetUrl('assets/css/base.css')) ?>">
    <link rel="stylesheet" href="<?= e(appAssetUrl('assets/css/ToastNotifications.css')) ?>">
    <link rel="stylesheet" href="<?= e(appAssetUrl('assets/css/regular/regular_Report.css')) ?>">
    <style>
        /* Keep the original Report UI and make the upload area clickable. */
        .upload-box { position:relative; min-height:155px; width:100%; border:2px dashed #b7d0e0; border-radius:10px; background:linear-gradient(180deg,#f9fcfe,#eef5fa); overflow:hidden; }
        .upload-box .upload-click-area { box-sizing:border-box; position:relative; z-index:3; width:100%; min-height:155px; max-height:190px; padding:14px; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:10px; cursor:pointer; user-select:none; }
        .upload-box .upload-click-area:hover { background:rgba(255,255,255,.45); }
        .upload-box input[type=file] { position:absolute; width:1px; height:1px; opacity:0; pointer-events:none; }
        .upload-icon svg { width:38px; height:38px; fill:none; stroke:currentColor; stroke-width:1.6; }
        .upload-text { display:flex; flex-direction:column; align-items:center; text-align:center; gap:4px; }
        .selected-file { position:absolute; z-index:5; left:14px; right:14px; bottom:12px; display:flex; align-items:center; justify-content:space-between; gap:10px; padding:9px 12px; background:#fff; border:1px solid #d6e2ec; border-radius:8px; box-shadow:0 3px 10px rgba(0,0,0,.08); }
        .selected-file[hidden] { display:none !important; }
        .file-name { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
        .view-image-btn { flex:0 0 auto; cursor:pointer; }
        .upload-preview { width:auto !important; height:auto !important; max-width:100% !important; max-height:120px !important; display:none; border-radius:8px; object-fit:contain; flex:0 1 auto; }
        .form-hint { display:block; margin-top:5px; color:#718096; font-size:11px; }
        .inline-message { margin-bottom:20px; padding:14px 18px; border-radius:10px; font-size:13px; font-weight:600; }
        .inline-message.error { background:#fdecec; border:1px solid #efb4b4; color:#a33a3a; }
        .inline-message.success { background:#eaf8ef; border:1px solid #a9d8b8; color:#247a3d; }
        #concern, #description { text-transform:uppercase; }
        .report-feedback-actions { gap:10px; }
        .report-feedback-actions button.secondary { background:#e5e7eb !important; color:#374151; }
        .report-feedback-modal { position:fixed; inset:0; z-index:10010; display:flex; align-items:center; justify-content:center; padding:20px; background:rgba(15,23,42,.58); }
        .report-feedback-modal[hidden] { display:none !important; }
        .report-feedback-card { width:min(430px,100%); background:#fff; border-radius:16px; padding:30px 28px 24px; text-align:center; box-shadow:0 22px 60px rgba(0,0,0,.22); animation:reportModalIn .18s ease-out; }
        .report-feedback-icon { width:58px; height:58px; margin:0 auto 16px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:30px; font-weight:700; }
        .report-feedback-modal.warning .report-feedback-icon { color:#a86408; background:#fff3d9; }
        .report-feedback-modal.success .report-feedback-icon { color:#237a42; background:#e5f7eb; }
        .report-feedback-modal.error .report-feedback-icon { color:#a83333; background:#fde8e8; }
        .report-feedback-card h3 { margin:0 0 9px; color:#1f2937; font-size:20px; }
        .report-feedback-card p { margin:0; color:#64748b; font-size:14px; line-height:1.6; overflow-wrap:anywhere; }
        .report-feedback-actions { margin-top:24px; display:flex; justify-content:center; }
        .report-feedback-actions button { min-width:105px; border:0; border-radius:8px; padding:11px 22px; background:#1769aa; color:#fff; font-weight:600; cursor:pointer; }
        .report-feedback-modal.warning .report-feedback-actions button { background:#a86408; }
        .report-feedback-modal.success .report-feedback-actions button { background:#237a42; }
        .report-feedback-modal.error .report-feedback-actions button { background:#a83333; }
        @keyframes reportModalIn { from { opacity:0; transform:translateY(7px) scale(.98); } to { opacity:1; transform:translateY(0) scale(1); } }
        .image-modal { position:fixed; inset:0; z-index:9999; display:flex; align-items:center; justify-content:center; padding:20px; background:rgba(15,23,42,.78); }
        .image-modal[hidden] { display:none !important; }
        .image-modal-content { position:relative; max-width:min(900px,95vw); max-height:90vh; }
        .image-modal-content img { display:block; max-width:100%; max-height:85vh; border-radius:10px; background:#fff; }
        .close-image-modal { position:absolute; top:-14px; right:-14px; width:36px; height:36px; border:0; border-radius:50%; background:#fff; color:#1f2937; font-size:25px; cursor:pointer; }
        .description-group { margin-top: 2px; }
        .photo-group { margin-top: 18px; width: 100%; }
        .photo-group .upload-box, .photo-group .upload-click-area { box-sizing: border-box; width: 100%; }
        .photo-group .upload-preview { max-width: 100%; max-height: 120px; object-fit: contain; }
        @media(max-width:650px) { .form-row { gap:14px; } }
        /* Locked (dependent) dropdowns: greyed out until the field they depend on is chosen. Clicking one sends the user to the missing field. */
        .select-wrap { position:relative; width:100%; }
        .select-guard { display:none; position:absolute; inset:0; z-index:2; }
        .select-wrap.locked .select-guard { display:block; }
        .form-group select:disabled { background-color:#f1f5f9 !important; color:#94a3b8; opacity:1; }
        .form-group.is-locked label { color:#94a3b8; }
        #equipment_group[hidden] { display:none !important; }
        #unlisted_location_fields[hidden],
        #reported_equipment_group[hidden] { display:none !important; }
        /* Full-screen loading overlay: blurs the whole page while the request is being submitted. */
        .loading-overlay { position:fixed; inset:0; z-index:99999; display:flex; align-items:center; justify-content:center; background:rgba(15,23,42,.35); -webkit-backdrop-filter:blur(8px); backdrop-filter:blur(8px); }
        .loading-overlay[hidden] { display:none !important; }
        .loading-overlay img { width:220px; height:220px; }
        /* Section titles with a reset button pinned to the far right. */
        .section-title-row { display:flex; align-items:center; justify-content:space-between; gap:10px; }
        .section-reset-btn { display:inline-flex; align-items:center; justify-content:center; flex:0 0 auto; width:30px; height:30px; margin-left:auto; padding:0; border:1px solid #b7d0e0; border-radius:8px; background:#fff; color:#1769aa; cursor:pointer; transition:background .15s, border-color .15s; }
        .section-reset-btn:hover { background:#eef5fa; border-color:#1769aa; }
        .section-reset-btn:focus-visible { outline:2px solid #1769aa; outline-offset:2px; }
        .section-reset-btn svg { width:16px; height:16px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }

        /* Date calendar: replaces the browser's default date field. */
        .date-picker { position:relative; width:100%; }
        .date-picker input[type=text] { width:100%; box-sizing:border-box; padding-right:46px; cursor:pointer; }
        .date-toggle { position:absolute; top:50%; right:8px; transform:translateY(-50%); width:32px; height:32px; display:flex; align-items:center; justify-content:center; padding:0; border:0; border-radius:8px; background:transparent; color:#1769aa; cursor:pointer; transition:background .18s ease; }
        .date-toggle:hover { background:#e4effa; }
        .date-toggle:focus-visible { outline:2px solid #1769aa; outline-offset:1px; }
        .date-toggle svg { width:18px; height:18px; fill:none; stroke:currentColor; stroke-width:2; stroke-linecap:round; stroke-linejoin:round; }
        .date-popup { position:absolute; top:calc(100% + 8px); left:0; z-index:50; width:100%; min-width:290px; box-sizing:border-box; padding:14px; background:#fff; border:1px solid #d9e1e8; border-radius:14px; box-shadow:0 16px 40px rgba(15,35,55,.18); animation:datePop .16s ease-out; }
        .date-popup[hidden] { display:none; }
        @keyframes datePop { from { opacity:0; transform:translateY(-4px); } to { opacity:1; transform:translateY(0); } }
        .date-popup-head { display:flex; align-items:center; justify-content:space-between; margin-bottom:12px; }
        .date-month-label { font-size:15px; font-weight:800; color:#153c66; }
        .date-nav { width:32px; height:32px; padding:0; border:1px solid #d9e1e8; border-radius:8px; background:#fff; color:#334155; font-size:18px; line-height:1; cursor:pointer; transition:background .18s ease, border-color .18s ease, color .18s ease; }
        .date-nav:hover:not(:disabled) { background:#eef5fa; border-color:#9dbfe0; color:#1769aa; }
        .date-nav:disabled { background:#f4f7fa; color:#a3b0bd; border-color:#e6ecf1; cursor:not-allowed; }
        .date-weekdays, .date-days { display:grid; grid-template-columns:repeat(7,1fr); gap:4px; }
        .date-weekdays span { text-align:center; padding:4px 0 6px; font-size:11px; font-weight:800; color:#71839a; text-transform:uppercase; }
        .date-day { height:36px; padding:0; border:1px solid transparent; border-radius:10px; background:transparent; color:#334155; font:inherit; font-size:13px; font-weight:700; cursor:pointer; transition:background .18s ease, color .18s ease, border-color .18s ease; }
        .date-day:hover:not(:disabled):not(.selected) { background:#e4effa; border-color:#9dbfe0; color:#1769aa; }
        .date-day.today { border-color:#9dbfe0; }
        .date-day.selected { background:linear-gradient(135deg,#1769aa,#1d4f91); color:#fff; box-shadow:0 6px 14px rgba(23,105,170,.3); }
        .date-day:disabled { color:#c3ccd6; cursor:not-allowed; }
        .date-popup-foot { display:flex; justify-content:center; margin-top:12px; padding-top:10px; border-top:1px solid #e6eef4; }
        .date-today-btn { border:0; background:transparent; color:#1769aa; font:inherit; font-size:12px; font-weight:800; cursor:pointer; padding:6px 12px; border-radius:8px; }
        .date-today-btn:hover { background:#e4effa; }
    </style>
</head>
<body>
<div class="loading-overlay" id="loadingOverlay" hidden role="status" aria-live="polite" aria-label="Submitting your request">
    <img src="<?= e(appAssetUrl('assets/images/loading.svg')) ?>" alt="Loading">
</div>
<?php include __DIR__ . '/../../Components/regular_navbar.php'; ?>
<main class="page">

    <form class="report-card" id="reportForm" method="POST" enctype="multipart/form-data" novalidate>
        <input type="hidden" name="submission_id" value="<?=mrEscape($submissionId)?>">
        <input type="hidden" name="report_csrf" value="<?=mrEscape($_SESSION['report_csrf'])?>">
        <input type="hidden" name="confirm_duplicate" id="confirmDuplicate" value="0">
        <?php renderPageHeader('My Report', 'Maintenance Reporting Portal · Barangay Gulod', 'regular'); ?>

        <?php if ($error !== ''): ?><div class="inline-message error" id="serverErrorFallback"><?=mrEscape($error)?></div><?php endif; ?>
    <?php if ($success !== ''): ?><div class="inline-message success" id="serverSuccessFallback"><?=mrEscape($success)?></div><?php endif; ?>
    <?php if (!$facilities && !$externalFacilities): ?>
        <div class="inline-message error">No facilities are registered yet. Add a MaintainTrack facility or wait for a LifeCycleTrack facility reference to sync.</div>
    <?php elseif (!$facilities && $externalFacilities): ?>
        <div class="inline-message">The facility choices below are read-only LifeCycleTrack references. Floors, rooms, and equipment are optional for these requests.</div>
    <?php endif; ?>


        <div class="section-title section-title-row">
            <span>Maintenance Concern Details</span>
            <button type="button" class="section-reset-btn" id="resetDetailsBtn" aria-label="Reset Maintenance Concern Details" title="Reset this section">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"></path><polyline points="3 3 3 9 9 9"></polyline></svg>
            </button>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="concern">Maintenance Concern <span>*</span></label>
                <input type="text" id="concern" name="concern" maxlength="200" required placeholder="e.g. Air conditioner is not cooling" value="<?=mrEscape($_POST['concern']??'')?>">
            </div>
            <div class="form-group">
                <label for="equipment_category">Concern / Equipment Category <span>*</span></label>
                <select id="equipment_category" name="equipment_category" required>
                    <option value="" disabled hidden style="display:none" <?=($_POST['equipment_category']??'')===''?'selected':''?>>Select category</option>
                    <option value="Electrical" <?=($_POST['equipment_category']??'')==='Electrical'?'selected':''?>>Electrical</option>
                    <option value="Non-Electrical" <?=reportNormalizeCategory($_POST['equipment_category']??'')==='Non-Electrical'?'selected':''?>>Non-Electrical</option>
                </select>
            </div>
        </div>

        <div class="section-title section-title-row">
            <span>Facility & Equipment Reference</span>
            <button type="button" class="section-reset-btn" id="resetFacilityBtn" aria-label="Reset Facility and Equipment Reference" title="Reset this section">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7"></path><polyline points="3 3 3 9 9 9"></polyline></svg>
            </button>
        </div>

        <div class="form-row">
            <div class="form-group">
                <label for="facility_select">Facility <span>*</span></label>
                <div class="select-wrap"><select id="facility_select" required><option value="" disabled selected hidden style="display:none">Select facility</option></select><div class="select-guard"></div></div>
            </div>
            <div class="form-group">
                <label for="floor_choice">Floor <span>*</span></label>
                <div class="select-wrap"><select id="floor_choice" name="floor_choice" required><option value="" disabled selected hidden style="display:none">Select a facility first</option></select><div class="select-guard"></div></div>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="location_selection">Room / Location <span>*</span></label>
                <div class="select-wrap"><select id="location_selection"><option value="" disabled selected hidden style="display:none">Select a floor first</option></select><div class="select-guard"></div></div>
                <input type="hidden" id="facility_id" name="facility_id" value="<?=mrEscape($_POST['facility_id']??'')?>">
                <input type="hidden" id="mapped_facility_id" value="">
                <input type="hidden" id="floor_id" name="floor_id" value="<?=mrEscape($_POST['floor_id']??'')?>">
                <input type="hidden" id="room_id" name="room_id" value="<?=mrEscape($_POST['room_id']??'')?>">
                <small id="facility_sync_hint" class="form-hint" aria-live="polite"></small>
            </div>
            <div class="form-group" id="equipment_group" <?=($_POST['equipment_category']??'')==='Electrical'?'':'hidden'?>>
                <label for="equipment_id">Equipment <span style="font-weight:400;">(optional)</span></label>
                <div class="select-wrap"><select id="equipment_id" name="equipment_id"><option value="" disabled selected hidden style="display:none">Select equipment (optional)</option></select><div class="select-guard"></div></div>
                <small class="form-hint" id="equipment_hint">Equipment is optional for Electrical concerns.</small>
            </div>
        </div>
        <div class="form-row" id="unlisted_location_fields" hidden>
            <div class="form-group">
                <label for="reported_location">Describe the location <span>*</span></label>
                <input type="text" id="reported_location" name="reported_location" maxlength="200" value="<?=mrEscape($_POST['reported_location']??'')?>" disabled>
                <small class="form-hint">An admin will review the location and link the request to a registered asset.</small>
            </div>
            <div class="form-group" id="reported_equipment_group" hidden>
                <label for="reported_equipment">Equipment name or tag (optional)</label>
                <input type="text" id="reported_equipment" name="reported_equipment" maxlength="120" value="<?=mrEscape($_POST['reported_equipment']??'')?>" disabled>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label for="date_display">Date <span>*</span></label>
                <div class="date-picker" id="datePicker" data-max="<?=date('Y-m-d')?>">
                    <input type="hidden" id="date_reported" name="date_reported" value="<?=mrEscape($_POST['date_reported']??date('Y-m-d'))?>">
                    <input type="text" id="date_display" required readonly autocomplete="off" placeholder="Select date" aria-haspopup="dialog" aria-expanded="false" aria-controls="datePopup">
                    <button type="button" class="date-toggle" id="dateToggle" aria-label="Open calendar">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                    </button>

                    <div class="date-popup" id="datePopup" role="dialog" aria-label="Choose date" hidden>
                        <div class="date-popup-head">
                            <button type="button" class="date-nav" id="datePrevMonth" aria-label="Previous month">‹</button>
                            <span class="date-month-label" id="dateMonthLabel"></span>
                            <button type="button" class="date-nav" id="dateNextMonth" aria-label="Next month">›</button>
                        </div>
                        <div class="date-weekdays" aria-hidden="true"><span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span></div>
                        <div class="date-days" id="dateDays"></div>
                        <div class="date-popup-foot">
                            <button type="button" class="date-today-btn" id="dateTodayBtn">Today</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="form-group" aria-hidden="true"></div>
        </div>
        <div class="form-group description-group">
            <label for="description">Description <span>*</span></label>
            <textarea id="description" name="description" rows="5" required placeholder="Describe the problem in detail..."><?=mrEscape($_POST['description']??'')?></textarea>
        </div>
        <div class="form-group photo-group">
            <label for="photo">Photo <span style="font-weight:400;">(optional)</span></label>
            <div class="upload-box" id="uploadBox">
                <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp">
                <label for="photo" class="upload-click-area" id="uploadClickArea">
                    <div class="upload-icon" id="uploadIcon"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="3" width="14" height="18" rx="2"></rect><circle cx="9" cy="9" r="1.5"></circle><path d="M6.5 18l4.5-5 2.5 3 2-2.5 2 4.5"></path></svg></div>
                    <div class="upload-text" id="uploadText"><strong>Click to upload</strong><span>Attach a photo of the problem (optional)</span></div>
                    <img id="uploadPreview" class="upload-preview" alt="Selected photo preview">
                </label>
                <div class="selected-file" id="selectedFile" hidden><span class="file-name" id="fileName"></span><button type="button" class="view-image-btn" id="viewImageBtn">View</button></div>
            </div>
            <small class="form-hint">JPG, PNG, or WEBP · Maximum 5 MB</small>
        </div>
        <div class="form-actions">
            <button type="button" class="cancel-button" id="cancelButton">Cancel</button>
            <button type="submit" class="submit-button" id="submitButton">Submit Request</button>
        </div>
    </form>
</main>

<div class="image-modal" id="imageModal" hidden>
    <div class="image-modal-content">
        <button type="button" class="close-image-modal" id="closeImageModal" aria-label="Close image preview">&times;</button>
        <img id="imageModalPreview" src="" alt="Selected photo preview">
    </div>
</div>

<div class="report-feedback-modal warning" id="duplicateModal" hidden role="dialog" aria-modal="true" aria-labelledby="duplicateTitle">
    <div class="report-feedback-card">
        <div class="report-feedback-icon">!</div>
        <h3 id="duplicateTitle">This concern may already be reported</h3>
        <p id="duplicateText"></p>
        <div class="report-feedback-actions">
            <button type="button" class="secondary" id="duplicateCancel">Cancel</button>
            <button type="button" id="duplicateProceed">Submit anyway</button>
        </div>
    </div>
</div>

<div class="report-feedback-modal" id="reportFeedbackModal" hidden role="dialog" aria-modal="true" aria-labelledby="reportFeedbackTitle">
    <div class="report-feedback-card">
        <div class="report-feedback-icon" id="reportFeedbackIcon">!</div>
        <h3 id="reportFeedbackTitle">Notice</h3>
        <p id="reportFeedbackText"></p>
        <div class="report-feedback-actions"><button type="button" id="reportFeedbackOk">OK</button></div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const mrFacilities = <?=json_encode($facilities,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const mrFloors = <?=json_encode($floors,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const mrRooms = <?=json_encode($rooms,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const mrEquipment = <?=json_encode($equipment,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const mrExternalFacilities = <?=json_encode($externalFacilities,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const mrExternalEquipment = <?=json_encode($externalEquipment,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const oldLocation = <?=json_encode(($_POST['facility_id']??'')==='unlisted' ? ['unlisted'] : (str_starts_with((string)($_POST['facility_id']??''),'external:') ? ['external',substr((string)$_POST['facility_id'],9)] : ['local',(string)($_POST['facility_id']??''),(string)($_POST['floor_id']??''),(string)($_POST['room_id']??'')]),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const oldEquipment = <?=json_encode((string)($_POST['equipment_id']??''))?>;

    const category = document.getElementById('equipment_category');
    const facility = document.getElementById('facility_id');
    const facilitySelect = document.getElementById('facility_select');
    const mappedFacility = document.getElementById('mapped_facility_id');
    const floor = document.getElementById('floor_id');
    const room = document.getElementById('room_id');
    const floorChoice = document.getElementById('floor_choice');
    const locationSelection = document.getElementById('location_selection');
    const equipmentGroup = document.getElementById('equipment_group');
    const equipment = document.getElementById('equipment_id');
    const unlistedFields = document.getElementById('unlisted_location_fields');
    const reportedLocation = document.getElementById('reported_location');
    const reportedEquipment = document.getElementById('reported_equipment');
    const reportedEquipmentGroup = document.getElementById('reported_equipment_group');
    const facilitySyncHint = document.getElementById('facility_sync_hint');
    const oldFacilityChoice = <?=json_encode((string)($_POST['facility_id']??''),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const oldFloorChoice = <?=json_encode((string)($_POST['floor_choice']??''),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;

    const FLOOR_LABELS = { ground: 'Ground Floor', '2nd': '2nd Floor', '3rd': '3rd Floor', '4th': '4th Floor' };
    const STANDARD_FLOORS = ['ground', '2nd', '3rd', '4th'];

    function lastSynced(value) {
        const date = new Date(value);
        return !value || Number.isNaN(date.getTime()) ? 'Sync time unavailable' : 'Last synced ' + date.toLocaleString();
    }

    // Order matters: Facility -> Floor -> Room / Location.
    const lockDefs = [
        { select: floorChoice, needs: [facilitySelect] },
        { select: locationSelection, needs: [floorChoice] },
        { select: equipment, needs: [category, floorChoice, locationSelection] }
    ];
    lockDefs.forEach(d => {
        d.group = d.select.closest('.form-group');
        d.wrap  = d.select.closest('.select-wrap');
        d.guard = d.wrap.querySelector('.select-guard');
        d.label = d.group.querySelector('label');
    });
    function firstMissing(d) { return d.needs.find(el => !el.value) || null; }
    function syncLocks() {
        const electrical = category.value === 'Electrical';
        const unlisted = facility.value === 'unlisted';
        equipmentGroup.hidden = !electrical || unlisted;
        unlistedFields.hidden = !unlisted;
        reportedLocation.disabled = !unlisted;
        reportedLocation.required = unlisted;
        reportedEquipment.disabled = !unlisted || !electrical;
        reportedEquipmentGroup.hidden = reportedEquipment.disabled;
        locationSelection.required = !unlisted;
        lockDefs.forEach(d => {
            const locked = !!firstMissing(d)
                || (d.select === floorChoice && floorChoice.dataset.hasOptions === 'false')
                || (d.select === locationSelection && locationSelection.dataset.hasOptions === 'false')
                || (d.select === equipment && !electrical);
            d.select.disabled = locked;
            d.group.classList.toggle('is-locked', locked);
            d.wrap.classList.toggle('locked', locked);
        });
    }
    function flagField(el) {
        el.style.setProperty('border-color', '#d9534f', 'important');
        el.style.setProperty('box-shadow', '0 0 0 3px rgba(217,83,79,.18)', 'important');
        el.addEventListener('change', function clearFlag() {
            el.style.removeProperty('border-color');
            el.style.removeProperty('box-shadow');
            el.removeEventListener('change', clearFlag);
        });
    }
    function redirectTo(el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        el.focus({ preventScroll: true });
        flagField(el);
    }
    lockDefs.forEach(d => {
        const onLockedClick = function (e) {
            const missing = firstMissing(d);
            if (!missing) return;
            e.preventDefault();
            redirectTo(missing);
        };
        d.guard.addEventListener('click', onLockedClick);
        d.label.addEventListener('click', onLockedClick);
    });

    function normalizeFloor(value) {
        const text = String(value || '').toLowerCase().replace(/[^a-z0-9]+/g, ' ');
        if (/\bground\b|\bgf\b/.test(text)) return 'ground';
        if (/\b(?:2nd|second|2)\s*(?:floor|f)?\b/.test(text)) return '2nd';
        if (/\b(?:3rd|third|3)\s*(?:floor|f)?\b/.test(text)) return '3rd';
        if (/\b(?:4th|fourth|4)\s*(?:floor|f)?\b/.test(text)) return '4th';
        return '';
    }

    function resetSelect(select, placeholder) {
        select.innerHTML = '';
        const first = document.createElement('option');
        first.value = ''; first.textContent = placeholder; first.disabled = true; first.hidden = true; first.style.display = 'none'; first.selected = true;
        select.appendChild(first);
    }

    function updateEquipment(selected='') {
        const electrical = category.value === 'Electrical';
        equipmentGroup.hidden = !electrical;
        const equipmentHint = document.getElementById('equipment_hint');
        resetSelect(equipment, electrical ? 'Select equipment (optional)' : 'Equipment is only available for Electrical concerns');
        if (!electrical || !locationSelection.value || facility.value === 'unlisted') {
            equipment.value = '';
            syncLocks();
            return;
        }
        if (facility.value.startsWith('external:')) {
            const externalId = facility.value.slice(9);
            const matches = mrExternalEquipment.filter(x => {
                const p=x.payload||{};
                return String(p.facility_id||'')===externalId
                    && String(p.lifecycle_status||'').toLowerCase()!=='disposed'
                    && !p.disposed_at && !x.deleted_at;
            });
            equipmentHint.textContent = matches.length
                ? 'LifeCycleTrack references at this facility; room is unspecified.'
                : 'No LifeCycleTrack equipment is registered at this facility. You can submit without selecting equipment.';
            matches.forEach(x => {
                const p=x.payload||{}, option=document.createElement('option');
                option.value='external:'+x.external_asset_id;
                option.textContent='LifeCycleTrack · '+p.name+(x.external_asset_tag?' · '+x.external_asset_tag:'')+' · '+lastSynced(x.received_at);
                if (option.value===selected) option.selected=true;
                equipment.appendChild(option);
            });
            const none=document.createElement('option'); none.value='';
            none.textContent=matches.length?'No specific equipment':'No matching equipment — submit without equipment';
            if (!matches.length) none.selected=true;
            equipment.insertBefore(none,equipment.options[1]||null);
            syncLocks(); return;
        }
        if (!mappedFacility.value || !floor.value) {
            equipmentHint.textContent='No MaintainTrack floor record is available for local equipment at this location. You can submit without selecting equipment.';
            const none=document.createElement('option'); none.value=''; none.textContent='No matching equipment — submit without equipment'; none.selected=true;
            equipment.appendChild(none); syncLocks(); return;
        }
        const matches = mrEquipment.filter(x =>
            String(x.facility_id) === String(mappedFacility.value) &&
            String(x.floor_id) === String(floor.value) &&
            String(x.room_id || '') === String(room.value || '') &&
            String(x.status || '').toLowerCase() === 'active'
        );
        equipmentHint.textContent = matches.length
            ? 'Active MaintainTrack equipment registered at the selected facility / room is listed.'
            : 'No active equipment is registered at this facility / room. You can submit without selecting equipment.';
        matches.forEach(x => {
            const option = document.createElement('option');
            option.value = x.equipment_id;
            option.textContent = (x.display_id ? x.display_id + ' — ' : '') + x.name + (x.type ? ' (' + x.type + ')' : '');
            if (String(x.equipment_id) === String(selected)) option.selected = true;
            equipment.appendChild(option);
        });
        const none = document.createElement('option');
        none.value = ''; none.textContent = matches.length ? 'No specific equipment' : 'No matching equipment — submit without equipment';
        if (matches.length === 0) none.selected = true;
        equipment.insertBefore(none, equipment.options[1] || null);
        syncLocks();
    }

    function floorChoiceOf(record) {
        return normalizeFloor((record.name || '') + ' ' + (record.code || ''));
    }
    function externalRecord(value) {
        const id = String(value || '').slice(9);
        return mrExternalFacilities.find(x => String(x.external_asset_id) === id) || null;
    }

    // Facility list: registered facilities from the database, LifeCycleTrack facilities, then "not listed".
    function buildFacilityOptions(selected) {
        resetSelect(facilitySelect, 'Select facility');
        mrFacilities.forEach(f => {
            const option = document.createElement('option');
            option.value = f.facility_id;
            option.textContent = f.name + (f.code ? ' (' + f.code + ')' : '');
            facilitySelect.appendChild(option);
        });
        const externalGroup = document.createElement('optgroup');
        externalGroup.label = 'LifeCycleTrack facilities';
        mrExternalFacilities.forEach(x => {
            const payload = x.payload || {};
            if (!x.external_asset_id || !payload.name || !floorChoiceOf({ name: payload.location })) return;
            const option = document.createElement('option');
            option.value = 'external:' + x.external_asset_id;
            option.textContent = payload.name + (x.external_asset_tag ? ' · ' + x.external_asset_tag : '');
            externalGroup.appendChild(option);
        });
        if (externalGroup.children.length) facilitySelect.appendChild(externalGroup);
        const unlistedOption = document.createElement('option');
        unlistedOption.value = 'unlisted';
        unlistedOption.textContent = 'Asset or location not listed';
        facilitySelect.appendChild(unlistedOption);
        facilitySelect.value = selected || '';
        if ((facilitySelect.value || '') !== (selected || '')) facilitySelect.selectedIndex = 0;
    }

    // Floors come from the facility_floors table for the chosen facility.
    function updateFloors(pick = '') {
        const value = facilitySelect.value || '';
        const choices = [];
        if (value === 'unlisted') {
            STANDARD_FLOORS.forEach(c => choices.push(c));
        } else if (value.startsWith('external:')) {
            const ext = externalRecord(value);
            const c = ext ? floorChoiceOf({ name: (ext.payload || {}).location }) : '';
            if (c) choices.push(c);
        } else if (value) {
            mrFloors.forEach(f => {
                const c = String(f.facility_id) === value ? floorChoiceOf(f) : '';
                if (c && !choices.includes(c)) choices.push(c);
            });
            choices.sort((a, b) => STANDARD_FLOORS.indexOf(a) - STANDARD_FLOORS.indexOf(b));
        }
        const placeholder = !value ? 'Select a facility first' : (choices.length ? 'Select floor' : 'No floors registered for this facility');
        resetSelect(floorChoice, placeholder);
        choices.forEach(c => {
            const option = document.createElement('option');
            option.value = c;
            option.textContent = FLOOR_LABELS[c];
            floorChoice.appendChild(option);
        });
        floorChoice.dataset.hasOptions = choices.length ? 'true' : 'false';
        const auto = value.startsWith('external:') && choices.length === 1 ? choices[0] : '';
        const chosen = pick || auto;
        if (chosen && choices.includes(chosen)) floorChoice.value = chosen;
        syncLocks();
    }

    // Rooms come from facility_rooms for the chosen floor; a floor with no rooms is used directly.
    function updateLocations(restoreLocation = '', equipmentPick = '') {
        const value = facilitySelect.value || '';
        const choice = floorChoice.value || '';
        const options = [];
        if (value.startsWith('external:') && choice) {
            const ext = externalRecord(value);
            if (ext && ext.payload && ext.payload.name) {
                options.push({ value: ['external', ext.external_asset_id], label: ext.payload.name + ' (LifeCycleTrack)' });
            }
        } else if (value && value !== 'unlisted' && choice) {
            mrFloors.forEach(f => {
                if (String(f.facility_id) !== value || floorChoiceOf(f) !== choice) return;
                const rooms = mrRooms.filter(r => String(r.floor_id) === String(f.floor_id));
                if (rooms.length) {
                    rooms.forEach(r => options.push({
                        value: ['local', value, String(f.floor_id), String(r.room_id)],
                        label: r.name + (r.code ? ' (' + r.code + ')' : '')
                    }));
                } else {
                    options.push({ value: ['local', value, String(f.floor_id), ''], label: f.name });
                }
            });
        }
        const placeholder = !value ? 'Select a facility first'
            : (value === 'unlisted' ? 'Not needed for unlisted locations'
            : (!choice ? 'Select a floor first'
            : (options.length ? 'Select room / location' : 'No rooms or locations on this floor')));
        resetSelect(locationSelection, placeholder);
        locationSelection.dataset.hasOptions = options.length ? 'true' : 'false';
        options.forEach(x => {
            const option = document.createElement('option');
            option.value = JSON.stringify(x.value);
            option.textContent = x.label;
            locationSelection.appendChild(option);
        });
        const restoreMatch = options.some(x => JSON.stringify(x.value) === restoreLocation);
        if (restoreMatch) locationSelection.value = restoreLocation;
        else if (value.startsWith('external:') && options.length === 1) locationSelection.value = JSON.stringify(options[0].value);
        applyLocation(equipmentPick);
    }

    function applyLocation(selectedEquipment = '') {
        floor.value = ''; room.value = ''; mappedFacility.value = '';
        facilitySyncHint.textContent = '';
        if (locationSelection.value) {
            try {
                const value = JSON.parse(locationSelection.value);
                if (value[0] === 'external') {
                    const snapshot = mrExternalFacilities.find(item => String(item.external_asset_id) === String(value[1]));
                    facilitySyncHint.textContent = lastSynced(snapshot?.received_at);
                } else if (value[0] === 'local') {
                    mappedFacility.value = value[1] || '';
                    floor.value = value[2] || '';
                    room.value = value[3] || '';
                }
            } catch (_) {}
        }
        updateEquipment(selectedEquipment);
    }

    function refreshFacility(floorPick = '', locationPick = '', equipmentPick = '') {
        facility.value = facilitySelect.value || '';
        mappedFacility.value = '';
        updateFloors(floorPick);
        updateLocations(locationPick, equipmentPick);
    }
    function refreshFloor() {
        updateLocations('', '');
    }

    facilitySelect.addEventListener('change', () => { clearFieldFlag(facilitySelect); refreshFacility(); });
    floorChoice.addEventListener('change', () => { clearFieldFlag(floorChoice); refreshFloor(); });
    locationSelection.addEventListener('change', () => applyLocation());
    category.addEventListener('change', () => updateEquipment());

    function clearFieldFlag(el) {
        el.style.removeProperty('border-color');
        el.style.removeProperty('box-shadow');
        el.style.borderColor = '';
    }

    // Initial state (restores values after a failed submission).
    buildFacilityOptions(oldFacilityChoice);
    refreshFacility(oldFloorChoice, JSON.stringify(oldLocation), oldEquipment);
    syncLocks();

    // Reset buttons: clear only their own section and refresh anything that depends on it.
    document.getElementById('resetDetailsBtn').addEventListener('click', function () {
        const concernEl = document.getElementById('concern');
        concernEl.value = '';
        clearFieldFlag(concernEl);
        category.selectedIndex = 0;
        clearFieldFlag(category);
        category.dispatchEvent(new Event('change'));
    });
    document.getElementById('resetFacilityBtn').addEventListener('click', function () {
        facilitySelect.selectedIndex = 0;
        clearFieldFlag(facilitySelect);
        refreshFacility();
    });
    syncLocks();

    /* ==========================================
       DATE CALENDAR (replaces the browser date field)
       The chosen day is saved in the hidden date_reported field as YYYY-MM-DD.
       Days after today cannot be picked.
       ========================================== */
    (function () {
        const MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
        const picker = document.getElementById('datePicker');
        const hidden = document.getElementById('date_reported');
        const input = document.getElementById('date_display');
        const toggle = document.getElementById('dateToggle');
        const popup = document.getElementById('datePopup');
        const grid = document.getElementById('dateDays');
        const monthLabel = document.getElementById('dateMonthLabel');
        const prevBtn = document.getElementById('datePrevMonth');
        const nextBtn = document.getElementById('dateNextMonth');

        function parseISO(s) {
            const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
            return m ? { y: +m[1], m: +m[2] - 1, d: +m[3] } : null;
        }
        function pad(n) { return String(n).padStart(2, '0'); }
        function toISO(o) { return o.y + '-' + pad(o.m + 1) + '-' + pad(o.d); }
        function toText(o) { return MONTHS[o.m] + ' ' + o.d + ', ' + o.y; }
        function key(o) { return o.y * 10000 + o.m * 100 + o.d; }

        const now = new Date();
        const maxDate = parseISO(picker.dataset.max) || { y: now.getFullYear(), m: now.getMonth(), d: now.getDate() };
        let selected = parseISO(hidden.value);
        if (selected && key(selected) > key(maxDate)) selected = maxDate;

        function setSelected(o) {
            selected = o;
            hidden.value = toISO(o);
            input.value = toText(o);
            clearFieldFlag(input);
        }
        if (selected) setSelected(selected);

        let viewY = (selected || maxDate).y;
        let viewM = (selected || maxDate).m;

        function render() {
            monthLabel.textContent = MONTHS[viewM] + ' ' + viewY;
            grid.innerHTML = '';
            const firstWeekday = new Date(viewY, viewM, 1).getDay();
            const daysInMonth = new Date(viewY, viewM + 1, 0).getDate();
            for (let i = 0; i < firstWeekday; i++) grid.appendChild(document.createElement('span'));
            for (let d = 1; d <= daysInMonth; d++) {
                const cell = { y: viewY, m: viewM, d: d };
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'date-day';
                btn.textContent = d;
                btn.title = toText(cell);
                if (key(cell) > key(maxDate)) btn.disabled = true;
                if (key(cell) === key(maxDate)) btn.classList.add('today');
                if (selected && key(cell) === key(selected)) btn.classList.add('selected');
                btn.addEventListener('click', function () { setSelected(cell); closePopup(); });
                grid.appendChild(btn);
            }
            // No going past the month that holds today.
            nextBtn.disabled = (viewY * 12 + viewM) >= (maxDate.y * 12 + maxDate.m);
        }

        function openPopup() {
            const base = selected || maxDate;
            viewY = base.y; viewM = base.m;
            render();
            popup.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }
        function closePopup() {
            popup.hidden = true;
            input.setAttribute('aria-expanded', 'false');
        }
        function togglePopup() { popup.hidden ? openPopup() : closePopup(); }

        input.addEventListener('click', togglePopup);
        toggle.addEventListener('click', togglePopup);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') { e.preventDefault(); openPopup(); }
        });
        prevBtn.addEventListener('click', function () {
            viewM--; if (viewM < 0) { viewM = 11; viewY--; }
            render();
        });
        nextBtn.addEventListener('click', function () {
            if (nextBtn.disabled) return;
            viewM++; if (viewM > 11) { viewM = 0; viewY++; }
            render();
        });
        document.getElementById('dateTodayBtn').addEventListener('click', function () {
            setSelected(maxDate);
            closePopup();
        });
        document.addEventListener('click', function (e) {
            if (!popup.hidden && !picker.contains(e.target)) closePopup();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !popup.hidden) { closePopup(); input.focus(); }
        });
    })();

    const photo=document.getElementById('photo'), selectedFile=document.getElementById('selectedFile'), fileName=document.getElementById('fileName'), uploadPreview=document.getElementById('uploadPreview'), uploadIcon=document.getElementById('uploadIcon'), uploadText=document.getElementById('uploadText');
    const imageModal=document.getElementById('imageModal'), modalPreview=document.getElementById('imageModalPreview');
    let previewUrl=null;
    photo.addEventListener('change',function(){
        const file=this.files&&this.files[0]; if(!file)return;
        if(!['image/jpeg','image/png','image/webp'].includes(file.type)){alert('Please upload a JPG, PNG, or WEBP image.');this.value='';return;}
        if(file.size>5*1024*1024){alert('Photo must not exceed 5 MB.');this.value='';return;}
        if(previewUrl)URL.revokeObjectURL(previewUrl); previewUrl=URL.createObjectURL(file); fileName.textContent=file.name;selectedFile.hidden=false;uploadPreview.src=previewUrl;uploadPreview.style.display='block';uploadIcon.style.display='none';uploadText.style.display='none';
    });
    document.getElementById('viewImageBtn').addEventListener('click',function(e){e.preventDefault();e.stopPropagation();if(previewUrl){modalPreview.src=previewUrl;imageModal.hidden=false;}});
    function closeModal(){imageModal.hidden=true;}
    document.getElementById('closeImageModal').addEventListener('click',closeModal);
    imageModal.addEventListener('click',e=>{if(e.target===imageModal)closeModal();});
    document.addEventListener('keydown',e=>{if(e.key==='Escape')closeModal();});
    document.getElementById('cancelButton').addEventListener('click',function(){if(confirm('Cancel this maintenance request and return to the dashboard?'))window.location.href='regular_dashboard.php';});

    const feedbackModal=document.getElementById('reportFeedbackModal');
    const feedbackIcon=document.getElementById('reportFeedbackIcon');
    const feedbackTitle=document.getElementById('reportFeedbackTitle');
    const feedbackText=document.getElementById('reportFeedbackText');
    function showFeedback(kind,title,message){
        feedbackModal.className='report-feedback-modal '+kind;
        feedbackIcon.textContent=kind==='success'?'✓':(kind==='warning'?'!':'×');
        feedbackTitle.textContent=title;
        feedbackText.textContent=message;
        feedbackModal.hidden=false;
        document.getElementById('reportFeedbackOk').focus();
    }
    function hideFeedback(){feedbackModal.hidden=true;}
    document.getElementById('reportFeedbackOk').addEventListener('click',hideFeedback);
    feedbackModal.addEventListener('click',e=>{if(e.target===feedbackModal)hideFeedback();});
    document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!feedbackModal.hidden)hideFeedback();});

    const serverError=<?=json_encode($error,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    const serverSuccess=<?=json_encode($success,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
    if(serverError){
        const fallback=document.getElementById('serverErrorFallback');if(fallback)fallback.style.display='none';
        showFeedback('error','Unable to submit request',serverError);
    } else if(serverSuccess){
        const fallback=document.getElementById('serverSuccessFallback');if(fallback)fallback.style.display='none';
        showFeedback('success','Request submitted successfully',serverSuccess);
    }

    // If the browser restores this page from the back/forward cache, clear the loading state.
    window.addEventListener('pageshow',function(e){
        if(e.persisted){
            document.getElementById('loadingOverlay').hidden=true;
            const b=document.getElementById('submitButton');b.disabled=false;b.textContent='Submit Request';document.getElementById('reportForm').dataset.dupChecked='';document.getElementById('confirmDuplicate').value='0';
        }
    });

    document.getElementById('reportForm').addEventListener('submit',function(e){
        let valid=true;let firstInvalid=null;
        this.querySelectorAll('[required]').forEach(field=>{
            if(!field.value.trim()){field.style.borderColor='#d9534f';valid=false;if(!firstInvalid)firstInvalid=field;}
            else field.style.borderColor='';
        });
        if(!valid){
            e.preventDefault();
            showFeedback('warning','Missing required fields','Please fill in all required fields before submitting your maintenance request.');
            if(firstInvalid)firstInvalid.focus({preventScroll:true});
            return;
        }
        // Check for an existing open report with the same concern before sending (photo stays selected).
        if(this.dataset.dupChecked==='1')return; // already checked, let the form send
        e.preventDefault();
        const form=this, btn=document.getElementById('submitButton');
        btn.disabled=true;btn.textContent='Checking...';
        const fd=new FormData();
        ['report_csrf','concern','room_id','equipment_id'].forEach(n=>fd.append(n,form.elements[n]?form.elements[n].value:''));
        fetch(window.location.pathname+'?check_duplicate=1',{method:'POST',body:fd,credentials:'same-origin'})
            .then(r=>r.json()).catch(()=>({duplicate:false,check_failed:true}))
            .then(res=>{
                btn.disabled=false;btn.textContent='Submit Request';
                if(res&&res.check_failed)console.warn('Duplicate check could not read existing requests.');
                if(res&&res.duplicate){
                    document.getElementById('duplicateTitle').textContent=res.handled?'Someone is already looking at this concern':'This concern is already reported';
                    document.getElementById('duplicateText').textContent='"'+res.concern+'" is already open as '+res.label+'. '+res.progress+' Please check My History before sending another report. If your problem is different, you can still submit it.';
                    document.getElementById('duplicateModal').hidden=false;
                } else sendForm();
            });
        function sendForm(){
            form.dataset.dupChecked='1';
            btn.disabled=true;btn.textContent='Submitting...';
            document.getElementById('loadingOverlay').hidden=false;
            form.submit();
        }
        document.getElementById('duplicateProceed').onclick=function(){document.getElementById('duplicateModal').hidden=true;document.getElementById('confirmDuplicate').value='1';sendForm();};
    });
    document.getElementById('duplicateCancel').addEventListener('click',function(){document.getElementById('duplicateModal').hidden=true;});
    document.getElementById('duplicateModal').addEventListener('click',function(e){if(e.target===this)this.hidden=true;});

    // Reports are written in ALL CAPS so the same concern is always typed the same way.
    ['concern','description'].forEach(function(id){
        const el=document.getElementById(id);if(!el)return;
        el.addEventListener('input',function(){const a=el.selectionStart,b=el.selectionEnd;el.value=el.value.toUpperCase();try{el.setSelectionRange(a,b);}catch(_){}});
        el.value=el.value.toUpperCase();
    });
});
</script>
<script>window.MT_NOTIF_USER = <?= json_encode((string) ($_SESSION['user_id'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= e(appAssetUrl('assets/js/ToastNotifications.js')) ?>"></script>
<script src="<?= e(appAssetUrl('assets/js/NotificationSound.js')) ?>"></script>
</body>
</html>
<script src="<?= e(appAssetUrl('assets/js/LoadingOverlay.js')) ?>"></script>