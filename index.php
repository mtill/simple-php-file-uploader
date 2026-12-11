<?php
declare(strict_types=1);

/**
 * Hardened PHP File & Folder Manager
 */

session_start();

// ==========================================
// 1. CONFIGURATION
// ==========================================
$REL_BASE    = '../Downloads';
$UPLOAD_BASE = __DIR__ . '/' . $REL_BASE;

// Optional built-in HTTP Basic auth. Leave empty to disable (e.g. if your web server already handles it).
// Generate a hash with: php -r "echo password_hash('your-password', PASSWORD_DEFAULT);"
$AUTH_USER      = '';
$AUTH_PASS_HASH = '';

// Writes a .htaccess into the upload folder that blocks script execution (Apache only).
// For nginx, deny PHP execution for the upload location in your server config instead.
$WRITE_HTACCESS = true;

const BLOCKED_EXT = [
    'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht',
    'cgi', 'pl', 'py', 'sh', 'htaccess', 'htpasswd', 'user',
];

// ==========================================
// 2. AUTH (optional)
// ==========================================
if ($AUTH_USER !== '' && $AUTH_PASS_HASH !== '') {
    $u = $_SERVER['PHP_AUTH_USER'] ?? '';
    $p = $_SERVER['PHP_AUTH_PW'] ?? '';
    if (!hash_equals($AUTH_USER, $u) || !password_verify($p, $AUTH_PASS_HASH)) {
        header('WWW-Authenticate: Basic realm="File Manager"');
        http_response_code(401);
        exit('Authentication required.');
    }
}

// ==========================================
// 3. HELPER FUNCTIONS
// ==========================================

/** HTML-escape shortcut. */
function e(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** True if $path is $base itself or lies inside it. */
function isInside(string $base, string $path): bool {
    return $path === $base || strpos($path, $base . DIRECTORY_SEPARATOR) === 0;
}

/** Sanitizes a single path segment. Returns null if it is unusable. */
function safeName(string $name): ?string {
    $name = trim($name);
    $name = preg_replace('/[^\p{L}\p{N}.\-_ ]/u', '_', $name) ?? '';
    $name = mb_substr($name, 0, 200);
    $name = rtrim($name, '. ');
    if ($name === '' || $name[0] === '.') {
        return null; // empty, ".", "..", dotfiles like .htaccess
    }
    return $name;
}

/** Blocks executable extensions, including double extensions like shell.php.jpg. */
function isBlockedName(string $name): bool {
    foreach (explode('.', strtolower($name)) as $i => $segment) {
        if ($i > 0 && in_array($segment, BLOCKED_EXT, true)) {
            return true;
        }
    }
    return false;
}

/** Returns a path that does not exist yet, adding " (1)", " (2)" ... if needed. */
function uniquePath(string $dir, string $name): string {
    $path = $dir . '/' . $name;
    if (!file_exists($path)) {
        return $path;
    }
    $ext  = pathinfo($name, PATHINFO_EXTENSION);
    $base = pathinfo($name, PATHINFO_FILENAME);
    for ($i = 1; $i < 10000; $i++) {
        $candidate = $dir . '/' . $base . " ($i)" . ($ext !== '' ? ".$ext" : '');
        if (!file_exists($candidate)) {
            return $candidate;
        }
    }
    return $dir . '/' . $base . '_' . bin2hex(random_bytes(4)) . ($ext !== '' ? ".$ext" : '');
}

/** Safely resolves a relative path inside the base directory. */
function resolvePath(string $base, string $relative): array {
    if (!is_dir($base)) {
        mkdir($base, 0755, true);
    }
    $realBase = realpath($base);
    if ($realBase === false) {
        http_response_code(500);
        exit('Upload base directory is not accessible.');
    }

    $relative = str_replace('\\', '/', $relative);
    if (strpos($relative, "\0") === false) {
        $relative = trim($relative, '/');
        $realTarget = realpath($realBase . ($relative !== '' ? '/' . $relative : ''));

        if ($realTarget !== false && is_dir($realTarget) && isInside($realBase, $realTarget)) {
            $normalizedRel = trim(str_replace('\\', '/', substr($realTarget, strlen($realBase))), '/');
            return ['absolute' => $realTarget, 'relative' => $normalizedRel];
        }
    }
    return ['absolute' => $realBase, 'relative' => ''];
}

/** Human-readable file size. */
function formatBytes(int $bytes, int $precision = 2): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow   = $bytes > 0 ? (int)floor(log($bytes) / log(1024)) : 0;
    $pow   = min($pow, count($units) - 1);
    return round($bytes / (1024 ** $pow), $precision) . ' ' . $units[$pow];
}

