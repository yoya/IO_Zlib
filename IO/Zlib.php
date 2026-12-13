<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
    require_once 'IO/Zlib/Deflate.php';
}

define ('MOD_ADLER', 65521);

class IO_Zlib {
    var $cmf;
    var $flg;
    var $dictid = null;
    var $deflate = null;
    var $adler32 = null;
    // kept by parse() for dump -h
    var $_zlibdata = null;
    var $_header_offset = null;
    var $_adler32_offset = null;
    // fixed huffman table (length, distance)
    function parse($zipdata, $offset = 0) {
        $reader = new IO_Bit();
        $reader->input($zipdata);
        $reader->setOffset($offset, 0);
        $this->_zlibdata = $zipdata;
        $this->_header_offset = $offset;
        $this->_adler32_offset = null;
        $this->dictid = null;
        $this->deflate = null;
        /*
         * zlib header info
         */
        $this->cmf = $reader->getUI8();
        $cm = $this->cmf & 0x0f;
        if ($cm != 8) { // CM
            throw new Exception("unknown compression method=$cm");
        }
        $this->flg = $reader->getUI8();
        if ($this->flg & 0x20) {
            $this->dictid = $reader->getUI32BE();
        }
        /*
         * compression data block
         */
        $deflate = new IO_Zlib_Deflate();
        list($deflate_offset, $dummy) = $reader->getOffset();
        $deflate_length = $deflate->parse($zipdata, $deflate_offset);
        $this->deflate = $deflate;
        $reader->setOffset($deflate_offset + $deflate_length, 0);
        if ($reader->hasNextData(4)) { // XXX
            $this->_adler32_offset = $deflate_offset + $deflate_length;
            $this->adler32 = $reader->getUI32BE();
        } else {
            $this->adler32 = null;
        }
    }

    function dump($opts = array()) {
        $hexdump = (empty($opts['hexdump']) === false);
        if ($hexdump) {
            $bitio = new IO_Bit();
            $bitio->input($this->_zlibdata);
        }
        /*
         * zlib header info
         */
        $cinfo = $this->cmf >> 4;
        $cm = $this->cmf & 0x0f;
        $flevel = $this->flg >> 6;
        $fdict= ($this->flg >> 5) & 1;
        $fcheck = $this->flg & 0x1f;
        printf("CMF:%02X(CINFO=%d CM=%d) FLG:0x%02X(FLEVEL=%d FDICT=%d FCHECK=%d)\n", $this->cmf, $cinfo, $cm, $this->flg, $flevel, $fdict, $fcheck);
        if (! is_null($this->dictid)) {
            printf("DICTID=0x%08X\n", $this->dictid);
        }
        if ($hexdump) {
            $bitio->hexdump($this->_header_offset, is_null($this->dictid) ? 2 : 6);
        }
        /*
         *  compression data block
         */
        $this->deflate->dump($opts);
        echo "ADLER32:{$this->adler32}\n";
        if ($hexdump && (! is_null($this->_adler32_offset))) {
            $bitio->hexdump($this->_adler32_offset, 4);
        }
    }

    /*
     * build method: the zlib header, the deflate blocks re-encoded by
     * IO_Zlib_Deflate::build() (not compressed again) and ADLER32, as parsed.
     * ADLER32 is not recomputed (set adler32 after editing the data).
     */
    function build($opts = array()) {
        if (is_null($this->deflate)) {
            throw new Exception("build: not parsed");
        }
        $writer = new IO_Bit();
        $writer->putUI8($this->cmf);
        $writer->putUI8($this->flg);
        if ($this->flg & 0x20) {
            if (is_null($this->dictid)) {
                throw new Exception("build: FDICT is set but no DICTID");
            }
            $writer->putUI32BE($this->dictid);
        }
        $writer->putData($this->deflate->build($opts));
        if (! is_null($this->adler32)) {
            $writer->putUI32BE($this->adler32);
        }
        return $writer->output();
    }

    /*
     * uncompress method
     */
    function inflate($zipdata) {
        $this->parse($zipdata);        
        return $this->deflate->inflate($zipdata);
    }

    /*
     * compress method
     * type:0(no compression) only
     */
    function deflate($data) {
        $zlibheader = "\x78\x01";
        $deflate = new IO_Zlib_Deflate();
        $deflatedata = $deflate->deflate($data);
        return $zlibheader.$deflatedata.pack('N', self::adler32($data));
    }
    function adler32($data) {
        $a = 1;
        $b = 0;
        $data_length = strlen($data);
        for ($i = 0 ; $i < $data_length ; $i++) {
            $a = ($a + ord($data[$i])) % MOD_ADLER;
            $b  = ($b + $a) % MOD_ADLER;
        }
        return ($b << 16) | $a;
    }
}
