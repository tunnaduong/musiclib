<?php

/**
 * tunnaduong/musiclib
 * Copyright 2026 (c) Duong Tung Anh
 * Last modified: 04/12/2026 - Chunked upload to bypass Cloudflare 100MB (413) & 100s (524) limits
 */

// ==========================================
// 🛠️ nới xích cho php để chống timeout và nghẽn file lớn
set_time_limit(0);
ini_set('memory_limit', '256M');
// ==========================================

include_once("vn-slug.php");

const MAX_FILE_SIZE = 500 * 1024 * 1024; // 500 MB
const MAX_CHUNK_SIZE = 20 * 1024 * 1024; // 20 MB server-side cap per chunk
const ALLOWED_TYPES = ['mp3', 'wav', 'm4a'];
const SONGS_DIR = 'uploads/songs/';
const TMP_DIR = 'uploads/tmp/';

function json_response(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function append_song_to_data_json(string $targetFilePath, string $songTitle): void
{
    $fp = fopen('data.json', 'c+b');
    if ($fp === false) {
        throw new RuntimeException('Không thể mở data.json để lưu dữ liệu.');
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('Không thể khóa data.json.');
        }

        $old_data = stream_get_contents($fp);
        $_obj = json_decode($old_data ?: '', true);

        if (!is_array($_obj) || !isset($_obj['music_list']) || !is_array($_obj['music_list'])) {
            $_obj = ['music_list' => []];
        }

        $_obj['music_list'][] = [
            'path' => '/' . $targetFilePath,
            'name' => $songTitle,
        ];

        $encoded = json_encode($_obj, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, $encoded);
        fflush($fp);
        flock($fp, LOCK_UN);
    } finally {
        fclose($fp);
    }
}

function cleanup_stale_tmp_files(string $tmpDir, int $maxAgeSeconds = 86400): void
{
    if (!is_dir($tmpDir)) {
        return;
    }
    $now = time();
    $entries = @scandir($tmpDir);
    if (!is_array($entries)) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $tmpDir . $entry;
        if (is_file($path)) {
            $mtime = @filemtime($path);
            if ($mtime !== false && ($now - $mtime) > $maxAgeSeconds) {
                @unlink($path);
            }
        }
    }
}

function build_unique_song_path(string $songTitle, string $fileExt): string
{
    $slug = create_slug($songTitle);
    if ($slug === '') {
        $slug = 'song';
    }
    $base = SONGS_DIR . $slug . '-' . time();
    $candidate = $base . '.' . $fileExt;
    $suffix = 1;
    while (file_exists($candidate)) {
        $candidate = $base . '-' . $suffix . '.' . $fileExt;
        $suffix++;
    }
    return $candidate;
}

$err = $success = "";

// check xem request có phải ajax gửi lên không để trả về json gọn nhẹ
$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') || (isset($_POST['ajax']) && $_POST['ajax'] == 1);