/** Recursively deletes a directory. Symlinks are unlinked, never followed. */
function deleteRecursive(string $dir): bool {
    $entries = scandir($dir);
    if ($entries === false) {
        return false;
    }
    foreach (array_diff($entries, ['.', '..']) as $entry) {
        $path = $dir . '/' . $entry;
        if (is_link($path) || !is_dir($path)) {
            if (!unlink($path)) {
                return false;
            }
        } elseif (!deleteRecursive($path)) {
            return false;
        }
    }
    return rmdir($dir);
}

/** Lists visible entries (no dotfiles, no symlinks) of a directory, naturally sorted. */
function listDir(string $dir): array {
    $entries = scandir($dir) ?: [];
    $folders = [];
    $files   = [];
    foreach ($entries as $entry) {
        if ($entry[0] === '.') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_link($path)) {
            continue;
        }
        if (is_dir($path)) {
            $folders[] = $entry;
        } else {
            $files[] = $entry;
        }
    }
    sort($folders, SORT_NATURAL | SORT_FLAG_CASE);
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
    return [$folders, $files];
}

/** Builds a URL-encoded link path like ../Downloads/sub%20dir/file.txt */
function linkPath(string $relBase, string $relativeDir, string $name = ''): string {
    $segments = array_merge(
        explode('/', $relBase),
        $relativeDir !== '' ? explode('/', $relativeDir) : [],
        $name !== '' ? [$name] : []
    );
    return implode('/', array_map(
        fn(string $s) => ($s === '..' || $s === '.') ? $s : rawurlencode($s),
        $segments
    ));
}

/** Plain (unencoded) path for copying to the clipboard. */
function plainPath(string $relBase, string $relativeDir, string $name = ''): string {
    return rtrim($relBase . ($relativeDir !== '' ? '/' . $relativeDir : '') . ($name !== '' ? '/' . $name : ''), '/');
}

/** Converts php.ini sizes like "8M" to bytes. */
function iniBytes(string $value): int {
    $value = trim($value);
    $num   = (int)$value;
    switch (strtolower(substr($value, -1))) {
        case 'g': $num *= 1024;
        // no break
        case 'm': $num *= 1024;
        // no break
        case 'k': $num *= 1024;
    }
    return $num;
}

function uploadErrorText(int $code): string {
    return match ($code) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'file too large',
        UPLOAD_ERR_PARTIAL                        => 'partially uploaded',
        UPLOAD_ERR_NO_FILE                        => 'no file',
        UPLOAD_ERR_NO_TMP_DIR                     => 'no temp directory',
        UPLOAD_ERR_CANT_WRITE                     => 'cannot write to disk',
        UPLOAD_ERR_EXTENSION                      => 'blocked by extension',
        default                                   => 'unknown error',
    };
}

function flash(string $message, string $type = 'info'): void {
    $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}

function redirectTo(string $relativeDir): never {
    header('Location: ?current_dir=' . urlencode($relativeDir));
    exit;
}

