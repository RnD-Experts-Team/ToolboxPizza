<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a local file honouring the browser's Range header, streaming the
 * requested bytes in small pieces with a flush() after each.
 *
 * Taken from new-courses (app/Http/Controllers/Concerns/StreamsRangedFiles),
 * where plain response()->file() did not push bytes progressively on the
 * hosting stack and playback waited for the whole file. Two gaps fixed here:
 *
 *  - a suffix range ("bytes=-500": the last 500 bytes) crashed the original;
 *  - an unsatisfiable range (start past the end) now answers 416 with
 *    "Content-Range: bytes * /size" instead of streaming nothing.
 *
 * Multi-range requests ("bytes=0-1,5-9") are served as their first range;
 * browsers' media players never send them.
 */
trait StreamsRangedFiles
{
    protected function streamWithRangeSupport(
        Request $request,
        string $fullPath,
        string $mimeType,
        int $size,
        array $extraHeaders = [],
    ): StreamedResponse|Response {
        $headers = $extraHeaders + [
            'Content-Type' => $mimeType,
            'Accept-Ranges' => 'bytes',
        ];

        $start = 0;
        $end = $size - 1;
        $status = 200;

        $range = (string) $request->header('Range', '');
        if ($range !== '') {
            $parsed = $this->parseRange($range, $size);

            if ($parsed === null) {
                return response('', 416, $headers + ['Content-Range' => "bytes */{$size}"]);
            }

            [$start, $end] = $parsed;
            $status = 206;
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        $headers['Content-Length'] = $size === 0 ? 0 : $end - $start + 1;

        return response()->stream(function () use ($fullPath, $start, $end, $size) {
            if ($size === 0) {
                return;
            }

            $handle = fopen($fullPath, 'rb');
            if ($handle === false) {
                return;
            }

            fseek($handle, $start);
            $remaining = $end - $start + 1;

            while ($remaining > 0 && ! feof($handle)) {
                $buffer = fread($handle, min(8192, $remaining));
                if ($buffer === false || $buffer === '') {
                    break;
                }

                echo $buffer;
                $remaining -= strlen($buffer);
                flush();
            }

            fclose($handle);
        }, $status, $headers);
    }

    /**
     * "bytes=a-b", "bytes=a-" or "bytes=-n" → [start, end], clamped to the file.
     * Null when the range cannot be satisfied or is not a byte range at all.
     *
     * @return array{0: int, 1: int}|null
     */
    private function parseRange(string $header, int $size): ?array
    {
        if ($size === 0 || ! preg_match('/^bytes=\s*(\d*)\s*-\s*(\d*)/i', trim($header), $m)) {
            return null;
        }

        [$first, $last] = [$m[1], $m[2]];

        if ($first === '' && $last === '') {
            return null;
        }

        if ($first === '') {
            // Suffix: the last N bytes.
            $length = min((int) $last, $size);

            return $length > 0 ? [$size - $length, $size - 1] : null;
        }

        $start = (int) $first;
        $end = $last === '' ? $size - 1 : min((int) $last, $size - 1);

        return ($start < $size && $start <= $end) ? [$start, $end] : null;
    }
}
