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

/*
 * test data (tests/data/, generated by tests/data/make.php)
 *   parsed in this process; any PHP warning/notice counts as a failure
 */
require_once 'IO/Zlib.php';
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    global $failed;
    $failed++;
    echo "FAIL: PHP error: $errstr ($errfile:$errline)".PHP_EOL;
    return true;
});
function data($name) {
    return file_get_contents(dirname(__FILE__).'/data/'.$name);
}
function adler($str) {
    return hexdec(hash('adler32', $str));
}
function parsed($name) {
    $z = new IO_Zlib();
    $z->parse(data($name));
    return $z;
}
// strip offsets: array of codes as 'V:97', 'L:11+1,D:7+0', 'END'
function codes($data) {
    $ret = array();
    foreach ($data as $v) {
        if (isset($v['Value'])) {
            $ret[] = 'V:'.$v['Value'];
        } else if (isset($v['Length'])) {
            $ret[] = "L:{$v['Length']}+{$v['LengthExtend']},D:{$v['Distance']}+{$v['DistanceExtend']}";
        } else {
            $ret[] = 'END';
        }
    }
    return $ret;
}
function offsets($data) {
    $ret = array();
    foreach ($data as $v) {
        $ret[] = array($v['_byte_offset'], $v['_bit_offset'], $v['_bit_length']);
    }
    return $ret;
}
$hello = "hello, hello, hello!\x90\xff";
$expect = array(
    'stored.zlib' => 'hello', 'stored3.zlib' => 'abcde', 'fixed.zlib' => $hello,
    'fixed_run.zlib' => str_repeat('a', 262), 'dynamic.zlib' => 'abbbb',
    'multi.zlib' => 'ABCabbbb', 'fdict.zlib' => 'hello', 'no_adler.zlib' => 'hello',
);
// the oracle agrees with the expected output (fdict needs a dictionary, no ADLER32 in no_adler)
foreach ($expect as $file => $out) {
    if ($file !== 'fdict.zlib' && $file !== 'no_adler.zlib') {
        check("$file: gzuncompress", $out, gzuncompress(data($file)));
    }
}

// stored
$z = parsed('stored.zlib');
check('stored: cmf', 0x78, $z->cmf);
check('stored: flg', 0x01, $z->flg);
check('stored: dictid', null, $z->dictid);
check('stored: adler32', adler('hello'), $z->adler32);
check('stored: blocks', array(array('(BFINAL)' => 1, 'BTYPE' => 0, 'LEN' => 5, 'NLEN' => 0xffff - 5, 'Data' => 'hello')),
      $z->deflate->compressed_data);
$z = parsed('stored3.zlib');
$b = $z->deflate->compressed_data;
check('stored3: block count', 3, count($b));
check('stored3: BFINAL', array(0, 0, 1), array_map(function($x) { return $x['(BFINAL)']; }, $b));
check('stored3: LEN', array(3, 0, 2), array_map(function($x) { return $x['LEN']; }, $b));
check('stored3: NLEN', array(0xfffc, 0xffff, 0xfffd), array_map(function($x) { return $x['NLEN']; }, $b));
check('stored3: Data', array('abc', '', 'de'), array_map(function($x) { return $x['Data']; }, $b));
check('stored3: adler32', adler('abcde'), $z->adler32);

// fixed Huffman
$z = parsed('fixed.zlib');
check('fixed: flg', 0x9c, $z->flg);
$b = $z->deflate->compressed_data;
check('fixed: block count', 1, count($b));
check('fixed: BFINAL/BTYPE', array(1, 1), array($b[0]['(BFINAL)'], $b[0]['BTYPE']));
check('fixed: codes', array('V:104', 'V:101', 'V:108', 'V:108', 'V:111', 'V:44', 'V:32',
                            'L:11+1,D:7+0', 'V:33', 'V:144', 'V:255', 'END'), codes($b[0]['Data']));