function csrfField(): string {
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

// ==========================================
// 4. INITIALIZATION & ROUTING
// ==========================================
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

$resolved    = resolvePath($UPLOAD_BASE, (string)($_GET['current_dir'] ?? ''));
$currentDir  = $resolved['absolute'];
$relativeDir = $resolved['relative'];
$rootUploads = realpath($UPLOAD_BASE);

if ($WRITE_HTACCESS && !file_exists($rootUploads . '/.htaccess')) {
    $htaccess = "# Created by file manager: never execute scripts in this folder\n"
        . "<IfModule mod_php.c>\n  php_flag engine off\n</IfModule>\n"
        . "<FilesMatch \"(?i)\\.(php|phtml|phar|php[0-9]|phps|pht|cgi|pl|py|sh)(\\.|$)\">\n"
        . "  Require all denied\n</FilesMatch>\n";
    @file_put_contents($rootUploads . '/.htaccess', $htaccess);
}

// ==========================================
// 5. REQUEST HANDLING (POST ACTIONS)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Request exceeded post_max_size: PHP discards $_POST and $_FILES completely
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if (empty($_POST) && empty($_FILES) && $contentLength > 0) {
        flash(sprintf(
            'Upload too large (%s sent, limit is %s).',
            formatBytes($contentLength),
            ini_get('post_max_size')
        ), 'error');
        redirectTo($relativeDir);
    }

    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Invalid CSRF token. Reload the page and try again.');
    }

    $action = $_POST['action'] ?? '';

    switch ($action) {
        case 'upload':
            if (empty($_FILES['fileToUpload']['name'][0])) {
                flash('No files selected.', 'error');
                break;
            }

            $files   = $_FILES['fileToUpload'];
            $success = 0;
            $failed  = [];

            foreach ($files['name'] as $i => $originalName) {
                $originalName = (string)$originalName;
                $err = (int)$files['error'][$i];
                if ($err !== UPLOAD_ERR_OK) {
                    $failed[] = $originalName . ' (' . uploadErrorText($err) . ')';
                    continue;
                }

                // Sanitize every path part (supports uploaded directory trees)
                $parts = array_values(array_filter(
                    explode('/', str_replace('\\', '/', $originalName)),
                    fn($p) => $p !== ''
                ));
                $safe = array_map('safeName', $parts);
                if (!$safe || in_array(null, $safe, true) || isBlockedName((string)end($safe))) {
                    $failed[] = $originalName . ' (name or type not allowed)';
                    continue;
                }

                $fileName  = (string)array_pop($safe);
                $targetDir = $currentDir . ($safe ? '/' . implode('/', $safe) : '');

                if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
                    $failed[] = $originalName . ' (cannot create folder)';
                    continue;
                }
                $realDir = realpath($targetDir);
                if ($realDir === false || !isInside($currentDir, $realDir)) {
                    $failed[] = $originalName . ' (invalid target)';
                    continue;
                }

                $targetFile = uniquePath($realDir, $fileName); // never overwrite
                if (move_uploaded_file($files['tmp_name'][$i], $targetFile)) {
                    $success++;
                } else {
                    $failed[] = $originalName . ' (move failed)';
                }
            }

            $msg = $success > 0 ? "Successfully uploaded $success item(s)." : 'Failed to upload items.';
            if ($failed) {
                $msg .= ' Problems: ' . implode(', ', array_slice($failed, 0, 3))
                      . (count($failed) > 3 ? ' and ' . (count($failed) - 3) . ' more' : '') . '.';
            }
            flash($msg, $success > 0 && !$failed ? 'success' : 'error');
            break;

        case 'create_folder':
            $folderName = safeName((string)($_POST['folder_name'] ?? ''));
            if ($folderName === null) {
                flash('Invalid folder name.', 'error');
                break;
            }
            $newFolderPath = $currentDir . '/' . $folderName;
            if (file_exists($newFolderPath)) {
                flash('An item with that name already exists.', 'error');
            } elseif (mkdir($newFolderPath, 0755)) {
                flash("Folder '$folderName' created successfully.", 'success');
            } else {
                flash('Could not create folder.', 'error');
            }
            break;

        case 'rename':
            $oldName = basename((string)($_POST['old_name'] ?? ''));
            $newName = safeName(basename((string)($_POST['new_name'] ?? '')));
            $oldPath = $currentDir . '/' . $oldName;

            if ($oldName === '' || $oldName[0] === '.' || is_link($oldPath) || !file_exists($oldPath)) {
                flash('Invalid operation or target not found.', 'error');
            } elseif ($newName === null) {
                flash('Invalid new name.', 'error');
            } elseif (isBlockedName($newName)) {
                flash('That file type is not allowed.', 'error');
            } elseif (file_exists($currentDir . '/' . $newName)) {
                flash('An item with that name already exists.', 'error');
            } elseif (rename($oldPath, $currentDir . '/' . $newName)) {
                flash('Renamed successfully.', 'success');
            } else {
                flash('Could not rename item.', 'error');
            }
            break;

        case 'delete':
            $itemName = basename((string)($_POST['item_name'] ?? ''));
            $itemPath = $currentDir . '/' . $itemName;

            if ($itemName === '' || $itemName[0] === '.' || (!is_link($itemPath) && !file_exists($itemPath))) {
                flash('Item not found.', 'error');
                break;
            }
            $deleted = (is_link($itemPath) || !is_dir($itemPath)) ? unlink($itemPath) : deleteRecursive($itemPath);
            flash(
                $deleted ? "Item '$itemName' deleted successfully." : 'Could not delete item.',
                $deleted ? 'success' : 'error'
            );
            break;

        default:
            flash('Unknown action.', 'error');
    }

    // Post/Redirect/Get: a browser refresh no longer re-submits the action
    redirectTo($relativeDir);
}

// Flash message from the previous request
$message     = '';
$messageType = 'info';
if (!empty($_SESSION['flash'])) {
    $message     = $_SESSION['flash']['message'];
    $messageType = $_SESSION['flash']['type'];
    unset($_SESSION['flash']);
}

// ==========================================
// 6. DATA PREPARATION (DIRECTORY CONTENTS)
// ==========================================
[$folders, $files] = listDir($currentDir);

