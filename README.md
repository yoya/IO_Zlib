IO_Zlib
=======

English version: [README.en.md](README.en.md)

Zlib フォーマットの分解ルーチンです。inflate(伸長)は普通に動作しますが、deflate(圧縮)は btype:0(=無圧縮)しか対応していません。
zlib ヘッダと deflate ブロックを読み (parse)、ハフマン符号を解いたリテラルや長さ・距離の列をダンプし (dump)、元のデータに戻します (inflate)。
IO_Bit が必要です。利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_zlib
```

(Packagist にはまだ登録していません。登録までは、IO_Bit と IO_Zlib を置いたディレクトリを include_path に含めて使って下さい。)

サンプルは、Composer で入れたプロジェクトのトップで動かして下さい (IO_Bit をカレントディレクトリの `vendor/autoload.php` から読みます)。

# Usage

- zlibdump.php (構造のダンプ。ファイル名に `-` を渡すと標準入力から読みます)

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
(omit)
(Terminate) (offset:0x0e.01 bitlen:7)
ADLER32:1377699584
```

`[ ]` は元のデータでの位置 (16 進)、`offset` はその符号が置かれている zlib データ中のバイト位置とビット位置です。

- zlibinflate.php (伸長して標準出力へ)

```
% php vendor/yoya/io_zlib/sample/zlibinflate.php test.zlib
hello, hello, hello!
```

- zlibdeflate.php (無圧縮の zlib データを標準出力へ)

```
% php vendor/yoya/io_zlib/sample/zlibdeflate.php test.txt > test.zlib
```

- PHP から使う

```php
<?php
require 'vendor/autoload.php';

$zlib = new IO_Zlib();
$data = $zlib->inflate(gzcompress('hello, hello, hello!')); // "hello, hello, hello!"
$zdata = $zlib->deflate($data); // gzuncompress() で戻せる zlib データ (無圧縮)

$deflate = new IO_Zlib_Deflate(); // zlib ヘッダの無い deflate データ (gzdeflate() の形)
$data = $deflate->inflate(gzdeflate('hello')); // "hello"
```

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_Zlib` | zlib データ全体 (RFC 1950)。`parse()`, `dump()`, `inflate()`, `deflate()`, `adler32()` |
| `IO_Zlib_Deflate` | deflate データ (RFC 1951)。`parse()`, `dump()`, `inflate()`, `deflate()` |
| `IO_Zlib_HuffmanReader_Custom` | 符号長の列からハフマン表を作り、符号を読む (BTYPE:2 用) |
| `IO_Bit` (別パッケージ) | バイト・ビット単位の読み込み |

- `IO_Zlib::parse($zlibdata, $offset = 0)` は、`cmf`, `flg`, `dictid` (FDICT のときだけ), `deflate` (`IO_Zlib_Deflate`), `adler32` (末尾に 4 バイト無ければ null) のプロパティに結果を入れます。
- `IO_Zlib_Deflate::parse($deflatedata, $offset)` はブロックを `compressed_data` 配列に読み、deflate データの長さ (バイト) を返します。各ブロックは `(BFINAL)`, `BTYPE` と、次のものを持ちます。
  - BTYPE:0 (無圧縮) は `LEN`, `NLEN`, `Data` (文字列)
  - BTYPE:1 (固定ハフマン)、BTYPE:2 (動的ハフマン) は `Data` (符号の配列)。BTYPE:2 は `HLIT`, `HDIST`, `HCLEN` も持ちます
  - 符号は、リテラルなら `Value`、長さと距離なら `Length`, `LengthExtend`, `Distance`, `DistanceExtend` (実際の長さと距離はそれぞれの和)、ブロックの終わりはどちらも持ちません。すべて `_byte_offset`, `_bit_offset`, `_bit_length` を持ちます。
- `inflate()` は `compressed_data` から元のデータを組み立てます。`IO_Zlib_Deflate::inflate()` は、まだ parse していなければ渡されたデータを先頭から parse します。
- `deflate()` は、データを 65535 バイトずつの無圧縮ブロック (BTYPE:0) にします。`IO_Zlib::deflate()` は zlib ヘッダ (`78 01`) と ADLER32 を付けます。
- CM が 8 (deflate) でない、BTYPE が 3、ハフマン符号が表に無い、長さや距離の符号が範囲外、距離がそれまでのデータより長いとき、Exception を投げます。データが途中で切れているときは IO_Bit_Exception です。サンプルはメッセージを STDERR に出し、終了コード 1 で終わります。

# 既知の制限

- deflate (圧縮) は無圧縮ブロックしか作りません。出力は入力より大きくなります。
- ADLER32、FCHECK、NLEN は読むだけで検査しません。
- プリセット辞書 (FDICT) は DICTID を読むだけです。辞書を参照するデータの inflate は Exception になります。
- gzip 形式 (RFC 1952) のヘッダは読めません。ヘッダの無い deflate データは `IO_Zlib_Deflate` で扱えます。
- 符号を 1 つずつ配列に持つので、メモリを多く使います (元のデータ 1 バイトにつき数百バイト程度)。
- `IO_Zlib_Deflate` は一度 parse すると、`inflate()` に別のデータを渡しても最初に parse したデータを返します。データごとに new して下さい。
- dump は、リテラルの文字を制御文字も含めてそのまま表示します。

# Test

```
% php -d include_path=.:../IO_Bit tests/run.php
```

IO_Bit は `vendor/` (composer install した場合) か include_path から読みます。PHP の zlib 関数 (gzcompress など) と結果を突き合わせます。

# Reference

- RFC 1950 ZLIB Compressed Data Format Specification https://www.rfc-editor.org/rfc/rfc1950
- RFC 1951 DEFLATE Compressed Data Format Specification https://www.rfc-editor.org/rfc/rfc1951

# More detail

- https://github.com/yoya/IO_Zlib/wiki

## IO_Bit の利用箇所

Deflate ブロックのビットフィールドを `getUIBitsLSB()` で読み取ります。
Composer を使わずに実行する場合は、各ライブラリを置いたディレクトリを PHP の `include_path` に含めてください。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
