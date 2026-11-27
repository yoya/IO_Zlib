<?php

require_once dirname(__FILE__).'/../IO/Zlib.php';

if (($argc < 2) || (is_readable($argv[1]) === false)) {
    fprintf(STDERR, "Usage: php zlibdeflate.php <file>\n");
    fprintf(STDERR, "ex) php zlibdeflate.php test.txt > test.zlib\n");
    exit(1);
}

$data = file_get_contents($argv[1]);

$zip = new IO_Zlib();
echo $zip->deflate($data);
