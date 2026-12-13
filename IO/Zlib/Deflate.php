<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
}

/*
 * BTYPE:2 Custom Huffma 用 クラス (BTYPE:1 は今の所ベタに処理)
 */

class IO_Zlib_HuffmanReader_Custom {
    var $_huffman_table_rev;
    var $_hclen_min;
    var $_hclen_max;
    function __construct($hclen_list) {
        ; // ハフマン符号長からテーブルを復元して逆引きテーブルを作成する
        if (! is_array($hclen_list)) {
            throw new Exception("huffman_table_from_hclen(hclen_list=$hclen_list)");
        }
        $hclen_list_len = count($hclen_list);
        if (count(array_diff($hclen_list, array(0))) === 0) {
            // no code (ex. no distance code when the data is all literals)
            $this->_huffman_table_rev = array();
            $this->_hclen_min = 0;
            $this->_hclen_max = 0;
            return ;
        }
        $hclen_min = min(array_diff($hclen_list, array(0)));
        $hclen_max = max($hclen_list);
        if ($hclen_min > $hclen_max) {
            throw new Exception("huffman_table_from_hclen: hclen_min($hclen_min) > hclen_max($hclen_max)");
        }
        $huffman_table_rev = array();
        $hcode = 0;
        for ($i = $hclen_min ; $i <= $hclen_max ; $i++) {
            $huffman_table_rev[$i] = array();
            for ($j = 0 ; $j < $hclen_list_len; $j++) {
                if ($hclen_list[$j] == $i) {
                    $huffman_table_rev[$i][$hcode] = $j;
                    $hcode ++;
                }
            }
            $hcode *= 2;
        }
        $this->_huffman_table_rev = $huffman_table_rev;
        $huffman_table_rev_keys = array_keys($huffman_table_rev);
        $this->_hclen_min = $hclen_min;
        $this->_hclen_max = $hclen_max;
    }
    /*
     * 逆引きテーブルを参照して符号に対応する元データ(literal/length)を返す
     */
    function getValue(&$reader) {
        if (count($this->_huffman_table_rev) === 0) {
            throw new Exception("Illegal Huffman Code");
        }
        $hcode = 0;
        for ($i = 0 ; $i < $this->_hclen_min ; $i++) {
            $hcode = ($hcode << 1) | $reader->getUIBitLSB();
        }
        foreach (range($this->_hclen_min, $this->_hclen_max) as $hclen) {
            $hccode_table = $this->_huffman_table_rev[$hclen];
            if (isset($hccode_table[$hcode])) {
                return $hccode_table[$hcode];
            }
            $hcode = ($hcode << 1) | $reader->getUIBitLSB();
        }
        throw new Exception("Illegal Huffman Code");
    }
}

