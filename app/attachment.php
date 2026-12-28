<?php
declare(strict_types=1);
if (!defined('ATLAS_ROUTE')) { http_response_code(404); exit; } // Page ouverte seulement par router.php.
require_once __DIR__ . '/../functions.php';

// Sert une pièce jointe après vérification de l'accès à la carte.
$user = require_login();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$whiteboardId = filter_input(INPUT_GET, 'wb', FILTER_VALIDATE_INT) ?: 0;
$avatar = is_string($_GET['avatar'] ?? null) ? $_GET['avatar'] : '';
if ($avatar !== '') {
    // Photo de profil : pour toute personne connectée. Son nom change à chaque nouvelle photo.
    $stmt = db()->prepare("SELECT avatar AS stored_name, 'photo' AS filename FROM users WHERE avatar = ? LIMIT 1");
    $stmt->execute([$avatar]);
    $attachment = $stmt->fetch();
    $allowed = (bool)$attachment;
} elseif ($whiteboardId > 0) {
    // Image collée sur un tableau blanc : accessible aux membres du tableau.
    $stmt = db()->prepare("SELECT id, project_id, stored_name, mime, 'image' AS filename FROM whiteboard_images WHERE id = ? LIMIT 1");
    $stmt->execute([$whiteboardId]);
    $attachment = $stmt->fetch();
    $allowed = $attachment && project_access((int)$attachment['project_id'], (int)$user['id']);
} else {
    $stmt = db()->prepare('SELECT * FROM attachments WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $attachment = $stmt->fetch();
    if ($attachment && isset($_GET['cover']) && $attachment['cover_name']) $attachment = ['stored_name' => $attachment['cover_name'], 'filename' => 'couverture'] + $attachment;
    $allowed = $attachment && task_access((int)$attachment['task_id'], (int)$user['id']);
}
$path = $attachment && preg_match('/^[a-f0-9]{32}$/', (string)$attachment['stored_name']) ? UPLOAD_DIR . DIRECTORY_SEPARATOR . $attachment['stored_name'] : '';
if (!$allowed || !is_file($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Fichier introuvable.');
}
if ($avatar !== '' || isset($_GET['cover'])) $attachment['mime'] = (string)(@getimagesize($path)['mime'] ?? '');
$isImage = isset(UPLOAD_IMAGE_TYPES[$attachment['mime']]);
$download = isset($_GET['download']) || !$isImage;
$filename = str_replace(['"', "\\", "\r", "\n"], '', (string)$attachment['filename']);
header_remove('Pragma');
header('Cache-Control: private, max-age=86400');
header('Content-Type: ' . ($isImage ? $attachment['mime'] : 'application/octet-stream'));
header('Content-Length: ' . (string)filesize($path));
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^\x20-\x7E]/', '_', $filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
readfile($path);