check('fixed: offsets', array(array(2, 3, 8), array(3, 3, 8), array(4, 3, 8), array(5, 3, 8),
                              array(6, 3, 8), array(7, 3, 8), array(8, 3, 8),
                              array(9, 3, 14), array(11, 1, 8), array(12, 1, 9),
                              array(13, 2, 9), array(14, 3, 7)), offsets($b[0]['Data']));
check('fixed: adler32', adler($hello), $z->adler32);
$z = parsed('fixed_run.zlib');
check('fixed_run: codes', array('V:97', 'L:258+0,D:1+0', 'L:3+0,D:1+0', 'END'),
      codes($z->deflate->compressed_data[0]['Data']));

// dynamic Huffman
$z = parsed('dynamic.zlib');
$b = $z->deflate->compressed_data[0];
check('dynamic: header', array(1, 2, 258, 1, 18),
      array($b['(BFINAL)'], $b['BTYPE'], $b['HLIT'], $b['HDIST'], $b['HCLEN']));
check('dynamic: codes', array('V:97', 'V:98', 'L:3+0,D:1+0', 'END'), codes($b['Data']));
check('dynamic: offsets', array(array(15, 1, 2), array(15, 3, 2), array(15, 5, 3), array(16, 0, 2)),
      offsets($b['Data']));

// mixed block types
$z = parsed('multi.zlib');
$b = $z->deflate->compressed_data;
check('multi: BTYPE', array(0, 1, 2), array_map(function($x) { return $x['BTYPE']; }, $b));
check('multi: BFINAL', array(0, 0, 1), array_map(function($x) { return $x['(BFINAL)']; }, $b));
check('multi: stored Data', 'AB', $b[0]['Data']);
check('multi: fixed codes', array('V:67', 'END'), codes($b[1]['Data']));
check('multi: dynamic codes', array('V:97', 'V:98', 'L:3+0,D:1+0', 'END'), codes($b[2]['Data']));

// optional fields
$z = parsed('fdict.zlib');
check('fdict: flg', 0x20, $z->flg);
check('fdict: dictid', 0x12345678, $z->dictid);
check('fdict: adler32', adler('hello'), $z->adler32);
check('fdict: Data', 'hello', $z->deflate->compressed_data[0]['Data']);
check('no_adler: adler32', null, parsed('no_adler.zlib')->adler32);

// inflate
foreach ($expect as $file => $out) {
    $z = new IO_Zlib();
    check("$file: inflate", $out, $z->inflate(data($file)));
}

// raw deflate
$d = new IO_Zlib_Deflate();
check('fixed.deflate: parse length', 14, $d->parse(data('fixed.deflate'), 0));
check('fixed.deflate: codes', 12, count($d->compressed_data[0]['Data']));
check('fixed.deflate: inflate', $hello, $d->inflate(data('fixed.deflate')));
$d = new IO_Zlib_Deflate();
check('fixed.deflate: inflate without parse', $hello, $d->inflate(data('fixed.deflate')));
$d = new IO_Zlib_Deflate();
check('fixed.zlib: Deflate parse at offset 2', 14, $d->parse(data('fixed.zlib'), 2));
$d = new IO_Zlib_Deflate();
check('stored3: Deflate parse length', 26 - 6, $d->parse(data('stored3.zlib'), 2));

// build: deflate() writes one stored block with header 78 01 (RFC 1950 / 1951)
$z = new IO_Zlib();
check('deflate("hello") == stored.zlib', data('stored.zlib'), $z->deflate('hello'));
$z = new IO_Zlib();
check('stored.zlib: inflate -> deflate round trip', data('stored.zlib'), $z->deflate($z->inflate(data('stored.zlib'))));
$d = new IO_Zlib_Deflate();
check('Deflate deflate("hello")', substr(data('stored.zlib'), 2, -4), $d->deflate('hello'));
$d = new IO_Zlib_Deflate();
check('Deflate deflate("")', "\x01\x00\x00\xff\xff", $d->deflate(''));
foreach (array('fixed.zlib', 'dynamic.zlib', 'multi.zlib') as $file) {
    $z = new IO_Zlib();
    $out = $z->inflate(data($file));
    $z = new IO_Zlib();
    check("$file: inflate -> deflate -> gzuncompress", $out, gzuncompress($z->deflate($out)));
}