class IO_Zlib_Deflate {
    var $compressed_data = null;
    // kept by parse() for dump -h and build(), indexed like compressed_data:
    // the block's bit range, padding bits of stored blocks, and the code
    // length code lengths and run-length coded code lengths of dynamic blocks
    var $_blocks = null;
    var $_deflatedata = null;
    var $_final_padding = 0;      // bits after the last block (value)
    var $_final_padding_bits = 0; // (count)
    // fixed huffman table (length, distance)
    static $lzss_length_table = array(
        3, 4, 5, 6, 7, 8, 9, 10, 11, 13,
        15, 17, 19, 23, 27, 31, 35, 43, 51, 59,
        67, 83, 99,
        115, 131, 163, 195, 227, 258
        );
    static $lzss_distance_table = array(
        1, 2, 3, 4, 5, 7, 9, 13 ,17 ,25,
        33, 49, 65, 97, 129, 193, 257, 385, 513, 769,
        1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577
        );
    function parse($deflatedata, $offset) {
        $reader = new IO_Bit();
        $reader->input($deflatedata);
        $reader->setOffset($offset, 0);
        $this->_deflatedata = $deflatedata;
        $this->compressed_data = null;
        $this->_blocks = array();
        /*
         * compression data block
         */
        $compressed_data = array();
        while (true) {
            $block = array();
            list ($block_start_byte, $block_start_bit) = $reader->getOffset();
            $block_info = array();
            $bfinal = $reader->getUIBitLSB();
            $btype = $reader->getUIBitsLSB(2);
            $block['(BFINAL)'] = $bfinal;
            $block['BTYPE'] = $btype;
            switch ($btype) {
            case 0: // no compression data
                list ($dummy, $bit_offset) = $reader->getOffset();
                $padding_bits = ($bit_offset > 0) ? (8 - $bit_offset) : 0;
                $block_info['_padding'] = $reader->getUIBitsLSB($padding_bits);
                $block_info['_padding_bits'] = $padding_bits;
                $len = $reader->getUI16LE();
                $block['LEN'] = $len;
                $block['NLEN'] = $reader->getUI16LE(); // 1's complement of LEN
                $block['Data'] = $reader->getData($len);
                break;
            case 1: // compressed with fixed Huffman codes;
                $data = array();
                while (true) {
                    list ($start_byte, $start_bit) = $reader->getOffset();
                    $hcode = 0;
                    // ハフマン符号をリテラル/距離符号に変換
                    for ($i = 0 ; $i < 7 ; $i++) {
                        $hcode = ($hcode << 1) | $reader->getUIBitLSB();
                    }
                    if ($hcode <= 0x17) { // End of Code or Length Code
                        $lit_or_len = $hcode + 256;
                    } else {
                        $hcode = ($hcode << 1) | $reader->getUIBitLSB();
                        if ($hcode <= 0xBF) { // Literal Code
                            $lit_or_len = $hcode - 0x30;
                        } else if ($hcode <= 0xC7) { // Length Code
                            $lit_or_len = $hcode - 0xC0 + 280;
                        } else {
                            $hcode = ($hcode << 1) | $reader->getUIBitLSB();
                            $lit_or_len = $hcode - 0x190 + 144;
                        }
                    }
                    // リテラル/距離符号を解釈して保存
                    if ($lit_or_len < 256) {
                        list ($next_byte, $next_bit) = $reader->getOffset();
                        $bit_length = 8 * ($next_byte - $start_byte) + $next_bit - $start_bit;
                        $data []= array('Value' => $lit_or_len,
                                        '_byte_offset' => $start_byte,
                                        '_bit_offset' => $start_bit,
                                        '_bit_length' => $bit_length);
                    } else if ($lit_or_len > 256) {
                        if ($lit_or_len >= 286) {
                            throw new Exception("length_value=$lit_or_len");
                        }
                        $lzss_length = self::$lzss_length_table[$lit_or_len - 257];
                        if ((264 < $lit_or_len) && ($lit_or_len < 285)) {
                            $lzss_length_extend_bits = floor(($lit_or_len - 261) / 4);
                            $lzss_length_extend = $reader->getUIBitsLSB($lzss_length_extend_bits);
                        } else { // 257-264, 285 => 0
                            $lzss_length_extend = 0;
                        }
                        $lzss_distance_value = 0;
                        for ($i = 0 ; $i < 5 ; $i++) {
                            $lzss_distance_value =  ($lzss_distance_value << 1) | $reader->getUIBitLSB();
                        }
                        if ($lzss_distance_value >= 30) {
                            throw new Exception("distance_value=$lzss_distance_value");
                        }
                        $lzss_distance = self::$lzss_distance_table[$lzss_distance_value];
                        if ($lzss_distance_value < 4) {
                            $lzss_distance_extend = 0;
                        } else {
                            $lzss_distance_extend_bits = floor(($lzss_distance_value - 2) / 2);
                            $lzss_distance_extend = $reader->getUIBitsLSB($lzss_distance_extend_bits);
                        }
                        list ($next_byte, $next_bit) = $reader->getOffset();
                        $bit_length = 8 * ($next_byte - $start_byte) + $next_bit - $start_bit;
                        $data []= array('Length' => $lzss_length,
                                        'LengthExtend' => $lzss_length_extend,
                                        'Distance' => $lzss_distance,
                                        'DistanceExtend' => $lzss_distance_extend,
                                        '_byte_offset' => $start_byte,
                                        '_bit_offset' => $start_bit,
                                        '_bit_length' => $bit_length);
                    } else { // 256: End of Code
                        list ($next_byte, $next_bit) = $reader->getOffset();
                        $bit_length = 8 * ($next_byte - $start_byte) + $next_bit - $start_bit;
                        $data []= array('_byte_offset' => $start_byte,
                                        '_bit_offset' => $start_bit,
                                        '_bit_length' => $bit_length);
                        break;
                    }
                } // while end
                $block['Data'] = $data;
                break;
            case 2: // compressed with dynamic Huffman codes

                //  まず、ハフマン符号化されたハフマンテーブルを復元する
                $hlit  = $reader->getUIBitsLSB(5) + 257;
                $hdist = $reader->getUIBitsLSB(5) + 1;
                $hclen = $reader->getUIBitsLSB(4) + 4;
                $block['HLIT'] = $hlit;
                $block['HDIST'] = $hdist;
                $block['HCLEN'] = $hclen;
                // ハフマンテーブルのハフマン符号長を読み取る (phase 1)
                $hclen_order = array(16, 17, 18,
                                     0,  8, 7,  9, 6, 10, 5, 11,
                                     4, 12, 3, 13, 2, 14, 1, 15);
                $hclen_list = array_fill(0, 19, 0);
                $block_info['_hclen_list'] = array();
                for ($i = 0 ; $i < $hclen ; $i++) {
                    $len = $reader->getUIBitsLSB(3);
                    $hclen_list[$hclen_order[$i]] = $len;
                    $block_info['_hclen_list'][] = $len; // in the read order
                }
//                $block['HCLEN_LIST'] = $hclen_list;
                // ハフマン符号長からハフマン符号テーブルを生成する。(phase1)
                $huffman_reader_custom19 = new IO_Zlib_HuffmanReader_Custom($hclen_list);

                /*
                 * ハフマンテーブルのハフマン符号長を読み取る (phase 2)
                 */
                $lit_and_dist_len_list = array();
                $lit_and_dist_count = $hlit + $hdist;
                $block_info['_code_lengths'] = array(); // (symbol, extra bits value)
                for ($i = 0 ; $i < $lit_and_dist_count ; $i++) {
                    $lit_or_len = $huffman_reader_custom19->getValue($reader);
                    $extra = 0;
                    switch ($lit_or_len) {
                    default: // 1-15
                        $literal = $lit_or_len;
                        $lit_and_dist_len_list [] = $literal;
                        break;
                    case 16:
                        $extra = $reader->getUIBitsLSB(2);
                        $length = $extra + 3;
                        for ($j = 0 ; $j < $length; $j++) {
                            $lit_and_dist_len_list [] = $literal;
                        }
                        $i += $length - 1;
                        break;
                    case 17:
                        $extra = $reader->getUIBitsLSB(3);
                        $length = $extra + 3;
                        for ($j = 0 ; $j < $length; $j++) {
                            $lit_and_dist_len_list [] = 0;
                        }
                        $literal = 0; // 16 repeats the previous length
                        $i += $length - 1;
                        break;
                    case 18:
                        $extra = $reader->getUIBitsLSB(7);
                        $length = $extra + 11;
                        for ($j = 0 ; $j < $length; $j++) {
                            $lit_and_dist_len_list [] = 0;
                        }
                        $literal = 0; // 16 repeats the previous length
                        $i += $length - 1;
                        break;
                    }
                    $block_info['_code_lengths'][] = array($lit_or_len, $extra);
                }
                unset($literal); // 後のブロックで誤って使われないように
                
                /*
                 * ハフマン符号長からハフマン符号テーブルを生成する。(phase2)
                 * (リテラルと距離を別々に処理)
                 */
                $lit_len_list  = array_slice($lit_and_dist_len_list, 0, $hlit);
                $dist_len_list = array_slice($lit_and_dist_len_list, $hlit);

                $huffman_reader_custom_lit = new IO_Zlib_HuffmanReader_Custom($lit_len_list);
                $huffman_reader_custom_dist = new IO_Zlib_HuffmanReader_Custom($dist_len_list);
                
                /*
                 * ここまでで、ハフマン符号テーブルの復元終わり。
                 * ここからが、実際のデータのデコード処理
                 */
                $data = array();
                while (true) {
                    list ($start_byte, $start_bit) = $reader->getOffset();
                    $lit_or_len = $huffman_reader_custom_lit->getValue($reader);
                    list ($next_byte, $next_bit) = $reader->getOffset();
                    $bit_length = 8 * ($next_byte - $start_byte) + $next_bit - $start_bit;
                    if ($lit_or_len < 256) { // literal
                        $data []= array('Value' => $lit_or_len,
                                        '_byte_offset' => $start_byte,
                                        '_bit_offset' => $start_bit,
                                        '_bit_length' => $bit_length);
                    } else if ($lit_or_len > 256) { // length
                        if ($lit_or_len >= 286) {
                            throw new Exception("length_value=$lit_or_len");
                        }
                        $lzss_length = self::$lzss_length_table[$lit_or_len - 257];                        
                        if ((264 < $lit_or_len) && ($lit_or_len < 285)) {
                            $lzss_length_extend_bits = floor(($lit_or_len - 261) / 4);
                            $lzss_length_extend = $reader->getUIBitsLSB($lzss_length_extend_bits);
                        } else { // 257-264, 285 => 0
                            $lzss_length_extend = 0;
                        }
                        $lzss_distance_value = $huffman_reader_custom_dist->getValue($reader);
                        if ($lzss_distance_value >= 30) {
                            throw new Exception("distance_value=$lzss_distance_value");
                        }
                        $lzss_distance = self::$lzss_distance_table[$lzss_distance_value];
                        if ($lzss_distance_value < 4) {
                            $lzss_distance_extend = 0;
                        } else {
                            $lzss_distance_extend_bits = floor(($lzss_distance_value - 2) / 2);
                            $lzss_distance_extend = $reader->getUIBitsLSB($lzss_distance_extend_bits);
                        }
                        list ($next_byte, $next_bit) = $reader->getOffset();
                        $bit_length = 8 * ($next_byte - $start_byte) + $next_bit - $start_bit;
                        $data []= array('Length' => $lzss_length,
                                        'LengthExtend' => $lzss_length_extend,
                                        'Distance' => $lzss_distance,
                                        'DistanceExtend' => $lzss_distance_extend,
                                        '_byte_offset' => $start_byte,
                                        '_bit_offset' => $start_bit,
                                        '_bit_length' => $bit_length);
                    } else { // 256:End
                        list ($next_byte, $next_bit) = $reader->getOffset();
                        $bit_length = 8 * ($next_byte - $start_byte) + $next_bit - $start_bit;
                        $data []= array('_byte_offset' => $start_byte,
                                        '_bit_offset' => $start_bit,
                                        '_bit_length' => $bit_length);
                        break;
                    }
                } // while end
                $block['Data'] = $data;
                break;
            default: // = 3
                throw new Exception("Error BTYPE($btype)");
                break;
            }
            $compressed_data [] = $block;
            list ($next_byte, $next_bit) = $reader->getOffset();
            $block_info['_byte_offset'] = $block_start_byte;
            $block_info['_bit_offset'] = $block_start_bit;
            $block_info['_bit_length'] = 8 * ($next_byte - $block_start_byte) + $next_bit - $block_start_bit;
            $this->_blocks [] = $block_info;
            if ($bfinal == 1) { // BFINAL
                break;
            }
        }
        $this->compressed_data = $compressed_data;
        list ($dummy, $bit_offset) = $reader->getOffset();
        $this->_final_padding_bits = ($bit_offset > 0) ? (8 - $bit_offset) : 0;
        $this->_final_padding = $reader->getUIBitsLSB($this->_final_padding_bits);
        $reader->byteAlign(); // XXX
        list ($last_offset, $dummy) = $reader->getOffset();
        return $last_offset - $offset; // deflate length
    }

