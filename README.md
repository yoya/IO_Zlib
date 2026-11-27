IO_Zlib
=======

Zlib フォーマットの分解ルーチンです。inflate(伸長)は普通に動作しますが、deflate(圧縮)は btype:0(=無圧縮)しか対応していません。

## License
MIT License

## IO_Bit の利用箇所

Deflate ブロックのビットフィールドを `getUIBitsLSB()` で読み取ります。
Composer を使わずに実行する場合は、各ライブラリを置いたディレクトリを PHP の `include_path` に含めてください。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
