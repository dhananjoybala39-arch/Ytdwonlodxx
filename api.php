<?php
declare(strict_types=1);

/**
 * BALA BHAI media endpoint.
 * Requires PHP 8+, proc_open, yt-dlp and (for best audio/video muxing) ffmpeg.
 * Install current yt-dlp/ffmpeg on the server and set YTDLP_BIN if needed.
 */
const MAX_URL_LENGTH = 2048;
const MAX_DOWNLOAD_BYTES = 1073741824; // 1 GiB safety cap for temporary files.
const ALLOWED_HOSTS = ['youtube.com', 'youtu.be', 'youtube-nocookie.com', 'instagram.com'];

ini_set('display_errors', '0');
ini_set('max_execution_time', '0');
set_time_limit(0);

function respond(int $status, array $body): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function request_url(): string {
    $url = (string)($_GET['url'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw ?: '', true);
        if (is_array($json) && isset($json['url'])) $url = (string)$json['url'];
    }
    $url = trim($url);
    if ($url === '' || strlen($url) > MAX_URL_LENGTH) respond(400, ['error' => 'Provide a valid video link.']);
    $parts = parse_url($url);
    if (!$parts || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)) {
        respond(400, ['error' => 'The link must begin with http:// or https://.']);
    }
    $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
    $allowed = false;
    foreach (ALLOWED_HOSTS as $domain) {
        if ($host === $domain || str_ends_with($host, '.' . $domain)) { $allowed = true; break; }
    }
    if (!$allowed) respond(400, ['error' => 'Only YouTube and Instagram links are supported.']);
    if (isset($parts['user']) || isset($parts['pass'])) respond(400, ['error' => 'Links containing sign-in credentials are not allowed.']);
    return $url;
}

function binary_path(): string { return trim((string)(getenv('YTDLP_BIN') ?: 'yt-dlp')); }

/** Run yt-dlp without a shell, so URL contents cannot become command arguments. */
function run_ytdlp(array $args): array {
    $cmd = array_merge([binary_path(), '--no-warnings', '--no-playlist', '--restrict-filenames'], $args);
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $spec, $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) respond(503, ['error' => 'The media service is unavailable. Install yt-dlp on the server.']);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $stdout ?: '', $stderr ?: ''];
}

function friendly_error(string $detail): string {
    $s = strtolower($detail);
    if (str_contains($s, 'private') || str_contains($s, 'login') || str_contains($s, 'sign in')) return 'This video is private or requires sign-in. Only public videos are available.';
    if (str_contains($s, 'unsupported url')) return 'This link format is not supported. Paste a public video link.';
    if (str_contains($s, 'not available') || str_contains($s, 'unavailable') || str_contains($s, 'removed')) return 'This video is unavailable or has been removed.';
    if (str_contains($s, '403') || str_contains($s, '429') || str_contains($s, 'bot')) return 'The platform blocked this request. Try again later; the server may need authorized cookies.';
    if (str_contains($s, 'ffmpeg')) return 'The server is missing ffmpeg, which is required to combine video and audio.';
    return 'Could not process this link. It may be private, unsupported, or temporarily unavailable.';
}

function extract_info(string $url): array {
    [$code, $stdout, $stderr] = run_ytdlp(['--dump-single-json', '--skip-download', '--', $url]);
    $data = json_decode($stdout, true);
    if ($code !== 0 || !is_array($data)) respond(422, ['error' => friendly_error($stderr)]);
    return $data;
}

function platform_for(string $url): string {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    return str_contains($host, 'instagram') ? 'Instagram' : 'YouTube';
}

$action = (string)($_GET['action'] ?? '');
if ($action === 'info') {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') respond(405, ['error' => 'Use GET to request video details.']);
    $url = request_url();
    $info = extract_info($url);
    $available = [];
    foreach (($info['formats'] ?? []) as $format) {
        if (!empty($format['height']) && (!empty($format['vcodec']) && $format['vcodec'] !== 'none')) $available[(int)$format['height']] = true;
    }
    $qualities = [];
    foreach ([144, 240, 360, 480, 720, 1080] as $height) {
        $eligible = array_filter(array_keys($available), static fn($h) => $h <= $height);
        if ($eligible) {
            $actual = max($eligible);
            $qualities[] = ['value' => (string)$height, 'label' => $height . 'p' . ($height === 1080 ? ' HD' : ''), 'note' => $actual < $height ? 'Up to ' . $actual . 'p' : 'Available'];
        }
    }
    if (!$qualities && $available) $qualities[] = ['value' => (string)max(array_keys($available)), 'label' => max(array_keys($available)) . 'p', 'note' => 'Available'];
    if (!$qualities) respond(422, ['error' => 'No downloadable video formats are available for this link.']);
    respond(200, [
        'title' => (string)($info['title'] ?? 'Video preview'),
        'uploader' => (string)($info['uploader'] ?? $info['channel'] ?? 'Creator'),
        'thumbnail' => (string)($info['thumbnail'] ?? ''),
        'duration' => (int)($info['duration'] ?? 0),
        'platform' => platform_for($url),
        'qualities' => $qualities,
    ]);
}

if ($action === 'download') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(405, ['error' => 'Use POST to start a download.']);
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) respond(400, ['error' => 'Invalid download request.']);
    $url = request_url();
    $quality = (string)($body['quality'] ?? '');
    if ($quality !== 'audio' && !in_array($quality, ['144', '240', '360', '480', '720', '1080'], true)) respond(400, ['error' => 'Choose a supported resolution or audio-only format.']);
    $info = extract_info($url);
    $title = trim((string)($info['title'] ?? 'bala-bhai-media'));
    $title = preg_replace('/[^A-Za-z0-9._ -]+/', '', $title) ?: 'bala-bhai-media';
    $title = trim(substr($title, 0, 100), ' .-_') ?: 'bala-bhai-media';
    $temp = tempnam(sys_get_temp_dir(), 'bbh_');
    if ($temp === false) respond(500, ['error' => 'The server could not prepare a temporary download file.']);
    $output = $temp . ($quality === 'audio' ? '.m4a' : '.mp4');
    @unlink($temp);
    if ($quality === 'audio') {
        $format = 'bestaudio[ext=m4a]/bestaudio';
        $args = ['-f', $format, '-x', '--audio-format', 'm4a', '--audio-quality', '0', '-o', $output, '--', $url];
        $mime = 'audio/mp4'; $filename = $title . '.m4a';
    } else {
        $h = (int)$quality;
        $format = 'bestvideo[height<=' . $h . ']+bestaudio/best[height<=' . $h . ']';
        $args = ['-f', $format, '--merge-output-format', 'mp4', '-o', $output, '--', $url];
        $mime = 'video/mp4'; $filename = $title . '.mp4';
    }
    [$code, , $stderr] = run_ytdlp($args);
    if ($code !== 0 || !is_file($output) || filesize($output) < 1) {
        @unlink($output);
        respond(422, ['error' => friendly_error($stderr)]);
    }
    $size = filesize($output);
    if ($size === false || $size > MAX_DOWNLOAD_BYTES) { @unlink($output); respond(413, ['error' => 'This file is too large for the server download limit.']); }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Content-Disposition: attachment; filename="' . addcslashes($filename, '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($output);
    @unlink($output);
    exit;
}

respond(404, ['error' => 'Unknown endpoint action. Use action=info or action=download.']);