    function dump($opts = array()) {
        $hexdump = (empty($opts['hexdump']) === false);
        if ($hexdump) {
            $bitio = new IO_Bit();
            $bitio->input($this->_deflatedata);
        }
        /*
         *  compression data block
         */
        $orig_offset = 0;
        foreach ($this->compressed_data as $block_idx => $block) {
            $btype = $block['BTYPE'];
            echo "(BFINAL)={$block['(BFINAL)']} BTYPE:$btype\n";
            switch ($btype)  {
            case 0: // uncomress
                printf("[%06x] LEN:%d NLEN:%d Data:%s\n",
                $orig_offset, $block['LEN'], $block['NLEN'], $block['Data']);
		$orig_offset += $block['LEN'];
                break;
            case 1: // fixed huffman
            case 2: // dynamic huffman
                if ($btype == 2) {
                    echo "HLIT:{$block['HLIT']} HDIST:{$block['HDIST']} HCLEN:{$block['HCLEN']}\n";
                }
                foreach ($block['Data'] as $value) {
                    if (isset($value['Value'])) {
                        printf("[%06x] %02X(%c) (offset:0x%02x.%02x bitlen:%d)\n",
			       $orig_offset,
                               $value['Value'], $value['Value'],
                               $value['_byte_offset'], $value['_bit_offset'],
                               $value['_bit_length']);
		       $orig_offset += 1;
                    } else if (isset($value['Length'])) {
                        printf("[%06x] Length:%d LengthExtend:%d Distance:%d DistanceExtend:%d (offset:0x%02x.%02x bitlen:%d)\n",
			       $orig_offset,
                               $value['Length'],$value['LengthExtend'],
                               $value['Distance'], $value['DistanceExtend'],
                               $value['_byte_offset'], $value['_bit_offset'],
                               $value['_bit_length']);
			       $orig_offset += $value['Length'] + $value['LengthExtend'];

                    } else { // Maybe Terminate Value
                        printf("(Terminate) (offset:0x%02x.%02x bitlen:%d)\n",
                               $value['_byte_offset'], $value['_bit_offset'],
                               $value['_bit_length']);
                    }
                }
                break;
            }
            if ($hexdump) { // the bytes the block's bits are in
                $info = $this->_blocks[$block_idx];
                $end_bit = 8 * $info['_byte_offset'] + $info['_bit_offset'] + $info['_bit_length'];
                $bitio->hexdump($info['_byte_offset'], (int) ceil($end_bit / 8) - $info['_byte_offset']);
            }
        }
    }

