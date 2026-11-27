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

// LSB first bit writer for synthetic deflate data
class BitWriter {
    var $bits = array();
    function bits($value, $width) { // extra bits and header fields: LSB first
        for ($i = 0 ; $i < $width ; $i++) {
            $this->bits []= ($value >> $i) & 1;
        }
    }
    function code($code, $width) { // Huffman code: MSB first
        for ($i = $width - 1 ; $i >= 0 ; $i--) {
            $this->bits []= ($code >> $i) & 1;
        }
    }
    function data() {
        $data = '';
        foreach (array_chunk($this->bits, 8) as $byte) {
            $value = 0;
            foreach ($byte as $i => $bit) {
                $value |= $bit << $i;
            }
            $data .= chr($value);
        }
        return $data;
    }
}

// zlib header + deflate data + ADLER32 of the expected output
function zlibWrap($deflatedata, $output) {
    return "\x78\x01".$deflatedata.pack('N', hexdec(hash('adler32', $output)));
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

/*
 * code length 16 after 17/18 repeats 0 (the length before 17/18 was repeated)
 *   dynamic Huffman block: literal 0 and End of Block have length 1,
 *   lengths of symbols 1-14 are sent as "18 (11 zeros), 16 (repeat 3)".
 */
$w = new BitWriter();
$w->bits(1, 1); // BFINAL
$w->bits(2, 2); // BTYPE: dynamic Huffman
$w->bits(0, 5); // HLIT: 257
$w->bits(0, 5); // HDIST: 1
$w->bits(14, 4); // HCLEN: 18
// code length code lengths in the order 16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1
foreach (array(2, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 2) as $len) {
    $w->bits($len, 3);
}
// codes: 18 => 0, 1 => 10, 16 => 11
$w->code(2, 2);                    // literal 0: length 1
$w->code(0, 1); $w->bits(0, 7);    // 18: 11 zeros (1-11)
$w->code(3, 2); $w->bits(0, 2);    // 16: repeat 3 times (12-14)
$w->code(0, 1); $w->bits(127, 7);  // 18: 138 zeros (15-152)
$w->code(0, 1); $w->bits(92, 7);   // 18: 103 zeros (153-255)
$w->code(2, 2);                    // 256: length 1
$w->code(2, 2);                    // distance 0: length 1
// data: literal 0 => 0, End of Block => 1
$w->code(0, 1); $w->code(0, 1); $w->code(0, 1); $w->code(1, 1);
$deflatedata = $w->data();
check('code length 16 after 18: gzinflate', "\0\0\0", gzinflate($deflatedata));
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); try { echo $z->inflate($in); } catch (Exception $e) { echo "Exception: ".$e->getMessage(); }', zlibWrap($deflatedata, "\0\0\0"));
check('code length 16 after 18: no warnings', '', $stderr);
check('code length 16 after 18: inflate', "\0\0\0", $stdout);

/*
 * dump() offset in the original data continues over blocks (was reset per block)
 */
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); $z->parse($in); $z->dump();', gzcompress(str_repeat('x', 70000), 0));
check('dump: no warnings', '', $stderr);
check('dump: first block offset', 1, preg_match('/^\[000000\] LEN:65535 /m', $stdout));
check('dump: second block offset', 1, preg_match('/^\[00ffff\] LEN:4465 /m', $stdout));
$w = new BitWriter();
$w->bits(0, 1); $w->bits(1, 2); // fixed Huffman, not final
$w->code(0x30 + 0x41, 8); $w->code(0, 7); // 'A', End of Block
$w->bits(1, 1); $w->bits(1, 2); // fixed Huffman, final
$w->code(0x30 + 0x42, 8); $w->code(0, 7); // 'B', End of Block
$deflatedata = $w->data();
check('dump fixed blocks: gzinflate', 'AB', gzinflate($deflatedata));
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); $z->parse($in); $z->dump();', zlibWrap($deflatedata, 'AB'));
check('dump fixed blocks: second block offset', 1, preg_match('/^\[000001\] 42\(B\)/m', $stdout));

