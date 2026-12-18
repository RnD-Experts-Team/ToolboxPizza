<?php

namespace App\Services\Courses\Transcoding;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The transcoding server's HTTP API - the same server, and the same calls, the
 * old courses system used (VpsApiClient there):
 *
 *   POST {url}/api/transcode                         header X-API-Key
 *        {video_id, video_url, callback_url, qualities[]}
 *        2xx          → accepted; the callback follows
 *        409 + status:"completed" → this (project, video_id) was already done:
 *                       the files are ready, and no callback will come
 *   GET  {url}/api/download/{project_key}/{video_id}/{quality}   header X-API-Key
 *
 * The callback the server POSTs back: {project_key, video_id, status
 * ("completed" | "failed"), download_urls: {quality: url}, error}.
 */
class TranscodingClient
{
    public const ACCEPTED = 'accepted';

    public const ALREADY_DONE = 'already_done';

    /**
     * @param  array{video_id: string, video_url: string, callback_url: string, qualities: array<int, string>}  $payload
     * @return string self::ACCEPTED | self::ALREADY_DONE
     *
     * @throws RuntimeException the server refused or could not be reached (the job retries)
     */
    public function request(array $payload): string
    {
        $cfg = $this->config();
        if ($cfg['url'] === '') {
            throw new RuntimeException('TOOLBOX_TRANSCODING_URL is not set.');
        }

        $response = Http::withHeaders(['X-API-Key' => $cfg['api_key']])
            ->acceptJson()
            ->timeout((int) $cfg['request_timeout_seconds'])
            ->post($cfg['url'].'/api/transcode', $payload);

        if ($response->status() === 409 && $response->json('status') === 'completed') {
            return self::ALREADY_DONE;
        }

        if (! $response->successful()) {
            throw new RuntimeException('The transcoding server answered '.$response->status().': '.mb_substr($response->body(), 0, 300));
        }

        return self::ACCEPTED;
    }

    /** The URL the server serves a finished quality at. */
    public function downloadUrl(string $token, string $quality): string
    {
        $cfg = $this->config();

        return $cfg['url'].'/api/download/'.rawurlencode($cfg['project_key']).'/'.rawurlencode($token).'/'.rawurlencode($quality);
    }

    /**
     * Only URLs on the transcoding server itself are ever fetched (with our API
     * key): a callback cannot make this app download from anywhere else.
     */
    public function isServerUrl(string $url): bool
    {
        $server = parse_url($this->config()['url']);
        $given = parse_url($url);

        if (! is_array($server) || ! is_array($given) || empty($given['host'])) {
            return false;
        }

        return strtolower($given['scheme'] ?? '') === strtolower($server['scheme'] ?? '')
            && strtolower($given['host']) === strtolower($server['host'] ?? '')
            && ($given['port'] ?? null) === ($server['port'] ?? null);
    }

    /**
     * Streams one finished quality to $sinkPath.
     *
     * @throws RuntimeException
     */
    public function download(string $url, string $sinkPath): void
    {
        $cfg = $this->config();

        $response = Http::withHeaders(['X-API-Key' => $cfg['api_key']])
            ->timeout((int) $cfg['download_timeout_seconds'])
            ->withOptions(['sink' => $sinkPath])
            ->get($url);

        if (! $response->successful()) {
            throw new RuntimeException('Download answered '.$response->status());
        }
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return (array) config('toolbox.courses.transcoding');
    }
}
