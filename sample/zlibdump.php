<?php

require_once dirname(__FILE__).'/../IO/Zlib.php';

if (($argc < 2) || (($argv[1] !== '-') && (is_readable($argv[1]) === false))) {
    fprintf(STDERR, "Usage: php zlibdump.php <zlib_file>\n");
    fprintf(STDERR, "ex) php zlibdump.php test.zlib\n");
    fprintf(STDERR, "ex) php zlibdump.php - < test.zlib\n");
    exit(1);
}

$filename = $argv[1];

if ($filename === '-')  {
   $filename = 'php://stdin';
}

$zlibdata = file_get_contents($filename);

$zip = new IO_Zlib();
try {
    $zip->parse($zlibdata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
$zip->dump();