// ==========================================
// 📦 XỬ LÝ CHUNKED UPLOAD (né lỗi 413 100MB & 524 timeout của Cloudflare)
// ==========================================
$action = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['chunk_init', 'chunk_upload', 'chunk_finish', 'chunk_abort'], true)) {
    if (!is_dir(SONGS_DIR)) {
        mkdir(SONGS_DIR, 0755, true);
    }
    if (!is_dir(TMP_DIR)) {
        mkdir(TMP_DIR, 0755, true);
    }

    if ($action === 'chunk_init') {
        cleanup_stale_tmp_files(TMP_DIR);

        $songTitle = trim((string)($_POST['song_name'] ?? ''));
        $originalName = basename((string)($_POST['file_name'] ?? ''));
        $fileSize = (int)($_POST['file_size'] ?? 0);
        $totalChunks = (int)($_POST['total_chunks'] ?? 0);
        $fileExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($songTitle === '') {
            json_response(['status' => 'error', 'msg' => 'Ơ kìa, tên nhạc đâu rồi :D']);
        }
        if (!in_array($fileExt, ALLOWED_TYPES, true)) {
            json_response(['status' => 'error', 'msg' => 'Xin lỗi, định dạng file đếch hợp lệ :D. Chỉ chấp nhận: ' . implode(', ', ALLOWED_TYPES)]);
        }
        if ($fileSize <= 0) {
            json_response(['status' => 'error', 'msg' => 'File rỗng hoặc không hợp lệ!']);
        }
        if ($fileSize > MAX_FILE_SIZE) {
            $maxMb = (int)(MAX_FILE_SIZE / (1024 * 1024));
            json_response(['status' => 'error', 'msg' => "File nặng thế cha nội -.- !!?? (Tối đa {$maxMb}MB nha bro)"]);
        }
        if ($totalChunks < 1 || $totalChunks > 1000) {
            json_response(['status' => 'error', 'msg' => 'Số lượng chunk không hợp lệ!']);
        }

        $freeSpace = @disk_free_space('.');
        if ($freeSpace !== false && $freeSpace < ($fileSize + 512 * 1024 * 1024)) {
            json_response(['status' => 'error', 'msg' => 'Ổ cứng máy chủ sắp hết dung lượng rồi bro ơi, báo Tùng Anh dọn ổ nhé!']);
        }

        $uploadId = bin2hex(random_bytes(16));
        $metaPath = TMP_DIR . $uploadId . '.json';
        $partPath = TMP_DIR . $uploadId . '.part';

        $meta = [
            'song_name' => $songTitle,
            'file_ext' => $fileExt,
            'file_size' => $fileSize,
            'total_chunks' => $totalChunks,
            'chunks' => [],
            'created_at' => time(),
        ];

        if (file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            json_response(['status' => 'error', 'msg' => 'Không thể khởi tạo phiên upload trên máy chủ!']);
        }
        if (touch($partPath) === false) {
            @unlink($metaPath);
            json_response(['status' => 'error', 'msg' => 'Không thể tạo file tạm trên máy chủ!']);
        }

        json_response(['status' => 'success', 'upload_id' => $uploadId]);
    }

    if ($action === 'chunk_upload') {
        $uploadId = (string)($_POST['upload_id'] ?? '');
        $chunkIndex = isset($_POST['chunk_index']) ? (int)$_POST['chunk_index'] : -1;
        $offset = isset($_POST['offset']) ? (int)$_POST['offset'] : -1;

        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            json_response(['status' => 'error', 'msg' => 'Phiên upload không hợp lệ!']);
        }

        $metaPath = TMP_DIR . $uploadId . '.json';
        $partPath = TMP_DIR . $uploadId . '.part';

        if (!is_file($metaPath) || !is_file($partPath)) {
            json_response(['status' => 'error', 'msg' => 'Phiên upload đã hết hạn hoặc không tồn tại. Vui lòng thử tải lại!']);
        }

        if (!isset($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
            $errCode = $_FILES['chunk']['error'] ?? -1;
            json_response(['status' => 'error', 'msg' => "Lỗi nhận mảnh dữ liệu #{$chunkIndex} (mã lỗi: {$errCode})."]);
        }

        $chunkTmp = $_FILES['chunk']['tmp_name'];
        $chunkSize = (int)$_FILES['chunk']['size'];

        $metaFp = fopen($metaPath, 'c+b');
        if ($metaFp === false || !flock($metaFp, LOCK_EX)) {
            if ($metaFp !== false) {
                fclose($metaFp);
            }
            json_response(['status' => 'error', 'msg' => 'Không thể khóa phiên upload.']);
        }

        try {
            $meta = json_decode(stream_get_contents($metaFp) ?: '', true);
            if (!is_array($meta)) {
                json_response(['status' => 'error', 'msg' => 'Dữ liệu phiên upload bị hỏng.']);
            }

            if ($chunkIndex < 0 || $chunkIndex >= (int)$meta['total_chunks']) {
                json_response(['status' => 'error', 'msg' => 'Chỉ số mảnh dữ liệu không hợp lệ.']);
            }
            if ($chunkSize <= 0 || $chunkSize > MAX_CHUNK_SIZE) {
                json_response(['status' => 'error', 'msg' => 'Kích thước mảnh dữ liệu không hợp lệ.']);
            }
            if ($offset < 0 || ($offset + $chunkSize) > (int)$meta['file_size']) {
                json_response(['status' => 'error', 'msg' => 'Vị trí mảnh dữ liệu vượt quá kích thước file.']);
            }

            $out = fopen($partPath, 'c+b');
            $in = fopen($chunkTmp, 'rb');
            if ($out === false || $in === false) {
                if ($out !== false) fclose($out);
                if ($in !== false) fclose($in);
                json_response(['status' => 'error', 'msg' => 'Không thể ghi dữ liệu lên ổ đĩa máy chủ.']);
            }

            flock($out, LOCK_EX);
            fseek($out, $offset);
            $written = stream_copy_to_stream($in, $out);
            fflush($out);
            flock($out, LOCK_UN);
            fclose($in);
            fclose($out);

            if ($written !== $chunkSize) {
                json_response(['status' => 'error', 'msg' => "Ghi dữ liệu không đủ cho phần #{$chunkIndex}."]);
            }

            $meta['chunks'][(string)$chunkIndex] = $chunkSize;
            rewind($metaFp);
            ftruncate($metaFp, 0);
            fwrite($metaFp, json_encode($meta, JSON_UNESCAPED_UNICODE));
            fflush($metaFp);
            flock($metaFp, LOCK_UN);
        } finally {
            fclose($metaFp);
        }

        json_response(['status' => 'success', 'chunk_index' => $chunkIndex, 'written' => $written]);
    }

    if ($action === 'chunk_finish') {
        $uploadId = (string)($_POST['upload_id'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            json_response(['status' => 'error', 'msg' => 'Phiên upload không hợp lệ!']);
        }

        $metaPath = TMP_DIR . $uploadId . '.json';
        $partPath = TMP_DIR . $uploadId . '.part';

        if (!is_file($metaPath) || !is_file($partPath)) {
            json_response(['status' => 'error', 'msg' => 'Không tìm thấy file tạm để hoàn tất upload.']);
        }

        $meta = json_decode(file_get_contents($metaPath) ?: '', true);
        if (!is_array($meta)) {
            @unlink($metaPath);
            @unlink($partPath);
            json_response(['status' => 'error', 'msg' => 'Metadata phiên upload bị lỗi.']);
        }

        $receivedChunks = $meta['chunks'] ?? [];
        $expectedChunks = (int)($meta['total_chunks'] ?? 0);
        $expectedSize = (int)($meta['file_size'] ?? 0);

        clearstatcache(true, $partPath);
        $actualSize = @filesize($partPath);

        if (count($receivedChunks) !== $expectedChunks || array_sum($receivedChunks) !== $expectedSize || $actualSize !== $expectedSize) {
            json_response(['status' => 'error', 'msg' => 'File tải lên chưa đầy đủ (thiếu dữ liệu). Vui lòng thử lại nhé!']);
        }

        $targetFilePath = build_unique_song_path((string)$meta['song_name'], (string)$meta['file_ext']);

        if (!rename($partPath, $targetFilePath)) {
            json_response(['status' => 'error', 'msg' => 'Không thể lưu file vào thư mục nhạc trên máy chủ.']);
        }
        @chmod($targetFilePath, 0644);
        @unlink($metaPath);

        try {
            append_song_to_data_json($targetFilePath, (string)$meta['song_name']);
        } catch (Throwable $e) {
            json_response(['status' => 'error', 'msg' => 'Đã lưu file nhưng lỗi cập nhật danh sách: ' . $e->getMessage()]);
        }

        json_response(['status' => 'success', 'msg' => 'Upload nhạc thành công! Hãy copy lệnh.']);
    }

    if ($action === 'chunk_abort') {
        $uploadId = (string)($_POST['upload_id'] ?? '');
        if (preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            @unlink(TMP_DIR . $uploadId . '.part');
            @unlink(TMP_DIR . $uploadId . '.json');
        }
        json_response(['status' => 'success']);
    }
}

// ==========================================
// 📤 FALLBACK: UPLOAD TRỰC TIẾP (không qua chunk)
// ==========================================
if (isset($_FILES['song_file'])) {
    $file = $_FILES['song_file'];
    $targetDir = SONGS_DIR;
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $originalName = basename($file['name']);
    $songTitle = trim((string)($_POST['song_name'] ?? ''));
    $fileExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $fileTmpPath = $file['tmp_name'];
    $targetFilePath = build_unique_song_path($songTitle, $fileExt);

    if (empty($songTitle)) {
        if ($isAjax) { json_response(["status" => "error", "msg" => "Ơ kìa, tên nhạc đâu rồi :D"]); }
        die("Ơ kìa, tên nhạc đâu rồi :D<br><a href='/'>Quay lại</a>");
    }

    if (!in_array($fileExt, ALLOWED_TYPES, true)) {
        if ($isAjax) { json_response(["status" => "error", "msg" => "Xin lỗi, định dạng file đếch hợp lệ :D. Chỉ chấp nhận: " . implode(', ', ALLOWED_TYPES)]); }
        die("Xin lỗi, định dạng file đếch hợp lệ :D. Chỉ chấp nhận: " . implode(', ', ALLOWED_TYPES) . "<br><a href='/'>Quay lại</a>");
    }

    if ($file['size'] > MAX_FILE_SIZE) {
        $maxMb = (int)(MAX_FILE_SIZE / (1024 * 1024));
        if ($isAjax) { json_response(["status" => "error", "msg" => "File nặng thế cha nội -.- !!?? (Tối đa {$maxMb}MB nha bro)"]); }
        die("File nặng thế cha nội -.- !!??<br><a href='/'>Quay lại</a>");
    }

    if (move_uploaded_file($fileTmpPath, $targetFilePath)) {
        @chmod($targetFilePath, 0644);
        append_song_to_data_json($targetFilePath, $songTitle);

        if ($isAjax) {
            json_response(["status" => "success", "msg" => "Upload nhạc thành công! Hãy copy lệnh."]);
        }
        $success = "Upload nhạc thành công! Hãy copy lệnh.";
    } else {
        $error_code = $_FILES['song_file']['error'];
        $errMsg = "Đã có lỗi bí ẩn gì đó xảy ra khi upload nhạc :(<br><code>" . $error_code . "</code>";
        if ($isAjax) { json_response(["status" => "error", "msg" => $errMsg]); }
        $err = $errMsg;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MusicLib - Thư viện nhạc cho bot Discord</title>
    <link rel="icon" type="image/png" href="./icon.png">
</head>

<body>
    <center>
        <img src="./cat.png" alt="cute hong?">
        <h1 style="margin:0">MusicLib - Thư viện nhạc cho bot Discord</h1>
        <h2>Dev by: Tùng Anh</h2>
        <div style="border: 2px solid black;max-width: 500px;">
            <h3>Upload nhạc lên máy chủ</h3>
            <form id="uploadForm" enctype="multipart/form-data">
    <input type="hidden" name="ajax" value="1">
    <label for="song_name">Tên nhạc:</label>
    <input type="text" id="song_name" name="song_name" required>
    <br>
    <br>
    <label for="song_file">Chọn nhạc:</label>
    <input id="song_file" type="file" name="song_file" accept=".mp3, .wav, .m4a" required>
    
    <div id="progressContainer" style="display: none; width: 100%; background-color: #f3f3f3; border: 1px solid #000; margin-top: 15px; height: 20px; text-align: center; position: relative;">
        <div id="progressBar" style="width: 0%; height: 100%; background-color: #4CAF50; transition: width 0.1s ease;"></div>
        <span id="progressText" style="position: absolute; width: 100%; left: 0; top: 0; font-size: 12px; font-weight: bold; line-height: 20px; color: #000;">0%</span>
    </div>
    <p id="msg_success" style="color: green"><?= $success ?></p>
    <p id="msg_err" style="color: red"><?= $err ?></p>
    <button type="submit" id="submitBtn" style="margin-bottom: 20px">Tải lên</button>
</form>
        </div>
        <div style="border: 2px solid black;max-width: 500px;margin-top: 20px;padding: 0 20px;box-sizing: border-box;">
            <h3>Danh sách nhạc hiện có trên máy chủ</h3>
            <?php
            $json = file_exists("data.json") ? file_get_contents("data.json") : '{"music_list":[]}';
            $obj = json_decode($json);

            if (isset($obj->music_list) && is_array($obj->music_list)) {
                foreach (array_reverse($obj->music_list) as $song) {
                    echo "<div style='margin: 10px 0;'>" . htmlspecialchars($song->name);
                    echo " | <a href='javascript:copyCommand(\"" . htmlspecialchars($song->path) . "\");'>Copy lệnh</a> | <a href='" . htmlspecialchars($song->path) . "'>Nghe thử</a></div>";
                }
            }
            ?>
            <div style="margin-top: 20px"></div>
        </div>
        <br>
        <a href="https://discord.gg/RGk36c3Jrs" target="_blank">
            <img src="./icon.png" alt="cute hong?">
            <br>
            Tâm Sự Hong? Discord Server
        </a>
        <br>
        <a href="https://github.com/tunnaduong/musiclib" target="_blank">GitHub</a>
    </center>
    <script>
        // Chia nhỏ file thành từng chunk 5MB để né giới hạn 100MB (413) & timeout 100s (524) của Cloudflare
        const CHUNK_SIZE = 5 * 1024 * 1024; // 5 MB
        const MAX_FILE_SIZE = 500 * 1024 * 1024; // 500 MB
        const MAX_RETRIES = 3;
        const ALLOWED_EXTS = ['mp3', 'wav', 'm4a'];

        function formatMB(bytes) {
            return (bytes / (1024 * 1024)).toFixed(1);
        }

        function sleep(ms) {
            return new Promise(resolve => setTimeout(resolve, ms));
        }

        function postFormDataWithProgress(formData, onProgress) {
            return new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', '.', true);
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

                if (onProgress) {
                    xhr.upload.addEventListener('progress', function(e) {
                        if (e.lengthComputable) {
                            onProgress(e.loaded, e.total);
                        }
                    });
                }

                xhr.onload = function() {
                    if (xhr.status >= 200 && xhr.status < 400) {
                        try {
                            const data = JSON.parse(xhr.responseText);
                            resolve(data);
                        } catch (err) {
                            const parseErr = new Error('Server trả về data lỗi hoặc bị Cloudflare chặn đứng rồi bro.');
                            parseErr.retryable = false;
                            reject(parseErr);
                        }
                    } else {
                        const httpErr = new Error('Lỗi kết nối server: ' + xhr.status);
                        httpErr.status = xhr.status;
                        httpErr.retryable = xhr.status >= 500 || xhr.status === 429 || xhr.status === 408;
                        reject(httpErr);
                    }
                };

                xhr.onerror = function() {
                    const netErr = new Error('Kết nối bị ngắt quãng! Có vẻ bro vừa chuyển app hoặc mạng chập chờn rồi.');
                    netErr.retryable = true;
                    reject(netErr);
                };

                xhr.send(formData);
            });
        }

        document.getElementById('uploadForm').addEventListener('submit', async function(e) {
            e.preventDefault();

            const songName = document.getElementById('song_name').value.trim();
            const fileInput = document.getElementById('song_file');
            const file = fileInput.files[0];
            const submitBtn = document.getElementById('submitBtn');
            const successText = document.getElementById('msg_success');
            const errText = document.getElementById('msg_err');
            const progressContainer = document.getElementById('progressContainer');
            const progressBar = document.getElementById('progressBar');
            const progressText = document.getElementById('progressText');

            successText.innerText = '';
            errText.innerHTML = '';

            if (!songName) {
                errText.innerHTML = 'Ơ kìa, tên nhạc đâu rồi :D';
                return;
            }
            if (!file) {
                errText.innerHTML = 'Bro chưa chọn file nhạc kìa!';
                return;
            }

            const ext = (file.name.split('.').pop() || '').toLowerCase();
            if (!ALLOWED_EXTS.includes(ext)) {
                errText.innerHTML = 'Xin lỗi, định dạng file đếch hợp lệ :D. Chỉ chấp nhận: ' + ALLOWED_EXTS.join(', ');
                return;
            }
            if (file.size > MAX_FILE_SIZE) {
                errText.innerHTML = `File nặng thế cha nội -.- !!?? (${formatMB(file.size)}MB / tối đa ${formatMB(MAX_FILE_SIZE)}MB)`;
                return;
            }

            submitBtn.disabled = true;
            progressContainer.style.display = 'block';
            progressBar.style.width = '0%';
            progressText.innerText = '0%';
            errText.innerHTML = 'Đang kết nối và khởi tạo phiên tải lên... 🚀';

            const totalChunks = Math.max(1, Math.ceil(file.size / CHUNK_SIZE));
            let uploadId = null;

            try {
                // Bước 1: Khởi tạo phiên upload
                const initData = new FormData();
                initData.append('ajax', '1');
                initData.append('action', 'chunk_init');
                initData.append('song_name', songName);
                initData.append('file_name', file.name);
                initData.append('file_size', String(file.size));
                initData.append('total_chunks', String(totalChunks));

                const initRes = await postFormDataWithProgress(initData);
                if (initRes.status !== 'success' || !initRes.upload_id) {
                    throw new Error(initRes.msg || 'Không thể khởi tạo phiên tải lên.');
                }
                uploadId = initRes.upload_id;

                // Bước 2: Gửi từng chunk 5MB kèm tự động thử lại khi mạng chập chờn
                for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex++) {
                    const start = chunkIndex * CHUNK_SIZE;
                    const end = Math.min(start + CHUNK_SIZE, file.size);
                    const chunkBlob = file.slice(start, end);

                    let attempt = 0;
                    while (true) {
                        attempt++;
                        const chunkForm = new FormData();
                        chunkForm.append('ajax', '1');
                        chunkForm.append('action', 'chunk_upload');
                        chunkForm.append('upload_id', uploadId);
                        chunkForm.append('chunk_index', String(chunkIndex));
                        chunkForm.append('offset', String(start));
                        chunkForm.append('chunk', chunkBlob, file.name);

                        try {
                            const chunkRes = await postFormDataWithProgress(chunkForm, (loaded, total) => {
                                const chunkLoaded = total > 0 ? Math.min(chunkBlob.size, Math.round((loaded / total) * chunkBlob.size)) : 0;
                                const uploadedSoFar = Math.min(file.size, start + chunkLoaded);
                                const pct = Math.min(99, Math.floor((uploadedSoFar / file.size) * 100));
                                progressBar.style.width = pct + '%';
                                progressText.innerText = pct + '%';
                                errText.innerHTML = `Đang tải lên: <b>${pct}%</b> (${formatMB(uploadedSoFar)} / ${formatMB(file.size)} MB - phần ${chunkIndex + 1}/${totalChunks}). Giữ tab này mở nhé bro! 🚀`;
                            });

                            if (chunkRes.status !== 'success') {
                                const serverErr = new Error(chunkRes.msg || `Lỗi ở phần ${chunkIndex + 1}/${totalChunks}.`);
                                serverErr.retryable = false;
                                throw serverErr;
                            }
                            break;
                        } catch (chunkErr) {
                            if (chunkErr.retryable && attempt <= MAX_RETRIES) {
                                errText.innerHTML = `Mạng hơi chập chờn ở phần ${chunkIndex + 1}/${totalChunks}, đang tự động thử lại (${attempt}/${MAX_RETRIES})... 🔄`;
                                await sleep(attempt * 1500);
                                continue;
                            }
                            throw chunkErr;
                        }
                    }

                    const pctAfter = Math.min(99, Math.floor((end / file.size) * 100));
                    progressBar.style.width = pctAfter + '%';
                    progressText.innerText = pctAfter + '%';
                }

                // Bước 3: Hoàn tất & ghép file trên máy chủ
                errText.innerHTML = 'Đã đẩy file lên xong 100%! Đang lưu vào thư viện nhạc, đợi tí nha bro... ⏱️';
                const finishData = new FormData();
                finishData.append('ajax', '1');
                finishData.append('action', 'chunk_finish');
                finishData.append('upload_id', uploadId);

                const finishRes = await postFormDataWithProgress(finishData);
                if (finishRes.status === 'success') {
                    progressBar.style.width = '100%';
                    progressText.innerText = '100%';
                    alert('Ngon nghẻ rồi! ' + finishRes.msg);
                    window.location.reload();
                } else {
                    throw new Error(finishRes.msg || 'Lỗi khi hoàn tất lưu file.');
                }
            } catch (err) {
                if (uploadId) {
                    const abortData = new FormData();
                    abortData.append('ajax', '1');
                    abortData.append('action', 'chunk_abort');
                    abortData.append('upload_id', uploadId);
                    postFormDataWithProgress(abortData).catch(() => {});
                }
                errText.innerHTML = err.message || 'Có lỗi xảy ra khi tải lên. Vui lòng thử lại nhé 😢';
                submitBtn.disabled = false;
                progressContainer.style.display = 'none';
            }
        });

        async function copyCommand(path) {
            try {
                await navigator.clipboard.writeText("m!p " + window.location.origin + path);
                alert("Đã copy lệnh! Hãy paste vào kênh thoại #music nhé! Chúc bồ tèo một ngày tốt lành! :D");
            } catch (err) {
                const textArea = document.createElement("textarea");
                textArea.value = "m!p " + window.location.origin + path;
                document.body.appendChild(textArea);
                textArea.focus();
                textArea.select();
                try {
                    document.execCommand('copy');
                    alert("Đã copy lệnh! Hãy paste vào kênh thoại #music nhé! Chúc bồ tèo một ngày tốt lành! :D");
                } catch (err) {
                    alert("Oops! Đã có lỗi gì đó xảy ra, hãy báo lỗi cho Tùng Anh nhé :(\nChi tiết lỗi: " + err);
                }
                document.body.removeChild(textArea);
            }
        }
    </script>
</body>

</html>
