<?php

namespace App\Support\Url;

/**
 * Write filter that stops a download once the stored (already decompressed) body grows
 * beyond the limit. The parameter is a state object: limit, written, exceeded.
 */
final class SizeLimitFilter extends \php_user_filter
{
    public const NAME = 'prism.size_limit';

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            $this->params->written += $bucket->datalen;

            if ($this->params->written > $this->params->limit) {
                $this->params->exceeded = true;

                return PSFS_ERR_FATAL;
            }

            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
