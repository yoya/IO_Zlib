<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 *   PHP's zlib functions (gzcompress, gzuncompress) are used as the oracle.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

// run php in a child process (for warnings, exit status and STDOUT/STDERR)
function runPHP($args, $stdin, $include_path = null, $cwd = null) {
    global $root;
    $cmd = array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting='.E_ALL,
                 '-d', 'include_path='.(is_null($include_path) ? get_include_path() : $include_path));
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes, is_null($cwd) ? $root : $cwd);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    return array($status, $stdout, $stderr);
}

// run code after loading IO/Zlib.php in a child process, STDIN is given as $in
function runZlib($code, $stdin = '') {
    return runPHP(array('-r', 'require "IO/Zlib.php"; $in = stream_get_contents(STDIN); '.$code), $stdin);
}

/*
 * deflate() works on PHP 8 (IO_Zlib_Deflate::deflate() was called statically)
 */
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->deflate($in);', 'hello');
check('deflate: exit status', 0, $status);
check('deflate: no warnings', '', $stderr);
check('deflate: gzuncompress', 'hello', @gzuncompress($stdout));

/*
 * parse() on PHP 8.2+ without deprecation (adler32 was a dynamic property)
 */
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); $z->parse($in); printf("%08x", $z->adler32);', gzcompress('hello'));
check('parse: no warnings', '', $stderr);
check('parse: adler32', bin2hex(substr(gzcompress('hello'), -4)), $stdout);

/*
 * inflate() (called an undefined function IO_SWF_Deflate)
 *   stored (level 0), fixed Huffman (short input) and dynamic Huffman blocks
 */
$text = '';
for ($i = 0 ; $i < 2000 ; $i++) {
    $text .= "line $i: ".str_repeat(chr(0x41 + ($i * 7) % 26), $i % 13)."\n";
}
$inputs = array('empty' => '', 'a' => 'a', 'repeat' => str_repeat('hello ', 50), 'text' => $text);
foreach ($inputs as $name => $input) {
    foreach (array(0, 1, 9) as $level) {
        list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->inflate($in);', gzcompress($input, $level));
        check("inflate $name level $level: no warnings", '', $stderr);
        check("inflate $name level $level", $input, $stdout);
    }
}

/*
 * deflate() of more than 65535 bytes (BFINAL was set on every stored block)
 */
$big = str_repeat($text, 3); // 3 blocks
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->deflate($in);', $big);
check('deflate big: no warnings', '', $stderr);
check('deflate big: gzuncompress', true, @gzuncompress($stdout) === $big);
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->inflate($z->deflate($in));', $big);
check('deflate big: inflate', true, $stdout === $big);
foreach (array(65535, 65536) as $len) {
    $input = str_repeat('x', $len);
    list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->deflate($in);', $input);
    check("deflate $len: gzuncompress", true, @gzuncompress($stdout) === $input);
}

/*
 * deflate() of empty data (no block was written)
 */
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->deflate($in);', '');
check('deflate empty: gzuncompress', '', @gzuncompress($stdout));
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); echo $z->inflate($z->deflate($in));', '');
check('deflate empty: inflate no warnings', '', $stderr);
check('deflate empty: inflate', '', $stdout);

/*
 * parse() with an offset (the offset was added twice when reading ADLER32)
 */
$z = gzcompress($text, 9);
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); $z->parse($in, 3); printf("%08x", $z->adler32);', "abc".$z."trailing");
check('parse offset: no warnings', '', $stderr);
check('parse offset: adler32', bin2hex(substr($z, -4)), $stdout);
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); $z->parse($in); printf("%08x", $z->adler32);', $z."trailing");
check('parse trailing data: adler32', bin2hex(substr($z, -4)), $stdout);

/*
 * unknown compression method (the exception was created but not thrown)
 */
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); try { $z->parse($in); echo "parsed"; } catch (Exception $e) { echo "Exception: ".$e->getMessage(); }', "\x7F\x01".substr(gzcompress('a', 0), 2));
check('unknown CM', 'Exception: unknown compression method=15', $stdout);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
