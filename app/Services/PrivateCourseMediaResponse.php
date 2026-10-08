<?php

namespace App\Services;

use App\Models\MediaAsset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateCourseMediaResponse
{
    public function respond(Request $request, MediaAsset $asset): Response
    {
        abort_unless($asset->storage_disk === 'private', 404);
        abort_unless(preg_match('#\Acourse-media/'.$asset->course_version_id.'/[0-9a-f-]{36}\.(?:jpg|png|webp|mp4|webm|vtt)\z#', $asset->storage_key) === 1, 404);
        $disk = Storage::disk('private');
        abort_unless($disk->exists($asset->storage_key), 404);

        $size = $disk->size($asset->storage_key);
        $range = $this->parseRange($request->header('Range'), $size);
        if ($range === false) {
            return response('', 416, $this->headers($asset, 0, [
                'Content-Range' => 'bytes */'.$size,
            ]));
        }

        [$start, $end] = $range ?? [0, $size - 1];
        $length = $end - $start + 1;
        $status = $range === null ? 200 : 206;
        $headers = $this->headers($asset, $length, $range === null ? [] : [
            'Content-Range' => "bytes {$start}-{$end}/{$size}",
        ]);
        if ($request->isMethod('HEAD')) {
            return response('', $status, $headers);
        }

        $path = $disk->path($asset->storage_key);

        return new StreamedResponse(function () use ($path, $start, $length): void {
            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Private Course media could not be opened.');
            }

            try {
                if ($start > 0) {
                    fseek($stream, $start);
                }
                $remaining = $length;
                while ($remaining > 0 && ! feof($stream)) {
                    $chunk = fread($stream, min(8192, $remaining));
                    if ($chunk === false) {
                        throw new RuntimeException('Private Course media could not be read.');
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }

    /** @return array{0: int, 1: int}|false|null */
    private function parseRange(?string $header, int $size): array|false|null
    {
        if ($header === null || $header === '') {
            return null;
        }
        if ($size <= 0 || preg_match('/\Abytes=(\d*)-(\d*)\z/', trim($header), $matches) !== 1) {
            return false;
        }

        if ($matches[1] === '' && $matches[2] === '') {
            return false;
        }
        if ($matches[1] === '') {
            $suffixLength = (int) $matches[2];
            if ($suffixLength <= 0) {
                return false;
            }

            return [max(0, $size - $suffixLength), $size - 1];
        }

        $start = (int) $matches[1];
        $end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
        if ($start >= $size || $start > $end) {
            return false;
        }

        return [$start, $end];
    }

    /** @param array<string, string> $extra */
    private function headers(MediaAsset $asset, int $length, array $extra): array
    {
        return [...[
            'Content-Type' => $asset->mime_type,
            'Content-Length' => (string) $length,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ], ...$extra];
    }
}
