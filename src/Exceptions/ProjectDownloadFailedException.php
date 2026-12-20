<?php

namespace Kazaminosuke\ModManager\Exceptions;

use Exception;
use Kazaminosuke\ModManager\Support\ProjectArchive;

final class ProjectDownloadFailedException extends Exception
{
    public readonly ?string $downloadUrl;

    public function __construct(string $url, Exception $previous)
    {
        $this->downloadUrl = ProjectArchive::isSafeHttpsDownloadUrl($url) ? $url : null;
        parent::__construct('Wings could not download the selected file.', previous: $previous);
    }
}
