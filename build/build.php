<?php

/**
 * Builds dist/pkg_jsm_<version>.zip from src/. Usage: php build/build.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$src  = $root . '/src';
$dist = $root . '/dist';
$tmp  = $dist . '/tmp';

$version = (string) simplexml_load_file($src . '/pkg_jsm.xml')->version;

/** Extensions in the package: directory under src/ => zip name. Extended per phase. */
$extensions = [
    'com_jsm'                 => 'com_jsm.zip',
    'plg_system_jsm'          => 'plg_system_jsm.zip',
    'plg_content_jsm'         => 'plg_content_jsm.zip',
    'plg_task_jsm'            => 'plg_task_jsm.zip',
    'plg_jsmpayment_bank'      => 'plg_jsmpayment_bank.zip',
    'plg_jsmpayment_promptpay' => 'plg_jsmpayment_promptpay.zip',
    'plg_jsmpayment_gateway'   => 'plg_jsmpayment_gateway.zip',
    'plg_jsmpayment_twoctwop'  => 'plg_jsmpayment_twoctwop.zip',
];

function zipDir(string $dir, string $zipPath): void
{
    $zip = new ZipArchive();

    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create ' . $zipPath);
    }

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $files = [];

    foreach ($it as $file) {
        $files[] = $file->getPathname();
    }

    sort($files); // deterministic order

    foreach ($files as $path) {
        $local = str_replace('\\', '/', substr($path, strlen($dir) + 1));
        $zip->addFile($path, $local);
    }

    $zip->close();
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }

    rmdir($dir);
}

rrmdir($tmp);
mkdir($tmp . '/packages', 0777, true);

foreach ($extensions as $dir => $zipName) {
    zipDir($src . '/' . $dir, $tmp . '/packages/' . $zipName);
}

copy($src . '/pkg_jsm.xml', $tmp . '/pkg_jsm.xml');
copy($src . '/pkg_script.php', $tmp . '/pkg_script.php');

$out = $dist . '/pkg_jsm_' . $version . '.zip';
zipDir($tmp, $out);
copy($out, $dist . '/pkg_jsm.zip');
rrmdir($tmp);

echo 'Built ' . $out . ' (' . filesize($out) . " bytes)\n";
