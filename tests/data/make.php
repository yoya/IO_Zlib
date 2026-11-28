<?php
/*
 * generate synthetic zlib / deflate test data for tests/run.php
 * usage: php tests/data/make.php
 *
 * The streams are written bit by bit from RFC 1950 / RFC 1951
 * (no zlib library, no IO_Zlib), so they are an independent reference.
 */

$dir = dirname(__FILE__);

// LSB first bit writer (RFC 1951 3.1.1)
class W {
    var $bits = array();
    function bits($value, $width) { // header fields and extra bits: LSB first
        for ($i = 0; $i < $width; $i++) {
            $this->bits[] = ($value >> $i) & 1;
        }
        return $this;
    }
    function code($code, $width) {  // Huffman codes: MSB first
        for ($i = $width - 1; $i >= 0; $i--) {
            $this->bits[] = ($code >> $i) & 1;
        }
        return $this;
    }
    function align() {
        while (count($this->bits) % 8) {
            $this->bits[] = 0;
        }
        return $this;
    }
    function bytes($str) {          // byte aligned raw bytes
        $this->align();
        for ($i = 0; $i < strlen($str); $i++) {
            $this->bits(ord($str[$i]), 8);
        }
        return $this;
    }
    // fixed Huffman literal/length symbol (RFC 1951 3.2.6)
    function fixed($sym) {
        if ($sym < 144)      { return $this->code(0x30 + $sym, 8); }
        if ($sym < 256)      { return $this->code(0x190 + $sym - 144, 9); }
        if ($sym < 280)      { return $this->code($sym - 256, 7); }
        return $this->code(0xc0 + $sym - 280, 8);
    }
    function stored($bfinal, $str) {
        $this->bits($bfinal, 1)->bits(0, 2)->align();
        return $this->bytes(pack('vv', strlen($str), ~strlen($str) & 0xffff).$str);
    }
    function data() {
        $this->align();
        $s = '';
        foreach (array_chunk($this->bits, 8) as $byte) {
            $v = 0;
            foreach ($byte as $i => $b) { $v |= $b << $i; }
            $s .= chr($v);
        }
        return $s;
    }
}

function zlib($deflate, $orig, $cmf = 0x78, $flg = 0x01, $dictid = null) {
    $s = chr($cmf).chr($flg);
    if (! is_null($dictid)) { $s .= pack('N', $dictid); }
    return $s.$deflate.pack('N', hexdec(hash('adler32', $orig)));
}

// fixed block: "hello, hello, hello!" + bytes 0x90 0xff (9 bit literals)
//   "hello, " literals, length 12 (code 265 + extra 1) distance 7 (code 5 + extra 0)
function fixedHello($bfinal) {
    $w = new W();
    $w->bits($bfinal, 1)->bits(1, 2);
    foreach (str_split('hello, ') as $c) { $w->fixed(ord($c)); }
    $w->fixed(265)->bits(1, 1);      // length 11 + 1
    $w->code(5, 5)->bits(0, 1);      // distance 7 + 0
    $w->fixed(ord('!'))->fixed(0x90)->fixed(0xff);
    $w->fixed(256);                  // End of Block
    return $w;
}
$hello = "hello, hello, hello!\x90\xff";

// fixed block: 'a' + length 258 (code 285) distance 1 + length 3 (code 257) distance 1
$w = new W();
$w->bits(1, 1)->bits(1, 2)->fixed(ord('a'));
$w->fixed(285)->code(0, 5)->fixed(257)->code(0, 5)->fixed(256);
$run = $w->data();

// dynamic block (RFC 1951 3.2.7): "ab" + length 3 distance 1 => "abbbb"
//   literal/length codes: 'a' 00, 'b' 01, 256 10, 257 11 (all length 2)
//   distance code 0: length 1
//   code length codes: 18 => 0 (len 1), 1 => 10, 2 => 11 (len 2)
function dynamic($w, $bfinal) {
    $w->bits($bfinal, 1)->bits(2, 2);
    $w->bits(258 - 257, 5)->bits(1 - 1, 5)->bits(18 - 4, 4); // HLIT HDIST HCLEN
    // order: 16 17 18 0 8 7 9 6 10 5 11 4 12 3 13 2 14 1
    foreach (array(0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 2, 0, 2) as $len) {
        $w->bits($len, 3);
    }
    $w->code(0, 1)->bits(97 - 11, 7);   // 18: 97 zeros (0-96)
    $w->code(3, 2)->code(3, 2);         // 'a', 'b': length 2
    $w->code(0, 1)->bits(138 - 11, 7);  // 18: 138 zeros (99-236)
    $w->code(0, 1)->bits(19 - 11, 7);   // 18: 19 zeros (237-255)
    $w->code(3, 2)->code(3, 2);         // 256, 257: length 2
    $w->code(2, 2);                     // distance 0: length 1
    $w->code(0, 2)->code(1, 2);         // 'a' 'b'
    $w->code(3, 2)->code(0, 1);         // length 3, distance 1
    $w->code(2, 2);                     // End of Block
    return $w;
}

// stored (not final) "AB" + fixed (not final) "C" + dynamic (final) "abbbb"
$w = new W();
$w->stored(0, 'AB');
$w->bits(0, 1)->bits(1, 2)->fixed(ord('C'))->fixed(256);
dynamic($w, 1);
$multi = $w->data();

// distance 2 with only 1 byte of output
$w = new W();
$w->bits(1, 1)->bits(1, 2)->fixed(ord('A'))->fixed(257)->code(1, 5)->fixed(256);
$far = $w->data();

$w = new W();
$w->stored(1, 'hello');
$stored = $w->data();
$w = new W();
$w->stored(0, 'abc')->stored(0, '')->stored(1, 'de');
$stored3 = $w->data();
$w = new W();
$btype3 = $w->bits(1, 1)->bits(3, 2)->data();
$fixed = fixedHello(1)->data();
$dyn = dynamic(new W(), 1)->data();

$files = array(
    // stored block, same bytes as IO_Zlib::deflate("hello")
    'stored.zlib'     => zlib($stored, 'hello'),
    'stored3.zlib'    => zlib($stored3, 'abcde'),    // 3 stored blocks, one empty
    'fixed.zlib'      => zlib($fixed, $hello, 0x78, 0x9c),
    'fixed_run.zlib'  => zlib($run, str_repeat('a', 262), 0x78, 0xda),
    'dynamic.zlib'    => zlib($dyn, 'abbbb'),
    'multi.zlib'      => zlib($multi, 'ABCabbbb'),
    // FDICT=1 with DICTID 0x12345678 (FLG 0x20: (0x78 * 256 + 0x20) % 31 == 0)
    'fdict.zlib'      => zlib($stored, 'hello', 0x78, 0x20, 0x12345678),
    'no_adler.zlib'   => "\x78\x01".$stored,
    'fixed.deflate'   => $fixed,                     // raw deflate, no zlib header
    // broken input
    'truncated.zlib'  => substr(zlib($fixed, $hello, 0x78, 0x9c), 0, 8),
    'truncated_stored.zlib' => substr(zlib($stored, 'hello'), 0, 9),
    'btype3.zlib'     => zlib($btype3, ''),
    'cm15.zlib'       => "\x7f\x01".$stored,
    'far_distance.zlib' => zlib($far, ''),
    'empty.zlib'      => '',
    // plain text for sample/zlibdeflate.php
    'hello.txt'       => "hello, hello, hello!\n",
);

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