$parentDir = '';
if ($relativeDir !== '') {
    $pathParts = explode('/', $relativeDir);
    array_pop($pathParts);
    $parentDir = implode('/', $pathParts);
}
$defaultFolderName = bin2hex(random_bytes(16));
$currentUrlPath    = linkPath($REL_BASE, $relativeDir) . '/'; // resolved to a full URL in JS
$formAction        = '?current_dir=' . urlencode($relativeDir);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>File &amp; Folder Manager</title>
    <style>
        :root {
            --primary: #0066cc;
            --success: #28a745;
            --danger: #dc3545;
            --bg-light: #f8f9fa;
            --border-color: #dee2e6;
        }
        body { font-family: system-ui, -apple-system, sans-serif; max-width: 1100px; margin: 40px auto; padding: 0 20px; color: #333; background: #fff; }
        h2, h3 { margin-top: 0; }
        .message { padding: 12px 15px; margin-bottom: 20px; border-radius: 4px; border: 1px solid transparent; }
        .message.success { background: #d4edda; color: #155724; border-color: #c3e6cb; }
        .message.error { background: #f8d7da; color: #721c24; border-color: #f5c6cb; }
        .message.info { background: #e2e3e5; color: #383d41; border-color: #d6d8db; }
        .actions-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 30px; }
        .section { padding: 20px; background: var(--bg-light); border: 1px solid var(--border-color); border-radius: 6px; }
        .breadcrumb { font-weight: 600; margin-bottom: 15px; font-size: 1.1em; color: #555; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; background: #fff; border-radius: 6px; overflow: hidden; border: 1px solid var(--border-color); }
        th, td { padding: 12px 15px; border-bottom: 1px solid var(--border-color); text-align: left; }
        th { background: #f1f3f5; font-weight: 600; }
        tr:last-child td { border-bottom: none; }
        td.name { word-break: break-all; }
        tbody td:last-child { white-space: nowrap; } /* keep rename/delete/open on one line */
        a.open-link { text-decoration: none; margin-left: 4px; vertical-align: middle; }
        form { display: inline-block; margin: 0; }
        input[type="text"] { padding: 6px 10px; border: 1px solid var(--border-color); border-radius: 4px; width: 110px; }
        button { padding: 6px 12px; border: 1px solid var(--border-color); background: #fff; border-radius: 4px; cursor: pointer; font-weight: 500; }
        button:hover { background: #e9ecef; }
        button.btn-danger { color: var(--danger); border-color: #f5c6cb; }
        button.btn-danger:hover { background: #f8d7da; }
        button.btn-primary { background: var(--primary); color: #fff; border-color: var(--primary); }
        button.btn-primary:hover { background: #0056b3; }
        button.btn-copy { padding: 2px 8px; margin-left: 4px; }
        button.btn-copy.copied { background: #d4edda; border-color: #c3e6cb; color: #155724; }
        .folder-link { color: var(--primary); text-decoration: none; font-weight: 600; }
        .folder-link:hover { text-decoration: underline; }
        .back-link { display: inline-block; margin-bottom: 15px; color: var(--primary); text-decoration: none; font-weight: 500; }
        .back-link:hover { text-decoration: underline; }
        .muted { white-space: nowrap; color: #666; }
        @media (max-width: 600px) { .actions-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>

    <h2>File &amp; Folder Manager</h2>

    <?php if ($message !== ''): ?>
        <div class="message <?php echo e($messageType); ?>"><?php echo e($message); ?></div>
    <?php endif; ?>

    <!-- Breadcrumb Navigation -->
    <div class="breadcrumb">
        Path: /<?php echo e(basename($rootUploads)); ?>/<?php echo e($relativeDir); ?>
        <a href="<?php echo e($currentUrlPath); ?>" target="_blank" rel="noopener" title="Open this folder" style="text-decoration: none; margin-left: 4px;">🡆</a>
        <button type="button" class="btn-copy" data-path="<?php echo e($currentUrlPath); ?>" title="Copy full URL of this folder">📋</button>
    </div>

    <?php if ($relativeDir !== ''): ?>
        <a class="back-link" href="?current_dir=<?php echo urlencode($parentDir); ?>">← Back to Parent Directory</a>
    <?php endif; ?>

    <!-- Action Sections -->
    <div class="actions-grid">
        <div class="section">
            <h3>Upload Content</h3>
            <form action="<?php echo e($formAction); ?>" method="POST" enctype="multipart/form-data">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="upload">
                <input type="file" name="fileToUpload[]" multiple required style="width: 100%; margin-bottom: 12px;">
                <button type="submit" class="btn-primary">Upload Selected</button>
            </form>
        </div>

        <div class="section">
            <h3>Create Subfolder</h3>
            <form action="<?php echo e($formAction); ?>" method="POST">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="create_folder">
                <input type="text" name="folder_name" value="<?php echo e($defaultFolderName); ?>" placeholder="Folder name" required style="width: 100%; margin-bottom: 12px; box-sizing: border-box;">
                <button type="submit" class="btn-primary">Create Folder</button>
            </form>
        </div>
    </div>

    <!-- Contents Table -->
    <h3>Directory Contents</h3>
    <table>
        <thead>
            <tr>
                <th>Name</th>
                <th>Type</th>
                <th>Size</th>
                <th>Modified</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($folders) && empty($files)): ?>
                <tr><td colspan="5" style="text-align: center; color: #777;">This directory is empty.</td></tr>
            <?php endif; ?>

            <!-- Folders -->
            <?php foreach ($folders as $folder): ?>
                <?php
                $subDirPath = ($relativeDir !== '' ? $relativeDir . '/' : '') . $folder;
                $folderHref = linkPath($REL_BASE, $relativeDir, $folder);
                $mtime = @filemtime($currentDir . '/' . $folder);
                ?>
                <tr>
                    <td class="name">
                        📁 <a class="folder-link" href="?current_dir=<?php echo urlencode($subDirPath); ?>">
                            <?php echo e($folder); ?>
                        </a>
                    </td>
                    <td>Folder</td>
                    <td>-</td>
                    <td class="muted"><?php echo $mtime ? e(date('Y-m-d H:i', $mtime)) : '-'; ?></td>
                    <td>
                        <form action="<?php echo e($formAction); ?>" method="POST" style="margin-right: 4px;">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="rename">
                            <input type="hidden" name="old_name" value="<?php echo e($folder); ?>">
                            <input type="text" name="new_name" placeholder="New name" required>
                            <button type="submit">Rename</button>
                        </form>
                        <form action="<?php echo e($formAction); ?>" method="POST" onsubmit="return confirm('Delete folder and all contents recursively?');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="item_name" value="<?php echo e($folder); ?>">
                            <button type="submit" class="btn-danger">Delete</button>
                        </form>
                        <a class="open-link" href="<?php echo e($folderHref); ?>" target="_blank" rel="noopener" title="Open">🡆</a>
                        <button type="button" class="btn-copy" data-path="<?php echo e($folderHref); ?>/" title="Copy full URL">📋</button>
                    </td>
                </tr>
            <?php endforeach; ?>

            <!-- Files -->
            <?php foreach ($files as $file): ?>
                <?php
                $filePath  = $currentDir . '/' . $file;
                $fileHref  = linkPath($REL_BASE, $relativeDir, $file);
                $size  = @filesize($filePath);
                $mtime = @filemtime($filePath);
                ?>
                <tr>
                    <td class="name">📄 <?php echo e($file); ?></td>
                    <td>File</td>
                    <td class="muted"><?php echo $size !== false ? e(formatBytes((int)$size)) : '-'; ?></td>
                    <td class="muted"><?php echo $mtime ? e(date('Y-m-d H:i', $mtime)) : '-'; ?></td>
                    <td>
                        <form action="<?php echo e($formAction); ?>" method="POST" style="margin-right: 4px;">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="rename">
                            <input type="hidden" name="old_name" value="<?php echo e($file); ?>">
                            <input type="text" name="new_name" placeholder="New name" required>
                            <button type="submit">Rename</button>
                        </form>
                        <form action="<?php echo e($formAction); ?>" method="POST" onsubmit="return confirm('Are you sure you want to delete this file?');">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="item_name" value="<?php echo e($file); ?>">
                            <button type="submit" class="btn-danger">Delete</button>
                        </form>
                        <a class="open-link" href="<?php echo e($fileHref); ?>" target="_blank" rel="noopener" title="Open">🡆</a>
                        <button type="button" class="btn-copy" data-path="<?php echo e($fileHref); ?>" title="Copy full URL">📋</button>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

<script>
document.addEventListener('click', async (e) => {
    const btn = e.target.closest('.btn-copy');
    if (!btn) return;

    // Resolve the relative link (../Downloads/...) against this page's URL -> full https://host/Downloads/.../
    const text = new URL(btn.dataset.path, location.href).href;
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
        } else {
            // Fallback for http:// or older browsers
            const ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
        }
        const old = btn.textContent;
        btn.textContent = '✔';
        btn.classList.add('copied');
        setTimeout(() => { btn.textContent = old; btn.classList.remove('copied'); }, 1200);
    } catch (err) {
        alert('Copy failed: ' + text);
    }
});
</script>
</body>
</html>

