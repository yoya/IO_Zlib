<?php

require_once dirname(__FILE__).'/../IO/Zlib.php';

if (($argc < 2) || (is_readable($argv[1]) === false)) {
    fprintf(STDERR, "Usage: php zlibinflate.php <zlib_file>\n");
    fprintf(STDERR, "ex) php zlibinflate.php test.zlib > test.txt\n");
    exit(1);
}

$zlibdata = file_get_contents($argv[1]);

$zip = new IO_Zlib();
try {
    echo $zip->inflate($zlibdata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
