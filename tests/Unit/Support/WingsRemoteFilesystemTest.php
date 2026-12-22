<?php

namespace Kazaminosuke\ModManager\Tests\Unit\Support;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Kazaminosuke\ModManager\Support\WingsRemoteFilesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WingsRemoteFilesystemTest extends TestCase
{
    public function test_the_first_install_can_check_an_uncreated_mods_directory(): void
    {
        $server = new Server();
        $repository = $this->repository($server, 'mods', 404, 'The requested directory was not found on the server.');

        self::assertNull((new WingsRemoteFilesystem())->findListedFile($repository, $server, 'mods', 'first-mod.jar'));
    }

    /** @return array<string, array{string, int, string}> */
    public static function listingFailures(): array
    {
        return [
            'server missing' => ['mods', 404, 'The requested server was not found.'],
            'forbidden' => ['mods', 403, 'Forbidden.'],
            'server root missing' => ['', 404, 'The requested directory was not found on the server.'],
        ];
    }

    #[DataProvider('listingFailures')]
    public function test_other_listing_failures_prevent_the_install(string $directory, int $status, string $message): void
    {
        $server = new Server();
        $repository = $this->repository($server, $directory === '' ? '/' : $directory, $status, $message);

        $this->expectException(RequestException::class);
        (new WingsRemoteFilesystem())->findListedFile($repository, $server, $directory, 'first-mod.jar');
    }

    #[TestWith([200])]
    #[TestWith([206])]
    #[TestWith([503])]
    public function test_archive_prefix_requires_a_full_file_response_and_closes_body(int $status): void
    {
        $server = new Server();
        $server->forceFill(['uuid' => 'server-test']);
        $body = fopen('php://temp', 'r+');
        self::assertIsResource($body);
        fwrite($body, "PK\x03\x04ordinary archive");
        rewind($body);
        $http = (new Factory())->fake([
            'wings.example/api/servers/server-test/files/contents*' => Factory::response($body, $status),
        ]);
        $repository = $this->createMock(DaemonFileRepository::class);
        $repository->expects(self::once())->method('setServer')->with($server)->willReturnSelf();
        $repository->expects(self::once())->method('getHttpClient')->willReturn($http->baseUrl('https://wings.example'));

        $prefix = null;
        $failure = null;
        try {
            $prefix = (new WingsRemoteFilesystem())->readPrefix($repository, $server, 'mods', 'example.jar');
        } catch (RequestException|\RuntimeException $error) {
            $failure = $error;
        }

        if ($status === 200) {
            self::assertNull($failure);
            self::assertSame("PK\x03\x04", $prefix);
        } elseif ($status === 503) {
            self::assertInstanceOf(RequestException::class, $failure);
            self::assertSame($status, $failure->response->status());
        } else {
            self::assertInstanceOf(\RuntimeException::class, $failure);
            self::assertStringContainsString('HTTP 206', $failure->getMessage());
        }
        self::assertFalse(is_resource($body));
    }

    #[TestWith([200, '[]', null, true])]
    #[TestWith([200, '{}', null, false])]
    #[TestWith([404, '[]', null, false])]
    #[TestWith([200, '[{"name":"EXAMPLE.jar"}]', null, false])]
    #[TestWith([200, '[]', '.previous', false])]
    #[TestWith([200, '[{"name":".previous","file":true,"symlink":false}]', '.previous', true])]
    #[TestWith([200, '[{"name":".previous","file":true,"symlink":true}]', '.previous', false])]
    public function test_absence_requires_a_valid_success_listing_and_expected_backup(int $status, string $body, ?string $backup, bool $absent): void
    {
        $server = new Server();
        $server->forceFill(['uuid' => 'server-test']);
        $http = (new Factory())->fake([
            'wings.example/api/servers/server-test/files/list-directory?directory=mods' => Factory::response($body, $status),
        ]);
        $http->preventStrayRequests();
        $repo = $this->createMock(DaemonFileRepository::class);
        $repo->expects(self::once())->method('setServer')->with($server)->willReturnSelf();
        $repo->expects(self::once())->method('getHttpClient')->willReturn($http->baseUrl('https://wings.example'));

        self::assertSame($absent, (new WingsRemoteFilesystem())->confirmsExactAbsence($repo, $server, 'mods', 'example.jar', $backup));
    }

    private function repository(Server $server, string $path, int $status, string $message): DaemonFileRepository
    {
        $response = new Response(new PsrResponse($status, ['Content-Type' => 'application/json'], json_encode(['error' => $message], JSON_THROW_ON_ERROR)));
        $repository = $this->createMock(DaemonFileRepository::class);
        $repository->expects(self::once())->method('setServer')->with($server)->willReturnSelf();
        $repository->expects(self::once())->method('getDirectory')->with($path)->willThrowException(new RequestException($response));

        return $repository;
    }
}
