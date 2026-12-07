<?php
/**
 * 打包牛牛助手独立插件版（addons/niuniuzs）在线升级包 + SHA256 校验文件。
 *
 * 用法：
 *   php scripts/build-update-zip.php [--out=dist] [--version=2.0.1]
 *
 * 产出：
 *   <out>/<version>.zip          （包含 addons/niuniuzs/* 与根目录 nnzs_manifest.json，layout=addon）
 *   <out>/<version>.zip.sha256   （标准 "<sha256>  <version>.zip" 格式）
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(1);
}

$repoRoot = dirname(__DIR__);
$addonDir = $repoRoot . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'niuniuzs';
$infoFile = $addonDir . DIRECTORY_SEPARATOR . 'info.ini';
if (!is_file($infoFile)) {
    fwrite(STDERR, "Missing info.ini: {$infoFile}\n");
    exit(1);
}

$outDir = $repoRoot . DIRECTORY_SEPARATOR . 'dist';
$version = '';
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--out=') === 0) {
        $outDir = substr($arg, 6);
    } elseif (strpos($arg, '--version=') === 0) {
        $version = trim(substr($arg, 10));
    }
}
if ($version === '') {
    $ini = parse_ini_file($infoFile);
    $version = isset($ini['version']) ? trim((string)$ini['version']) : '';
}
if (!preg_match('/^[0-9]+(\.[0-9]+){0,3}(-[A-Za-z0-9.]+)?$/', $version)) {
    fwrite(STDERR, "Invalid version: {$version}\n");
    exit(1);
}

if (!is_dir($outDir) && !mkdir($outDir, 0755, true)) {
    fwrite(STDERR, "Cannot create output dir: {$outDir}\n");
    exit(1);
}

$files = [];
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($addonDir, FilesystemIterator::SKIP_DOTS)
);
foreach ($it as $f) {
    if (!$f->isFile()) {
        continue;
    }
    $abs = $f->getPathname();
    $sub = str_replace('\\', '/', substr($abs, strlen($addonDir) + 1));
    if (strpos($sub, 'data/') === 0) {
        continue;
    }
    $rel = 'addons/niuniuzs/' . $sub;
    $bytes = file_get_contents($abs);
    if ($bytes === false) {
        fwrite(STDERR, "Failed reading: {$abs}\n");
        exit(1);
    }
    // 规范化文本文件为 LF，避免跨平台打包差异
    if (preg_match('/\.(php|html|htm|css|js|ini|json|txt|md)$/i', $rel)) {
        $bytes = str_replace("\r\n", "\n", $bytes);
    }
    if ($rel === 'addons/niuniuzs/info.ini') {
        $bytes = preg_replace('/^\s*state\s*=.*$/mi', 'state = 0', $bytes);
        $bytes = preg_replace('/^\s*url\s*=.*\n?/mi', '', $bytes);
        $bytes = rtrim($bytes) . "\n";
    }
    $files[$rel] = $bytes;
}
ksort($files);

$manifestFiles = [];
foreach ($files as $rel => $bytes) {
    $manifestFiles[$rel] = hash('sha256', $bytes);
}
$manifest = [
    'name'       => 'niuniuzs',
    'layout'     => 'addon',
    'version'    => $version,
    'built_at'   => gmdate('c'),
    'files'      => $manifestFiles,
    'obsolete'   => [],
];
$manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

$zipPath = rtrim($outDir, '/\\') . DIRECTORY_SEPARATOR . $version . '.zip';
if (is_file($zipPath)) {
    unlink($zipPath);
}
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot open zip: {$zipPath}\n");
    exit(1);
}
$zip->addFromString('nnzs_manifest.json', $manifestJson);
foreach ($files as $rel => $bytes) {
    $zip->addFromString($rel, $bytes);
}
$zip->close();

$sha256 = hash_file('sha256', $zipPath);
$shaLine = $sha256 . '  ' . basename($zipPath) . "\n";
file_put_contents($zipPath . '.sha256', $shaLine);

echo "Built: {$zipPath}\n";
echo "Files: " . count($files) . "\n";
echo "Size:  " . filesize($zipPath) . " bytes\n";
echo "SHA256: {$sha256}\n";