// adler32 (RFC 1950 8.2)
$z = new IO_Zlib();
check('adler32 empty', 1, $z->adler32(''));
check('adler32 hello', adler('hello'), $z->adler32('hello'));
$long = str_repeat("\xff", 6000);  // past the 5552 byte modulo boundary
check('adler32 long', adler($long), $z->adler32($long));

// dump
function dumpOf($name) {
    $z = parsed($name);
    ob_start();
    $z->dump();
    return ob_get_clean();
}
$out = dumpOf('fixed.zlib');
check('dump fixed: header', 0, strpos($out, "CMF:78(CINFO=7 CM=8) FLG:0x9C(FLEVEL=2 FDICT=0 FCHECK=28)\n(BFINAL)=1 BTYPE:1\n"));
check('dump fixed: first literal', true, strpos($out, "[000000] 68(h) (offset:0x02.03 bitlen:8)\n") !== false);
check('dump fixed: length', true, strpos($out, "[000007] Length:11 LengthExtend:1 Distance:7 DistanceExtend:0 (offset:0x09.03 bitlen:14)\n") !== false);
check('dump fixed: literal after copy', true, strpos($out, "[000013] 21(!) (offset:0x0b.01 bitlen:8)\n") !== false);
check('dump fixed: 9 bit literal', true, strpos($out, "[000015] FF(\xff) (offset:0x0d.02 bitlen:9)\n") !== false);
check('dump fixed: terminate', true, strpos($out, "(Terminate) (offset:0x0e.03 bitlen:7)\n") !== false);
check('dump fixed: adler32', true, strpos($out, "ADLER32:".adler($hello)."\n") !== false);
$out = dumpOf('multi.zlib');
check('dump multi: stored', true, strpos($out, "[000000] LEN:2 NLEN:65533 Data:AB\n") !== false);
check('dump multi: fixed', true, strpos($out, "(BFINAL)=0 BTYPE:1\n[000002] 43(C)") !== false);
check('dump multi: dynamic header', true, strpos($out, "(BFINAL)=1 BTYPE:2\nHLIT:258 HDIST:1 HCLEN:18\n[000003] 61(a)") !== false);
check('dump multi: dynamic length', true, strpos($out, "[000005] Length:3 LengthExtend:0 Distance:1 DistanceExtend:0") !== false);
$out = dumpOf('fdict.zlib');
check('dump fdict', true, strpos($out, "FDICT=1 FCHECK=0)\nDICTID=0x12345678\n") !== false);
$out = dumpOf('no_adler.zlib');
check('dump no_adler', true, substr($out, -9) === "ADLER32:\n");
foreach (array('stored.zlib', 'stored3.zlib', 'fixed_run.zlib', 'dynamic.zlib') as $file) {
    check("dump $file: ends with ADLER32", true, (bool) preg_match('/ADLER32:\d+\n$/', dumpOf($file)));
}

/*
 * broken input: exceptions, in a child process with a time limit
 */
