<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

/** Read filter that passes data through unchanged and reports each chunk to a callback. */
class ProgressStreamFilter extends \php_user_filter {
    private const NAME = 'nddownloader_qbit.progress';

    /** @param resource $stream */
    public static function attach($stream, callable $onProgress): void {
        if (!in_array(self::NAME, stream_get_filters(), true)) {
            stream_filter_register(self::NAME, self::class);
        }
        stream_filter_append($stream, self::NAME, STREAM_FILTER_READ, $onProgress);
    }

    public function filter($in, $out, &$consumed, bool $closing): int {
        ($this->params)();
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}
