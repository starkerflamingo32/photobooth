<?php

declare(strict_types=1);

namespace Photobooth\Booth\Upload;

/**
 * A WebDAV connection the booth refuses before sending anything: an address that is not https://, or
 * a redirect to one (FSD NFR-15.14). Logged as a WARNING naming the cause; the photo flow goes on.
 */
final class InsecureWebdav extends \RuntimeException
{
}