function brokenZlib($name, $method) {
    $code = 'require "IO/Zlib.php"; $z = new IO_Zlib(); '.
            'try { $z->'.$method.'(file_get_contents("tests/data/'.$name.'")); echo "no exception"; } '.
            'catch (Exception $e) { echo get_class($e).": ".$e->getMessage(); }';
    return runPHP(array('-d', 'max_execution_time=20', '-r', $code), '');
}
$broken = array(
    // file, IO_Zlib method, expected class: message
    array('truncated.zlib', 'parse', 'IO_Bit_Exception: getUIBitLSB: 8 <= 8'),
    array('truncated_stored.zlib', 'parse', 'IO_Bit_Exception: getData: 9 < 7 + 5'),
    array('btype3.zlib', 'parse', 'Exception: Error BTYPE(3)'),
    array('cm15.zlib', 'parse', 'Exception: unknown compression method=15'),
    array('empty.zlib', 'parse', 'IO_Bit_Exception: getUI8: 0 < 0 + 1'),
    array('far_distance.zlib', 'inflate', 'Exception: data_len:1 < distance:2(2+0)'),
    array('truncated.zlib', 'inflate', 'IO_Bit_Exception: getUIBitLSB: 8 <= 8'),
);
foreach ($broken as $c) {
    list($status, $stdout, $stderr) = brokenZlib($c[0], $c[1]);
    check("$c[0] $c[1]: exit status", 0, $status);
    check("$c[0] $c[1]: no warnings", '', $stderr);
    check("$c[0] $c[1]: exception", $c[2], $stdout);
}
// every truncation of every valid file throws (no warnings, no hang)
$code = 'require "IO/Zlib.php"; $n = 0; foreach ($argv as $i => $f) { if ($i === 0) continue; '.
        '$data = file_get_contents($f); for ($len = 0; $len < strlen($data) - 4; $len++) { '.
        '$z = new IO_Zlib(); try { $z->inflate(substr($data, 0, $len)); echo "no exception: $f $len\n"; } '.
        'catch (Exception $e) { $n++; } } } echo "thrown:$n";';
$files = array();
$total = 0;
foreach (array_keys($expect) as $file) {
    if ($file === 'no_adler.zlib') {
        continue;  // no ADLER32 to cut off
    }
    $files[] = "tests/data/$file";
    $total += strlen(data($file)) - 4;
}
list($status, $stdout, $stderr) = runPHP(array_merge(array('-d', 'max_execution_time=60', '-r', $code, '--'), $files), '');
check('truncations: no warnings', '', $stderr);
check('truncations: all throw', "thrown:$total", $stdout);

/*
 * samples on the test data
 */
foreach ($expect as $file => $out) {
    list($status, $stdout, $stderr) = runPHP(array('sample/zlibdump.php', "tests/data/$file"), '');
    check("zlibdump $file: exit status", 0, $status);
    check("zlibdump $file: no warnings", '', $stderr);
    check("zlibdump $file: output", $stdout, dumpOf($file));
    list($status, $stdout, $stderr) = runPHP(array('sample/zlibinflate.php', "tests/data/$file"), '');
    check("zlibinflate $file: exit status", 0, $status);
    check("zlibinflate $file: no warnings", '', $stderr);
    check("zlibinflate $file: output", $out, $stdout);
}
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdeflate.php', 'tests/data/hello.txt'), '');
check('zlibdeflate hello.txt: exit status', 0, $status);
check('zlibdeflate hello.txt: no warnings', '', $stderr);
check('zlibdeflate hello.txt: output', "\x78\x01\x01\x15\x00\xea\xff".data('hello.txt').pack('N', adler(data('hello.txt'))), $stdout);
foreach (array('truncated.zlib' => 'getUIBitLSB: 8 <= 8', 'btype3.zlib' => 'Error BTYPE(3)',
               'far_distance.zlib' => null) as $file => $msg) {
    foreach (array('zlibdump', 'zlibinflate') as $sample) {
        if (is_null($msg) && $sample === 'zlibdump') {
            continue;  // parses fine, only inflate fails
        }
        list($status, $stdout, $stderr) = runPHP(array('-d', 'max_execution_time=20', "sample/$sample.php", "tests/data/$file"), '');
        check("$sample $file: exit status", 1, $status);
        check("$sample $file: message", (is_null($msg) ? 'data_len:1 < distance:2(2+0)' : $msg)."\n", $stderr);
    }
}

/*
 * dump -h (hexdump of the header, each block's bytes and ADLER32)
 */
