<?php

require_once dirname(__FILE__).'/../IO/Zlib.php';

$zlibdata = file_get_contents($argv[1]);

$zip = new IO_Zlib();
echo $zip->inflate($zlibdata);
