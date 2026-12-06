IO_Zlib
=======

Japanese version: [README.md](README.md)

A parser for the zlib format. inflate (decompression) works normally, but deflate (compression) supports only btype:0 (no compression).
It reads the zlib header and the deflate blocks (parse), dumps the literals and length/distance pairs decoded from the Huffman codes (dump), and restores the original data (inflate).
It requires IO_Bit. Not limited in use, free to copy and modify under the MIT license.
Please contact me if it does not work in your environment or if you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_zlib
```

Run the samples at the top of the project where you installed it with Composer (IO_Bit is loaded from `vendor/autoload.php` in the current directory).

# Usage

- zlibdump.php (dumps the structure; give `-` as the file name to read STDIN. The file can also be given with `-f <file>`, and `-h` adds a hexdump of the bytes of the zlib header, each block and ADLER32)

```
% php vendor/yoya/io_zlib/sample/zlibdump.php test.zlib
CMF:78(CINFO=7 CM=8) FLG:0x9C(FLEVEL=2 FDICT=0 FCHECK=28)
(BFINAL)=1 BTYPE:1
[000000] 68(h) (offset:0x02.03 bitlen:8)
[000001] 65(e) (offset:0x03.03 bitlen:8)
(omit)
[000007] 68(h) (offset:0x09.03 bitlen:8)
[000008] Length:11 LengthExtend:0 Distance:7 DistanceExtend:0 (offset:0x0a.03 bitlen:14)
[000013] 21(!) (offset:0x0c.01 bitlen:8)
(Terminate) (offset:0x0d.01 bitlen:7)
ADLER32:1260259062
```

`[ ]` is the position in the original data (hex). `offset` is the byte and bit position of the code in the zlib data.

- zlibinflate.php (decompresses to STDOUT)

```
% php vendor/yoya/io_zlib/sample/zlibinflate.php test.zlib
hello, hello, hello!
```

- zlibdeflate.php (writes uncompressed zlib data to STDOUT)

```
% php vendor/yoya/io_zlib/sample/zlibdeflate.php test.txt > test.zlib
```

- zlibrebuild.php (parses, builds again from the parsed structure and writes it to STDOUT; without edits the output equals the input)

```
% php vendor/yoya/io_zlib/sample/zlibrebuild.php -f test.zlib > test2.zlib
```

- Using it from PHP

```php
<?php
require 'vendor/autoload.php';

$zlib = new IO_Zlib();
$data = $zlib->inflate(gzcompress('hello, hello, hello!')); // "hello, hello, hello!"
$zdata = $zlib->deflate($data); // zlib data (uncompressed) that gzuncompress() can read

$zlib->parse(gzcompress('hello'));
$zdata = $zlib->build(); // writes the parsed structure again (the same bytes without edits)

$deflate = new IO_Zlib_Deflate(); // deflate data without a zlib header (as gzdeflate() makes)
$data = $deflate->inflate(gzdeflate('hello')); // "hello"
```

# Design

| Class | Role |
|---|---|
| `IO_Zlib` | The whole zlib data (RFC 1950). `parse()`, `dump()`, `build()`, `inflate()`, `deflate()`, `adler32()` |
| `IO_Zlib_Deflate` | Deflate data (RFC 1951). `parse()`, `dump()`, `build()`, `inflate()`, `deflate()` |
| `IO_Zlib_HuffmanReader_Custom` | Builds a Huffman table from code lengths and reads codes (for BTYPE:2) |
| `IO_Bit` (separate package) | Byte and bit level reading |

- `IO_Zlib::parse($zlibdata, $offset = 0)` stores the result in the properties `cmf`, `flg`, `dictid` (only with FDICT), `deflate` (an `IO_Zlib_Deflate`) and `adler32` (null when 4 bytes do not remain at the end).
- `IO_Zlib_Deflate::parse($deflatedata, $offset)` reads the blocks into the `compressed_data` array and returns the length of the deflate data in bytes. Each block has `(BFINAL)`, `BTYPE` and the following.
  - BTYPE:0 (no compression) has `LEN`, `NLEN` and `Data` (a string)
  - BTYPE:1 (fixed Huffman) and BTYPE:2 (dynamic Huffman) have `Data` (an array of codes). BTYPE:2 also has `HLIT`, `HDIST` and `HCLEN`
  - A literal code has `Value`, a length/distance pair has `Length`, `LengthExtend`, `Distance` and `DistanceExtend` (the actual length and distance are the sums), and the end of block has neither. All of them have `_byte_offset`, `_bit_offset` and `_bit_length`.
- `inflate()` builds the original data from `compressed_data`. `IO_Zlib_Deflate::inflate()` parses the given data from the start if nothing has been parsed yet.
- `dump($opts)` with `$opts['hexdump']` true prints a hexdump after the zlib header (CMF, FLG, DICTID), each block (all the bytes its bits are in, as blocks start and end at bit positions) and ADLER32.
- `build()` returns the parsed structure written again bit for bit. It does not compress the data again: the codes in `compressed_data` are re-encoded with the parsed Huffman tables (fixed, or rebuilt from the parsed code lengths). The header, BFINAL/BTYPE of each block, the padding bits before a stored block, HLIT/HDIST/HCLEN, the code length code lengths and the run-length coded code lengths of BTYPE:2, the final padding bits and ADLER32 are written as parsed. LEN of a stored block is the length of `Data`, and NLEN is recomputed only when LEN changed. Without edits the output equals the input (from `$offset` up to ADLER32). For this, parse keeps what it needs in `_blocks` of `IO_Zlib_Deflate` (indexed like `compressed_data`) and a few more properties.
- `deflate()` splits the data into uncompressed blocks (BTYPE:0) of up to 65535 bytes. `IO_Zlib::deflate()` adds the zlib header (`78 01`) and ADLER32.
- An Exception is thrown when CM is not 8 (deflate), BTYPE is 3, a Huffman code is not in the table, a length or distance code is out of range, or a distance goes back beyond the data so far. Truncated data gives an IO_Bit_Exception. The samples print the message to STDERR and exit with status 1.

# Known limitations

- deflate (compression) writes uncompressed blocks only. The output is larger than the input.
- ADLER32, FCHECK and NLEN are read but not checked.
- build does not compress again. A code the parsed tables do not have (such as a literal with code length 0 in BTYPE:2), an out of range value or a stored block over 65535 bytes throws an Exception. ADLER32 is not recomputed: set `adler32` after changing the data. Padding bits are written as 0 when an edit moved their bit position. Bytes after ADLER32 (or the 1 to 3 remaining bytes when ADLER32 is missing) are not read by parse, so build does not write them.
- For a preset dictionary (FDICT), only DICTID is read. Inflating data that refers to the dictionary throws an Exception.
- The gzip format (RFC 1952) header cannot be read. Deflate data without a header can be handled with `IO_Zlib_Deflate`.
- Every code is kept as an array entry, so it uses a lot of memory (a few hundred bytes per byte of original data).
- Once an `IO_Zlib_Deflate` has parsed data, `inflate()` returns that data even when given other data. Create a new object for each data.
- dump prints literal characters as they are, control characters included.

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit is loaded from `vendor/` (after composer install) or include_path. The results are compared with PHP's zlib functions (gzcompress and so on).

# Reference

- RFC 1950 ZLIB Compressed Data Format Specification https://www.rfc-editor.org/rfc/rfc1950
- RFC 1951 DEFLATE Compressed Data Format Specification https://www.rfc-editor.org/rfc/rfc1951

# More detail

- https://github.com/yoya/IO_Zlib/wiki