/*
 * IO_Zlib_Deflate::inflate() of raw deflate data without parse() (parse() got too few arguments)
 */
list($status, $stdout, $stderr) = runZlib('$d = new IO_Zlib_Deflate(); echo $d->inflate($in);', gzdeflate($text, 9));
check('Deflate inflate: no warnings', '', $stderr);
check('Deflate inflate', true, $stdout === $text);

/*
 * Composer install: IO_Bit from vendor/autoload.php, repo not on include_path
 */
$proj = sys_get_temp_dir().'/iozlib_'.getmypid();
@mkdir($proj.'/vendor', 0777, true);
$bitdir = dirname(dirname(stream_resolve_include_path('IO/Bit.php')));
file_put_contents($proj.'/vendor/autoload.php', '<?php
spl_autoload_register(function ($class) {
    foreach ('.var_export(array($bitdir, $root), true).' as $dir) {
        $file = $dir."/".str_replace("_", "/", $class).".php";
        if (is_readable($file)) { require_once $file; return; }
    }
});
');
file_put_contents($proj.'/test.zlib', gzcompress($text, 9));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/zlibinflate.php', 'test.zlib'), '', '.', $proj);
check('composer: sample exit status', 0, $status);
check('composer: sample no warnings', '', $stderr);
check('composer: sample output', true, $stdout === $text);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $z = new IO_Zlib(); echo $z->inflate(file_get_contents("test.zlib"));'), '', '.', $proj);
check('composer: autoload', true, $stdout === $text);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $d = new IO_Zlib_Deflate(); echo $d->inflate(substr(file_get_contents("test.zlib"), 2));'), '', '.', $proj);
check('composer: autoload IO_Zlib_Deflate', true, $stdout === $text);
unlink($proj.'/test.zlib');
unlink($proj.'/vendor/autoload.php');
rmdir($proj.'/vendor');
rmdir($proj);

/*
 * samples: usage, parse errors and normal use
 */
foreach (array('zlibdump', 'zlibinflate', 'zlibdeflate') as $sample) {
    list($status, $stdout, $stderr) = runPHP(array("sample/$sample.php"), '');
    check("$sample no argument: exit status", 1, $status);
    check("$sample no argument: usage", 0, strpos($stderr, "Usage: php $sample.php <"));
    list($status, $stdout, $stderr) = runPHP(array("sample/$sample.php", $root.'/no/such/file'), '');
    check("$sample no file: exit status", 1, $status);
    check("$sample no file: usage", 0, strpos($stderr, "Usage: php $sample.php <"));
}
$tmpfile = tempnam(sys_get_temp_dir(), 'iozlib');
file_put_contents($tmpfile, "\x7F\x01".substr(gzcompress('a', 0), 2));
foreach (array('zlibdump', 'zlibinflate') as $sample) {
    list($status, $stdout, $stderr) = runPHP(array("sample/$sample.php", $tmpfile), '');
    check("$sample unknown CM: exit status", 1, $status);
    check("$sample unknown CM: message", "unknown compression method=15\n", $stderr);
}
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdump.php', '-'), "\x78\x01\x00");
check('zlibdump truncated: exit status', 1, $status);
check('zlibdump truncated: message', 0, strpos($stderr, 'getUI16LE: '));
file_put_contents($tmpfile, 'hello');
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdeflate.php', $tmpfile), '');
check('zlibdeflate: output', 'hello', @gzuncompress($stdout));
file_put_contents($tmpfile, $stdout);
list($status, $stdout, $stderr) = runPHP(array('sample/zlibinflate.php', $tmpfile), '');
check('zlibinflate: output', 'hello', $stdout);
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdump.php', '-'), gzcompress('hello', 0));
check('zlibdump stdin: exit status', 0, $status);
check('zlibdump stdin: output', 1, preg_match('/^\[000000\] LEN:5 NLEN:65530 Data:hello$/m', $stdout));
unlink($tmpfile);

/*
 * dynamic Huffman block without distance codes (ValueError from min())
 *   literal 'A' and End of Block have length 1, the one distance length is 0
 */
$w = new BitWriter();
$w->bits(1, 1); $w->bits(2, 2); // BFINAL, BTYPE: dynamic Huffman
$w->bits(0, 5); $w->bits(0, 5); $w->bits(14, 4); // HLIT: 257, HDIST: 1, HCLEN: 18
foreach (array(0, 0, 1, 2, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 2) as $len) {
    $w->bits($len, 3);
}
// codes: 18 => 0, 0 => 10, 1 => 11
$w->code(0, 1); $w->bits(65 - 11, 7);  // 18: 65 zeros (0-64)
$w->code(3, 2);                        // 'A': length 1
$w->code(0, 1); $w->bits(138 - 11, 7); // 18: 138 zeros (66-203)
$w->code(0, 1); $w->bits(52 - 11, 7);  // 18: 52 zeros (204-255)
$w->code(3, 2);                        // 256: length 1
$w->code(2, 2);                        // distance 0: length 0
$w->code(0, 1); $w->code(0, 1); $w->code(1, 1); // 'A', 'A', End of Block
$deflatedata = $w->data();
check('no distance code: gzinflate', 'AA', gzinflate($deflatedata));
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); try { echo $z->inflate($in); } catch (Exception $e) { echo "Exception: ".$e->getMessage(); }', zlibWrap($deflatedata, 'AA'));
check('no distance code: no warnings', '', $stderr);
check('no distance code: inflate', 'AA', $stdout);