function dumpHexOf($name) {
    $z = parsed($name);
    ob_start();
    $z->dump(array('hexdump' => true));
    return ob_get_clean();
}
// hexdump lines: the column header and the address lines
function stripHexdump($out) {
    return preg_replace('/^(             0  1  2 .*|0x[0-9a-f]{8} .*)\n/m', '', $out);
}
$hexhead = "             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n";
foreach (array_keys($expect) as $file) {
    check("dump $file: no hexdump without -h", false, strpos(dumpOf($file), $hexhead));
    check("dump $file: dump(array()) == dump()", dumpOf($file), call_user_func(function() use ($file) {
        $z = parsed($file); ob_start(); $z->dump(array()); return ob_get_clean(); }));
    check("dump -h $file: same lines plus hexdump", dumpOf($file), stripHexdump(dumpHexOf($file)));
}
$out = dumpHexOf('multi.zlib');
check('dump -h multi: header', true, strpos($out, "FCHECK=1)\n".$hexhead."0x00000000  78 01 ") !== false);
check('dump -h multi: stored block bytes', true,
      strpos($out, "Data:AB\n".$hexhead."0x00000000        00 02 00 fd ff 41  42 ") !== false);
check('dump -h multi: fixed block bytes', true,
      strpos($out, "(Terminate) (offset:0x0a.03 bitlen:7)\n".$hexhead."0x00000000                              72 06 34 ") !== false);
check('dump -h multi: dynamic block bytes', true,
      strpos($out, "(offset:0x19.02 bitlen:2)\n".$hexhead."0x00000000                                    34 00 07 02 00 ") !== false);
check('dump -h multi: dynamic block ends at 0x19', true,
      strpos($out, "\n0x00000010  00 00 00 82 58 df 1f e2  c3 05  ") !== false);
check('dump -h multi: adler32', true,
      (bool) preg_match('/ADLER32:\d+\n'.preg_quote($hexhead, '/').'0x00000010 {33}0b 29 02 b0 +\)  \n$/', $out));
$out = dumpHexOf('fdict.zlib');
check('dump -h fdict: header with DICTID', true,
      strpos($out, "DICTID=0x12345678\n".$hexhead."0x00000000  78 20 12 34 56 78 ") !== false);
check('dump -h no_adler: ends with ADLER32 line', true, substr(dumpHexOf('no_adler.zlib'), -9) === "ADLER32:\n");
$d = new IO_Zlib_Deflate();
$d->parse(data('fixed.deflate'), 0);
ob_start();
$d->dump(array('hexdump' => true));
$out = ob_get_clean();
check('Deflate dump -h: block bytes', true, strpos($out, "0x00000000  cb 48 cd c9 c9 d7 51 40  a6 14 27 fc 07 00 ") !== false);
foreach (array(array('-h', 'tests/data/multi.zlib'), array('-f', 'tests/data/multi.zlib', '-h'),
               array('-h', '-f', 'tests/data/multi.zlib')) as $args) {
    list($status, $stdout, $stderr) = runPHP(array_merge(array('sample/zlibdump.php'), $args), '');
    $a = implode(' ', $args);
    check("zlibdump $a: exit status", 0, $status);
    check("zlibdump $a: no warnings", '', $stderr);
    check("zlibdump $a: output", dumpHexOf('multi.zlib'), $stdout);
}
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdump.php', '-h', '-'), data('multi.zlib'));
check('zlibdump -h - (stdin): output', dumpHexOf('multi.zlib'), $stdout);
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdump.php', '-f', 'tests/data/multi.zlib'), '');
check('zlibdump -f without -h: output', dumpOf('multi.zlib'), $stdout);
list($status, $stdout, $stderr) = runPHP(array('sample/zlibdump.php', '-h'), '');
check('zlibdump -h without file: exit status', 1, $status);
check('zlibdump -h without file: usage', 0, strpos($stderr, 'Usage: php zlibdump.php <'));

/*
 * build: re-encode the parsed structure bit for bit
 */