    /*
     * build method: re-encode the parsed blocks bit for bit.
     * The codes in compressed_data are written back with the parsed Huffman
     * tables (fixed, or rebuilt from the parsed code lengths); the data is
     * not compressed again. LEN/NLEN of stored blocks follow the Data.
     */
    function build($opts = array()) {
        if (is_null($this->compressed_data)) {
            throw new Exception("build: not parsed");
        }
        $writer = new IO_Bit();
        foreach ($this->compressed_data as $block_idx => $block) {
            $info = isset($this->_blocks[$block_idx]) ? $this->_blocks[$block_idx] : array();
            $btype = $block['BTYPE'];
            $writer->putUIBitLSB($block['(BFINAL)']);
            $writer->putUIBitsLSB($btype, 2);
            switch ($btype) {
            case 0: // no compression data
                list ($dummy, $bit_offset) = $writer->getOffset();
                $padding_bits = ($bit_offset > 0) ? (8 - $bit_offset) : 0;
                if (isset($info['_padding_bits']) && ($info['_padding_bits'] === $padding_bits)) {
                    $writer->putUIBitsLSB($info['_padding'], $padding_bits);
                } else {
                    $writer->putUIBitsLSB(0, $padding_bits);
                }
                $len = strlen($block['Data']);
                if ($len > 65535) {
                    throw new Exception("build: stored block Data length($len) > 65535");
                }
                $writer->putUI16LE($len);
                if (isset($block['LEN']) && isset($block['NLEN']) && ($block['LEN'] === $len)) {
                    $writer->putUI16LE($block['NLEN']);
                } else {
                    $writer->putUI16LE(0xffff & ~$len);
                }
                $writer->putData($block['Data']);
                break;
            case 1: // fixed Huffman codes
                $lit_codes = array();
                for ($i = 0 ; $i < 288 ; $i++) {
                    if ($i < 144) {
                        $lit_codes[$i] = array(0x30 + $i, 8);
                    } else if ($i < 256) {
                        $lit_codes[$i] = array(0x190 + $i - 144, 9);
                    } else if ($i < 280) {
                        $lit_codes[$i] = array($i - 256, 7);
                    } else {
                        $lit_codes[$i] = array(0xC0 + $i - 280, 8);
                    }
                }
                $dist_codes = array();
                for ($i = 0 ; $i < 30 ; $i++) {
                    $dist_codes[$i] = array($i, 5);
                }
                $this->_buildCodes($writer, $block['Data'], $lit_codes, $dist_codes);
                break;
            case 2: // dynamic Huffman codes
                if (! isset($info['_hclen_list']) || ! isset($info['_code_lengths'])) {
                    throw new Exception("build: no parsed code lengths for dynamic block($block_idx)");
                }
                $hclen_list = $info['_hclen_list'];
                if (count($hclen_list) !== $block['HCLEN']) {
                    throw new Exception("build: HCLEN({$block['HCLEN']}) != code length code count(".count($hclen_list).")");
                }
                $writer->putUIBitsLSB($block['HLIT'] - 257, 5);
                $writer->putUIBitsLSB($block['HDIST'] - 1, 5);
                $writer->putUIBitsLSB($block['HCLEN'] - 4, 4);
                $hclen_order = array(16, 17, 18,
                                     0,  8, 7,  9, 6, 10, 5, 11,
                                     4, 12, 3, 13, 2, 14, 1, 15);
                $cl_len_list = array_fill(0, 19, 0);
                foreach ($hclen_list as $i => $len) {
                    $writer->putUIBitsLSB($len, 3);
                    $cl_len_list[$hclen_order[$i]] = $len;
                }
                $cl_codes = self::_huffmanCodes($cl_len_list);
                // the run-length coded code lengths as parsed
                $lit_and_dist_len_list = array();
                $prev = null;
                foreach ($info['_code_lengths'] as $sym_extra) {
                    list ($sym, $extra) = $sym_extra;
                    self::_putHuffmanCode($writer, $cl_codes, $sym, 'code length');
                    switch ($sym) {
                    default: // 0-15
                        $lit_and_dist_len_list [] = $prev = $sym;
                        break;
                    case 16:
                        if (is_null($prev)) {
                            throw new Exception("build: code length 16 without a previous length");
                        }
                        $writer->putUIBitsLSB($extra, 2);
                        $lit_and_dist_len_list = array_merge($lit_and_dist_len_list, array_fill(0, $extra + 3, $prev));
                        break;
                    case 17:
                        $writer->putUIBitsLSB($extra, 3);
                        $lit_and_dist_len_list = array_merge($lit_and_dist_len_list, array_fill(0, $extra + 3, 0));
                        $prev = 0;
                        break;
                    case 18:
                        $writer->putUIBitsLSB($extra, 7);
                        $lit_and_dist_len_list = array_merge($lit_and_dist_len_list, array_fill(0, $extra + 11, 0));
                        $prev = 0;
                        break;
                    }
                }
                $lit_codes = self::_huffmanCodes(array_slice($lit_and_dist_len_list, 0, $block['HLIT']));
                $dist_codes = self::_huffmanCodes(array_slice($lit_and_dist_len_list, $block['HLIT']));
                $this->_buildCodes($writer, $block['Data'], $lit_codes, $dist_codes);
                break;
            default:
                throw new Exception("build: Error BTYPE($btype)");
            }
        }
        list ($dummy, $bit_offset) = $writer->getOffset();
        $padding_bits = ($bit_offset > 0) ? (8 - $bit_offset) : 0;
        if ($this->_final_padding_bits === $padding_bits) {
            $writer->putUIBitsLSB($this->_final_padding, $padding_bits);
        } else {
            $writer->putUIBitsLSB(0, $padding_bits);
        }
        return $writer->output();
    }

