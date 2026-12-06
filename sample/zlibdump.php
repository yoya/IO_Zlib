<?php

require_once dirname(__FILE__).'/../IO/Zlib.php';

$options = getopt("f:h");

if (isset($options['f'])) {
    $filename = $options['f'];
} else { // positional form: php zlibdump.php [-h] <zlib_file>
    $filename = null;
    for ($i = 1 ; $i < $argc ; $i++) {
        if ($argv[$i] !== '-h') {
            $filename = $argv[$i];
            break;
        }
    }
}

if (is_null($filename) || (($filename !== '-') && (is_readable($filename) === false))) {
    fprintf(STDERR, "Usage: php zlibdump.php <zlib_file>\n");
    fprintf(STDERR, "Usage: php zlibdump.php -f <zlib_file> [-h]\n");
    fprintf(STDERR, "ex) php zlibdump.php test.zlib\n");
    fprintf(STDERR, "ex) php zlibdump.php - < test.zlib\n");
    fprintf(STDERR, "ex) php zlibdump.php -f test.zlib -h\n");
    exit(1);
}

if ($filename === '-')  {
   $filename = 'php://stdin';
}

$zlibdata = file_get_contents($filename);

$opts = array('hexdump' => isset($options['h']));

$zip = new IO_Zlib();
try {
    $zip->parse($zlibdata);
} catch (Exception $e) {
    fprintf(STDERR, "%s\n", $e->getMessage());
    exit(1);
}
$zip->dump($opts);