$valid = array_merge(array_keys($expect), array('far_distance.zlib'));
foreach ($valid as $file) {
    check("build $file: round trip", data($file), parsed($file)->build());
}
$d = new IO_Zlib_Deflate();
$d->parse(data('fixed.deflate'), 0);
check('Deflate build fixed.deflate: round trip', data('fixed.deflate'), $d->build());
$d = new IO_Zlib_Deflate();
$d->parse(data('multi.zlib'), 2);
check('Deflate build multi.zlib at offset 2', substr(data('multi.zlib'), 2, -4), $d->build());
// gzcompress / gzdeflate output: stored (several blocks), fixed and dynamic (several blocks)
mt_srand(1);
$words = array('zlib', 'deflate', 'huffman', 'the', 'a', 'of', 'bit', 'byte', 'block', 'code');
$text = '';
for ($i = 0 ; $i < 40000 ; $i++) {
    $text .= $words[mt_rand(0, 9)].(mt_rand(0, 9) ? ' ' : chr(mt_rand(0, 255)));
}
$btypes = array();
foreach (array(0, 1, 6, 9) as $level) {
    foreach (array('text' => $text, 'short' => 'hello, hello, hello!') as $name => $src) {
        $in = gzcompress($src, $level);
        $z = new IO_Zlib();
        $z->parse($in);
        check("build gzcompress($name, $level): round trip", true, $z->build() === $in);
        foreach ($z->deflate->compressed_data as $b) {
            $btypes[$b['BTYPE']] = isset($btypes[$b['BTYPE']]) ? $btypes[$b['BTYPE']] + 1 : 1;
        }
        $in = gzdeflate($src, $level);
        $d = new IO_Zlib_Deflate();
        $d->parse($in, 0);
        check("build gzdeflate($name, $level): round trip", true, $d->build() === $in);
    }
}
ksort($btypes);
check('build gzcompress: block types covered', array(0, 1, 2), array_keys($btypes));
check('build gzcompress: several stored and dynamic blocks', true, ($btypes[0] >= 4) && ($btypes[2] >= 2));
// sync flush: empty stored blocks after Huffman blocks (padding bits mid-stream)
if (function_exists('deflate_init')) { // PHP >= 7.0
    $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, array('level' => 6));
    $in = deflate_add($ctx, 'abc', ZLIB_SYNC_FLUSH).deflate_add($ctx, 'defdefdef', ZLIB_FULL_FLUSH).deflate_add($ctx, 'x', ZLIB_FINISH);
    $z = new IO_Zlib();
    $z->parse($in);
    check('build sync flush: blocks', array(1, 0, 1, 0, 1), array_map(function($x) { return $x['BTYPE']; }, $z->deflate->compressed_data));
    check('build sync flush: round trip', true, $z->build() === $in);
}
// padding bits are kept as parsed, even when not zero
$in = data('fixed.zlib');
$in[15] = "\xfc"; // padding after the last block: 111111
check('build fixed.zlib with padding bits: gzuncompress', $hello, gzuncompress($in));
$z = new IO_Zlib();
$z->parse($in);
check('build fixed.zlib with padding bits: round trip', $in, $z->build());
$in = data('stored.zlib');
$in[2] = "\xf9"; // BFINAL:1 BTYPE:0 padding:11111
check('build stored.zlib with padding bits: gzuncompress', 'hello', gzuncompress($in));
$z = new IO_Zlib();
$z->parse($in);
check('build stored.zlib with padding bits: round trip', $in, $z->build());
// bytes after ADLER32, or 1-3 bytes without ADLER32, are not parsed and not built
$z = new IO_Zlib();
$z->parse(data('stored.zlib')."\x00");
check('build: bytes after ADLER32 dropped', data('stored.zlib'), $z->build());
$z = new IO_Zlib();
$z->parse(data('no_adler.zlib')."\x01\x02");
check('build: bytes without ADLER32 dropped', data('no_adler.zlib'), $z->build());
// edit then build: LEN/NLEN follow the Data, ADLER32 stays as set
$z = parsed('multi.zlib');
$z->deflate->compressed_data[0]['Data'] = 'ABCDE';
$z->deflate->compressed_data[1]['Data'][0]['Value'] = ord('D');
$out = $z->build();
check('edit multi: LEN/NLEN recomputed', "\x00\x05\x00\xfa\xffABCDE", substr($out, 2, 10));
check('edit multi: dynamic block and ADLER32 unchanged', substr(data('multi.zlib'), 12), substr($out, 15));
check('edit multi: gzinflate', 'ABCDEDabbbb', gzinflate(substr($out, 2, -4)));
$z->adler32 = $z->adler32('ABCDEDabbbb');
check('edit multi: gzuncompress after setting adler32', 'ABCDEDabbbb', gzuncompress($z->build()));
$z = parsed('stored3.zlib');
$z->deflate->compressed_data[1]['Data'] = 'xyz';
$z->adler32 = $z->adler32('abcxyzde');
check('edit stored3: empty block filled', 'abcxyzde', gzuncompress($z->build()));
// what the parsed tables cannot encode
function buildError($z) {
    try {
        $z->build();
        return 'no exception';
    } catch (Exception $e) {
        return $e->getMessage();
    }
}
$z = parsed('dynamic.zlib');
$z->deflate->compressed_data[0]['Data'][0]['Value'] = ord('z');
check('build: literal without a code', 'build: no Huffman code for literal(122)', buildError($z));
$z = parsed('fixed.zlib');
$z->deflate->compressed_data[0]['Data'][7]['LengthExtend'] = 2;
check('build: LengthExtend out of range', 'build: LengthExtend(2) out of range for Length(11)', buildError($z));
$z = parsed('fixed.zlib');
$z->deflate->compressed_data[0]['Data'][7]['Distance'] = 6;
check('build: Distance not a code base', 'build: Distance(6) is not a distance code base', buildError($z));
$z = parsed('fixed.zlib');
array_pop($z->deflate->compressed_data[0]['Data']);
check('build: no end of block', 'build: no end of block code', buildError($z));
$z = parsed('stored.zlib');
$z->deflate->compressed_data[0]['Data'] = str_repeat('a', 65536);
check('build: stored block too long', 'build: stored block Data length(65536) > 65535', buildError($z));
$z = new IO_Zlib();
check('build: not parsed', 'build: not parsed', buildError($z));

