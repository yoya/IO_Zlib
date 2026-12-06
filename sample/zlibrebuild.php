<?php

require_once dirname(__FILE__).'/../IO/Zlib.php';

$options = getopt("f:");

function usage() {
    fprintf(STDERR, "Usage: php zlibrebuild.php -f <zlib_file>\n");
    fprintf(STDERR, "ex) php zlibrebuild.php -f test.zlib > test2.zlib\n");
    fprintf(STDERR, "ex) php zlibrebuild.php -f - < test.zlib > test2.zlib\n");
}

if (isset($options['f']) === false) {
    usage();
    exit(1);
}
$filename = $options['f'];

if ($filename === '-') {
    $filename = 'php://stdin';
} else if (is_readable($filename) === false) {
    usage();
    exit(1);
}

$zlibdata = file_get_contents($filename);

$zip = new IO_Zlib();
try {
    $zip->parse($zlibdata);
    echo $zip->build();
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
