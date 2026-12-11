<?php

namespace Charchy\Send\Laravel;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Http\ApiClient;

/**
 * `POST /v1/images` — host an image on files.charchy.krd for `<img src>` in
 * your emails. PNG, JPEG, GIF or WebP, up to 2 MB, 200 per workspace. Needs
 * a key with full permission.
 *
 * Not retried after a network error or `5xx`: an upload has no idempotency
 * key, so a repeat could store a second copy.
 *
 * @phpstan-type Image array{id: string, url: string, content_type: string, size: int}
 */
class Images
{
    public function __construct(private readonly ApiClient $api) {}

    /**
     * @return Image
     *
     * @throws CharchySendException
     */
    public function upload(string $path, ?string $filename = null): array
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw CharchySendException::invalidInput('path', "{$path} is not a readable file.");
        }

        return $this->uploadContents($contents, $filename ?? basename($path));
    }

    /**
     * @return Image
     *
     * @throws CharchySendException
     */
    public function uploadContents(string $contents, string $filename): array
    {
        /** @var Image */
        return $this->api->request(
            'POST',
            '/images',
            file: ['name' => 'file', 'contents' => $contents, 'filename' => $filename],
            repeatable: false,
        );
    }
}
