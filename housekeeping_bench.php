#!/usr/bin/env php
<?php
/**
 * Housekeeping second-pass overhead benchmark.
 *
 * Creates a temporary directory tree, benchmarks single vs double traversal,
 * then cleans up. Run with: php housekeeping_bench.php [dirs] [files_per_dir]
 *
 * Defaults: 1000 dirs, 5 files each (simulates profiler sessions).
 * For NFS, expect higher latency per stat/readdir — the relative overhead
 * should remain similar but absolute times will be larger.
 *
 * To test on your NFS mount, override the temp dir:
 *   TMPDIR=/mnt/nfs/tmp php housekeeping_bench.php
 */

$dirCount = (int)($argv[1] ?? 1000);
$filesPerDir = (int)($argv[2] ?? 5);

$base = sys_get_temp_dir() . '/hk_bench_' . getmypid();
mkdir($base);

echo "Creating test tree: $dirCount dirs × $filesPerDir files...\n";

for ($d = 0; $d < $dirCount; $d++) {
    $dir = "$base/sess_" . str_pad((string)$d, 4, '0', STR_PAD_LEFT);
    mkdir($dir);
    for ($f = 0; $f < $filesPerDir; $f++) {
        touch("$dir/profile_$f.dat");
    }
}

// Add some nesting (50 dirs, 3 levels deep)
for ($d = 0; $d < 50; $d++) {
    $dir = "$base/deep_$d/level1/level2";
    mkdir($dir, 0777, true);
    for ($f = 0; $f < 3; $f++) {
        touch("$dir/data_$f.bin");
    }
}

$totalFiles = $dirCount * $filesPerDir + 150;
$totalDirs = $dirCount + 150; // 50*3 nested dirs
echo "Tree ready: ~$totalDirs dirs, ~$totalFiles files\n";
echo "Location: $base\n";
echo str_repeat('-', 60) . "\n";

// Warm filesystem caches (important on NFS)
echo "Warming caches...\n";
$w = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
foreach ($w as $_) {}

// Pass 1: LEAVES_ONLY (file iteration, no unlink)
$t0 = hrtime(true);
$dir = new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS);
$iter = new RecursiveIteratorIterator($dir); // LEAVES_ONLY
foreach ($iter as $file) {
    $file->isFile();
}
$pass1 = (hrtime(true) - $t0) / 1e6;

// Pass 2: CHILD_FIRST (directory walk + stat)
$t0 = hrtime(true);
$dir2 = new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS);
$iter2 = new RecursiveIteratorIterator($dir2, RecursiveIteratorIterator::CHILD_FIRST);
$statCount = 0;
foreach ($iter2 as $entry) {
    if (!$entry->isDir()) continue;
    @stat($entry->getPathname());
    $statCount++;
}
$pass2 = (hrtime(true) - $t0) / 1e6;

// Combined
$combined = $pass1 + $pass2;

echo str_repeat('-', 60) . "\n";
printf("Pass 1 (file traversal):       %8.1f ms\n", $pass1);
printf("Pass 2 (dir walk + %d stats): %8.1f ms\n", $statCount, $pass2);
printf("Combined:                      %8.1f ms\n", $combined);
printf("Second-pass overhead:          %8.1f ms (+%.0f%%)\n", $pass2, ($pass2 / $pass1) * 100);
echo str_repeat('-', 60) . "\n";

// Cleanup
echo "Cleaning up...\n";
$cleanup = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($cleanup as $e) {
    $e->isDir() ? rmdir($e->getPathname()) : unlink($e->getPathname());
}
rmdir($base);
echo "Done.\n";