    // canonical Huffman codes (symbol => array(code, bit length)) from the
    // code lengths, assigned like IO_Zlib_HuffmanReader_Custom
    static function _huffmanCodes($len_list) {
        $codes = array();
        $nonzero = array_diff($len_list, array(0));
        if (count($nonzero) === 0) {
            return $codes;
        }
        $hcode = 0;
        for ($len = min($nonzero) ; $len <= max($nonzero) ; $len++) {
            foreach ($len_list as $sym => $l) {
                if ($l == $len) {
                    $codes[$sym] = array($hcode, $len);
                    $hcode++;
                }
            }
            $hcode *= 2;
        }
        return $codes;
    }

    // a Huffman code is written from its MSB
    static function _putHuffmanCode($writer, $codes, $sym, $what) {
        if (! isset($codes[$sym])) {
            throw new Exception("build: no Huffman code for $what($sym)");
        }
        list ($code, $len) = $codes[$sym];
        for ($i = $len - 1 ; $i >= 0 ; $i--) {
            $writer->putUIBitLSB(($code >> $i) & 1);
        }
    }

    function _buildCodes($writer, $data, $lit_codes, $dist_codes) {
        foreach ($data as $value) {
            if (isset($value['Value'])) {
                self::_putHuffmanCode($writer, $lit_codes, $value['Value'], 'literal');
            } else if (isset($value['Length'])) {
                $len_idx = array_search($value['Length'], self::$lzss_length_table, true);
                if ($len_idx === false) {
                    throw new Exception("build: Length({$value['Length']}) is not a length code base");
                }
                $sym = 257 + $len_idx;
                $bits = ((264 < $sym) && ($sym < 285)) ? (int) floor(($sym - 261) / 4) : 0;
                if (($value['LengthExtend'] < 0) || ($value['LengthExtend'] >= (1 << $bits))) {
                    throw new Exception("build: LengthExtend({$value['LengthExtend']}) out of range for Length({$value['Length']})");
                }
                self::_putHuffmanCode($writer, $lit_codes, $sym, 'length');
                $writer->putUIBitsLSB($value['LengthExtend'], $bits);
                $dist_sym = array_search($value['Distance'], self::$lzss_distance_table, true);
                if ($dist_sym === false) {
                    throw new Exception("build: Distance({$value['Distance']}) is not a distance code base");
                }
                $bits = ($dist_sym < 4) ? 0 : (int) floor(($dist_sym - 2) / 2);
                if (($value['DistanceExtend'] < 0) || ($value['DistanceExtend'] >= (1 << $bits))) {
                    throw new Exception("build: DistanceExtend({$value['DistanceExtend']}) out of range for Distance({$value['Distance']})");
                }
                self::_putHuffmanCode($writer, $dist_codes, $dist_sym, 'distance');
                $writer->putUIBitsLSB($value['DistanceExtend'], $bits);
            } else { // End of Block
                self::_putHuffmanCode($writer, $lit_codes, 256, 'end of block');
                return;
            }
        }
        throw new Exception("build: no end of block code");
    }

