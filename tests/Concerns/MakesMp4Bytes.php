<?php

namespace Tests\Concerns;

/**
 * Bytes finfo recognises as video/mp4 (an `ftyp mp42` box), padded to any
 * size. Small enough to upload in tests, real enough for the type check.
 */
trait MakesMp4Bytes
{
    protected function mp4Bytes(int $size = 4096): string
    {
        $header = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";

        $body = '';
        for ($i = 0; strlen($header) + strlen($body) < $size; $i++) {
            $body .= chr($i % 251);
        }

        return substr($header.$body, 0, $size);
    }
}