/*
 * sample/zlibrebuild.php
 */
foreach ($valid as $file) {
    list($status, $stdout, $stderr) = runPHP(array('sample/zlibrebuild.php', '-f', "tests/data/$file"), '');
    check("zlibrebuild $file: exit status", 0, $status);
    check("zlibrebuild $file: no warnings", '', $stderr);
    check("zlibrebuild $file: output", true, $stdout === data($file));
}
list($status, $stdout, $stderr) = runPHP(array('sample/zlibrebuild.php', '-f', '-'), data('multi.zlib'));
check('zlibrebuild -f - (stdin): output', true, $stdout === data('multi.zlib'));
list($status, $stdout, $stderr) = runPHP(array('sample/zlibrebuild.php'), '');
check('zlibrebuild no -f: exit status', 1, $status);
check('zlibrebuild no -f: usage', 0, strpos($stderr, 'Usage: php zlibrebuild.php -f <'));
list($status, $stdout, $stderr) = runPHP(array('sample/zlibrebuild.php', '-f', $root.'/no/such/file'), '');
check('zlibrebuild no file: exit status', 1, $status);
list($status, $stdout, $stderr) = runPHP(array('sample/zlibrebuild.php', '-f', 'tests/data/btype3.zlib'), '');
check('zlibrebuild btype3: exit status', 1, $status);
check('zlibrebuild btype3: message', "Error BTYPE(3)\n", $stderr);
check('zlibrebuild btype3: no output', '', $stdout);

$raw = new IO_Zlib_Deflate();
$raw->inflate(gzdeflate('one'));
check('inflate another stream', 'two', $raw->inflate(gzdeflate('two')));
$embedded = 'prefix'.gzdeflate('three');
$raw->parse($embedded, 6);
check('inflate parsed offset', 'three', $raw->inflate($embedded));
$z = new IO_Zlib();
$z->parse(data('fdict.zlib'));
$z->parse(data('stored.zlib'));
check('parse clears DICTID', null, $z->dictid);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