    /*
     * uncompress method
     */
    function inflate($zipdata) {
        if (is_null($this->compressed_data) || ($zipdata !== $this->_deflatedata)) {
            $this->parse($zipdata, 0);
        }
        $data = '';
        foreach ($this->compressed_data as $block) {
            switch ($block['BTYPE']) {
            case 0: // uncompress
                $data .= $block['Data'];
                break;
            case 1: // fixed huffman
            case 2: // dynamic huffman
                foreach ($block['Data'] as $value) {
                    if (isset($value['Value'])) {
                        $data .= chr($value['Value']);
                    } else if (isset($value['Length'])) {
                        $lzss_length = $value['Length'] + $value['LengthExtend'];
                        $lzss_distance = $value['Distance'] + $value['DistanceExtend'];
                        $data_len = strlen($data);
                        if ($data_len < $lzss_distance) {
                            throw new Exception("data_len:$data_len < distance:$lzss_distance({$value['Distance']}+{$value['DistanceExtend']})");
                        }
                        $start_pos = $data_len - $lzss_distance;
                        $end_pos = $start_pos  + $lzss_length - 1;
                        for ($i = $start_pos ; $i <= $end_pos ; $i++) { 
                            $data .= $data[$i];
                        }
                    } else {
		        break; // Terminate
                    }
                }
                break;
            }
        }
        return $data;
    }

    /*
     * compress method
     * type:0(no compression) only
     */
    function deflate($data) {
        $cursol = 0;
        $deflatedata = '';
        $data_len = strlen($data);
        do { // at least one block, even for empty data
            $len = ($data_len < 65535)?$data_len:65535;
            $nlen = ~$len;
            $bfinal = ($len === $data_len)?"\x01":"\x00"; // BTYPE:0
            $deflatedata .= $bfinal.pack('v', $len).pack('v', $nlen);
            $deflatedata .= substr($data, $cursol, $len);
            $data_len -= $len;
            $cursol += $len;
        } while ($data_len > 0);
        return $deflatedata;
    }
}
