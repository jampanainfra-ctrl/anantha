<?php
require_once __DIR__.'/_bootstrap.php';
api_require_admin('bookings');api_require_db();
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
if (isset($_GET['penalty_id'])) {
    $penaltyId = filter_var($_GET['penalty_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $fileName = $_GET['file'] ?? '';
    if (!$penaltyId || !is_string($fileName) || !preg_match('/^[a-z0-9_.-]+\.(?:pdf|jpe?g|png|webp)$/iD', $fileName)) {
        json_response(['ok' => false, 'error' => 'Attachment not found.'], 404);
    }
    ensure_event_inspection_schema();
    $path = 'uploads/penalties/' . $fileName;
    $stmt = db()->prepare('SELECT attachment_path FROM event_penalties WHERE id=? AND attachment_path=?
        UNION ALL SELECT attachment_path FROM event_penalty_attachments WHERE penalty_id=? AND attachment_path=? LIMIT 1');
    $stmt->execute([$penaltyId, $path, $penaltyId, $path]);
    $root = realpath(__DIR__ . '/../uploads/penalties');
    $file = $stmt->fetchColumn() ? realpath(__DIR__ . '/../' . $path) : false;
    if (!$file || !$root || dirname($file) !== $root || !is_file($file)) {
        json_response(['ok' => false, 'error' => 'Attachment not found.'], 404);
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
    if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
        json_response(['ok' => false, 'error' => 'Unsupported attachment.'], 415);
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($file));
    $download = $mime === 'application/pdf' && ($_GET['preview'] ?? '') !== '1';
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $fileName . '"');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') readfile($file);
    exit;
}
$stmt=db()->prepare('SELECT aadhaar_image FROM event_bookings WHERE id=?');$stmt->execute([(int)($_GET['booking_id'] ?? 0)]);
$path=(string)$stmt->fetchColumn();$root=realpath(__DIR__.'/../uploads/clients');$file=$path!==''?realpath(__DIR__.'/../'.$path):false;
if(!$root||!$file||!str_starts_with(str_replace('\\','/',$file),str_replace('\\','/',$root).'/')||!is_file($file))json_response(['ok'=>false,'error'=>'Document not found.'],404);
$info=@getimagesize($file);$mime=$info['mime'] ?? '';
if(!in_array($mime,['image/jpeg','image/png','image/webp'],true))json_response(['ok'=>false,'error'=>'Document is not a supported image.'],415);
header('Content-Type: '.$mime);header('Content-Length: '.filesize($file));header('Content-Disposition: inline; filename="document.'.image_type_to_extension($info[2],false).'"');readfile($file);
