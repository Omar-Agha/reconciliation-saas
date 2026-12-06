<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';

$featureFiles = [];
foreach (Finder::create()->files()->in(__DIR__.'/Feature')->name('*Test.php')->sortByName() as $file) {
    $featureFiles[] = $file->getPathname();
}

// Reclaim Laravel and PHPUnit process state between groups of PostgreSQL tests.
$groups = [[__DIR__.'/Unit'], ...array_chunk($featureFiles, 8)];
foreach ($groups as $paths) {
    $process = new Process([PHP_BINARY, $root.'/vendor/bin/pest', ...$paths, ...array_slice($argv, 1)], $root, timeout: null);
    $status = $process->run(static function (string $stream, string $output): void {
        fwrite($stream === Process::ERR ? STDERR : STDOUT, $output);
    });
    if ($status !== 0) {
        exit($status);
    }
}
