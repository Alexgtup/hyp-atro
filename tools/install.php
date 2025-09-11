<?php
declare(strict_types=1);

/**
 * Устанавливает/обновляет/удаляет файлы пакета в корневом проекте Espo/Atro.
 * Используется из composer scripts.
 */

function rrmdir(string $path): void {
    if (!file_exists($path)) return;
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

function rcopy(string $src, string $dst): void {
    if (is_link($dst) || is_file($dst)) { @unlink($dst); }
    if (is_dir($src)) {
        @mkdir($dst, 0775, true);
        $dir = opendir($src);
        while (false !== ($file = readdir($dir))) {
            if ($file === '.' || $file === '..') continue;
            rcopy("$src/$file", "$dst/$file");
        }
        closedir($dir);
    } else {
        @mkdir(dirname($dst), 0775, true);
        @copy($src, $dst);
    }
}

function linkOrCopy(string $src, string $dst): void {
    if (file_exists($dst) || is_link($dst)) return;
    @mkdir(dirname($dst), 0775, true);
    // На macOS/Linux предпочитаем симлинк, если разрешён.
    if (DIRECTORY_SEPARATOR !== '\\') {
        if (@symlink($src, $dst)) return;
    }
    // Фоллбек — рекурсивная копия.
    rcopy($src, $dst);
}

$action = $argv[1] ?? 'install';

$pkgDir     = dirname(__DIR__);             // .../vendor/sbz/hyp-atro
$projectDir = dirname($pkgDir, 3);          // корень проекта (на уровень выше vendor)

$appSrc    = $pkgDir . '/app/AtroModules/HypAtro';
$clientSrc = $pkgDir . '/client/modules/hyp-atro';

$appDst    = $projectDir . '/app/AtroModules/HypAtro';
$clientDst = $projectDir . '/client/modules/hyp-atro';

switch ($action) {
    case 'install':
    case 'update':
        linkOrCopy($appSrc, $appDst);
        linkOrCopy($clientSrc, $clientDst);
        echo "[hyp-atro] linked to project.\n";
        break;

    case 'uninstall':
        rrmdir($appDst);
        rrmdir($clientDst);
        echo "[hyp-atro] removed from project.\n";
        break;

    default:
        fwrite(STDERR, "Unknown action: {$action}\n");
        exit(1);
}
