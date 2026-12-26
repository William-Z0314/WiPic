<?php
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/functions.php';

header('Content-Type: application/json; charset=utf-8');
sendSecurityHeaders(true);
releaseSessionLock();

$file = $_GET['file'] ?? $_POST['file'] ?? '';
if (!is_string($file) || $file === '' || strlen($file) > 512) {
    http_response_code(400);
    echo json_encode(['error' => 'No file specified']);
    exit;
}

$file = urldecode($file);
if (preg_match('/\0|[\x01-\x1F\x7F]/', $file) || strpos($file, '\\') !== false || strpos($file, ':') !== false) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid file path']);
    exit;
}
$file = str_replace(['..', '//'], '', $file);
$file = ltrim($file, '/');
if (strpos($file, 'uploads/') === 0) {
    $file = substr($file, 8);
}

$firstSeg = strtolower(strtok($file, '/'));
if (in_array($firstSeg, ['json', 'character_cards', 'scene_cards'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$uploadDirReal = realpath(__DIR__ . '/../uploads/');
if ($uploadDirReal === false) {
    http_response_code(500);
    echo json_encode(['error' => 'Upload directory missing']);
    exit;
}
$uploadDirReal = rtrim($uploadDirReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

$realPath = realpath($uploadDirReal . str_replace('/', DIRECTORY_SEPARATOR, $file));
if ($realPath === false
    || strlen($realPath) <= strlen($uploadDirReal)
    || strncmp($realPath, $uploadDirReal, strlen($uploadDirReal)) !== 0
    || !is_file($realPath)) {
    http_response_code(404);
    echo json_encode(['error' => 'File not found']);
    exit;
}

$extension = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'Not an image file']);
    exit;
}

$thumbDir = dirname($realPath) . '/thumbs';
if (!is_dir($thumbDir)) {
    @mkdir($thumbDir, 0755, true);
}

$thumbFilenameMd5 = md5($realPath) . '_thumb.jpg';
$thumbPath = $thumbDir . '/' . $thumbFilenameMd5;

if (is_file($thumbPath)) {
    echo json_encode(['success' => true, 'message' => 'Thumbnail already exists', 'path' => dirname($file) . '/thumbs/' . $thumbFilenameMd5]);
    exit;
}

$image = loadImageResource($realPath, $extension);
if (!$image) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load image']);
    exit;
}

$origWidth = imagesx($image);
$origHeight = imagesy($image);
$thumbWidth = 350;

if ($origWidth <= $thumbWidth || $origWidth <= 0 || $origHeight <= 0) {
    imagedestroy($image);
    echo json_encode(['success' => true, 'message' => 'Image too small for thumbnail']);
    exit;
}

$thumbHeight = max(1, (int)($origHeight * ($thumbWidth / $origWidth)));
$thumb = imagecreatetruecolor($thumbWidth, $thumbHeight);
$white = imagecolorallocate($thumb, 255, 255, 255);
imagefill($thumb, 0, 0, $white);

imagecopyresampled($thumb, $image, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $origWidth, $origHeight);

$quality = (int)getConfig('compression_quality', 85);
@imagejpeg($thumb, $thumbPath, $quality);

imagedestroy($thumb);
imagedestroy($image);

echo json_encode(['success' => true, 'message' => 'Thumbnail generated', 'path' => dirname($file) . '/thumbs/' . $thumbFilenameMd5]);
