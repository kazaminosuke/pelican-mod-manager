<?php

namespace Kazaminosuke\ModManager\Tests\Support;

use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;

final class InstalledDirectoryTransport
{
    public static function fromListings(DaemonFileRepository $repository): PendingRequest
    {
        $http = new Factory();
        $http->preventStrayRequests();
        $http->fake([
            'https://wings.invalid/api/servers/*/files/list-directory?*' => static function (Request $request) use ($repository) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return Factory::response($repository->getDirectory($query['directory']));
            },
        ]);

        return $http->baseUrl('https://wings.invalid');
    }
}