/*
 * invalid length/distance codes throw an exception (were undefined array key warnings)
 */
$w = new BitWriter();
$w->bits(1, 1); $w->bits(1, 2); // fixed Huffman, final
$w->code(0x30 + 0x41, 8);       // 'A'
$w->code(0xC0 + 286 - 280, 8);  // length 286 (invalid)
$w->code(0, 5); $w->code(0, 7); // distance 0, End of Block
$deflatedata = $w->data();
check('length 286: gzinflate', false, @gzinflate($deflatedata));
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); try { echo $z->inflate($in); } catch (Exception $e) { echo "Exception: ".$e->getMessage(); }', zlibWrap($deflatedata, 'A'));
check('length 286: no warnings', '', $stderr);
check('length 286: exception', 'Exception: length_value=286', $stdout);
// dynamic Huffman: 256, 257 and distances 30, 31 have length 1
$w = new BitWriter();
$w->bits(1, 1); $w->bits(2, 2); // BFINAL, BTYPE: dynamic Huffman
$w->bits(1, 5); $w->bits(31, 5); $w->bits(14, 4); // HLIT: 258, HDIST: 32, HCLEN: 18
foreach (array(0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1) as $len) {
    $w->bits($len, 3);
}
// codes: 1 => 0, 18 => 1
$w->code(1, 1); $w->bits(138 - 11, 7); // 18: 138 zeros (0-137)
$w->code(1, 1); $w->bits(118 - 11, 7); // 18: 118 zeros (138-255)
$w->code(0, 1); $w->code(0, 1);        // 256, 257: length 1
$w->code(1, 1); $w->bits(30 - 11, 7);  // 18: 30 zeros (distance 0-29)
$w->code(0, 1); $w->code(0, 1);        // distance 30, 31: length 1
$w->code(1, 1); $w->code(0, 1);        // length 257, distance 30 (invalid)
$w->bits(0, 16);
$deflatedata = $w->data();
check('distance 30: gzinflate', false, @gzinflate($deflatedata));
list($status, $stdout, $stderr) = runZlib('$z = new IO_Zlib(); try { echo $z->inflate($in); } catch (Exception $e) { echo "Exception: ".$e->getMessage(); }', zlibWrap($deflatedata, ''));
check('distance 30: no warnings', '', $stderr);
check('distance 30: exception', 'Exception: distance_value=30', $stdout);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
