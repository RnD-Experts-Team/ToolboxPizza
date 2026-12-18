<?php

namespace App\Services\Courses\Transcoding;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The transcoding server's HTTP API (videotranscoding.rdexperts.tech), every
 * call with the X-API-Key header:
 *
 *   POST {url}/api/transcode  {video_id, video_url, callback_url, qualities[]}
 *        2xx → accepted; the callback follows. The server keeps every
 *        (project, video_id) it has ever seen and answers 409 for a repeat,
 *        whatever became of it - so each request uses a new video_id.
 *        422 → it will never accept this request.
 *   GET  {url}/api/download/{project_key}/{video_id}/{quality}
 *
 * The callback it POSTs back is unsigned: {project_key, video_id, status
 * ("completed" | "failed"), download_urls, error}. Only status and error are
 * read; the download links are always built here (downloadUrl()).
 */
class TranscodingClient
{
    private const REQUEST_TIMEOUT_SECONDS = 30;

    /** One quality; the job has an hour in all (DownloadCourseVideoQualitiesJob). */
    private const DOWNLOAD_TIMEOUT_SECONDS = 1200;

    /** Transcoding is on when the server's address and key are both set. */
    public function configured(): bool
    {
        return $this->url() !== '' && (string) config('toolbox.courses.transcoding.api_key') !== '';
    }

    /**
     * @param  array{video_id: string, video_url: string, callback_url: string, qualities: array<int, string>}  $payload
     *
     * @throws RuntimeException the server refused or was unreachable; the code is the HTTP status (0 = unreachable)
     */
    public function request(array $payload): void
    {
        $response = $this->http()
            ->acceptJson()
            ->timeout(self::REQUEST_TIMEOUT_SECONDS)
            ->post($this->url().'/api/transcode', $payload);

        if (! $response->successful()) {
            throw new RuntimeException(
                'The transcoding server answered '.$response->status().': '.mb_substr($response->body(), 0, 300),
                $response->status(),
            );
        }
    }

    /** The URL the server serves a finished quality at. */
    public function downloadUrl(string $token, string $quality): string
    {
        return $this->url().'/api/download/'.rawurlencode($this->projectKey()).'/'.rawurlencode($token).'/'.rawurlencode($quality);
    }

    /**
     * Streams one finished quality to $sinkPath.
     *
     * @throws RuntimeException
     */
    public function download(string $url, string $sinkPath): void
    {
        $response = $this->http()
            ->timeout(self::DOWNLOAD_TIMEOUT_SECONDS)
            ->withOptions(['sink' => $sinkPath])
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException('Download answered '.$response->status(), $response->status());
        }
    }

    private function projectKey(): string
    {
        return (string) config('toolbox.courses.transcoding.project_key');
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders(['X-API-Key' => (string) config('toolbox.courses.transcoding.api_key')]);
    }

    private function url(): string
    {
        return rtrim((string) config('toolbox.courses.transcoding.url'), '/');
    }
}
