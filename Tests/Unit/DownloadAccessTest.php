<?php

declare(strict_types=1);

namespace BeechIt\FalSecuredownload\Tests\Unit;

use BeechIt\FalSecuredownload\Controller\BePublicUrlController;
use BeechIt\FalSecuredownload\EventListener\ModifyFileDumpEventListener;
use BeechIt\FalSecuredownload\Events\BeforeFileDumpEvent;
use BeechIt\FalSecuredownload\Security\CheckPermissions;
use BeechIt\FalSecuredownload\Service\Utility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Crypto\HashAlgo;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ResponseFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\LinkHandling\LinkService;
use TYPO3\CMS\Core\Resource\Event\ModifyFileDumpEvent;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\ProcessedFileRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DownloadAccessTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    public static function deniedVisitors(): array
    {
        return [
            'anonymous visitor' => [null, [], false, 'Authentication required!'],
            'authenticated visitor in another group' => [17, [9], false, 'No access!'],
            'processed image inherits its original folder restriction' => [17, [9], true, 'No access!'],
        ];
    }

    #[DataProvider('deniedVisitors')]
    public function testProtectedFolderDeniesFrontendDownload(?int $uid, array $groups, bool $isProcessed, string $reason): void
    {
        unset($GLOBALS['BE_USER']);
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function (object $event): object {
            self::assertNotInstanceOf(BeforeFileDumpEvent::class, $event);

            return $event;
        });
        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('isPublic')->willReturn(false);
        $folder = $this->createStub(Folder::class);
        $folder->method('getStorage')->willReturn($storage);
        $folder->method('getParentFolder')->willReturn($folder);
        $utility = $this->createStub(Utility::class);
        $utility->method('getFolderRecord')->willReturn(['fe_groups' => '4']);
        GeneralUtility::setSingletonInstance(Utility::class, $utility);
        GeneralUtility::setSingletonInstance(CheckPermissions::class, new CheckPermissions($dispatcher));
        $file = $this->createStub(File::class);
        $file->method('getStorage')->willReturn($storage);
        $file->method('getParentFolder')->willReturn($folder);

        $requestedFile = $file;
        if ($isProcessed) {
            $requestedFile = $this->createMock(ProcessedFile::class);
            $requestedFile->expects(self::once())->method('getOriginalFile')->willReturn($file);
            $requestedFile->expects(self::never())->method('getStorage');
        }

        $user = $this->createStub(FrontendUserAuthentication::class);
        $user->user = null === $uid ? null : ['uid' => $uid];
        $user->groupData['uid'] = $groups;
        $listener = new class($dispatcher, $this->createStub(ConnectionPool::class), $this->createStub(LinkService::class)) extends ModifyFileDumpEventListener {
            public function setFrontendUser(FrontendUserAuthentication $user): void
            {
                $this->feUser = $user;
            }

            // Capture the denial without terminating PHPUnit's worker process.
            #[\Override]
            protected function exitScript(string $message, int $httpCode = 403): never
            {
                throw new \DomainException($message, $httpCode);
            }
        };
        $listener->setFrontendUser($user);
        $this->expectException(\DomainException::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage($reason);
        $listener(new ModifyFileDumpEvent($requestedFile, new ServerRequest()));
    }

    public static function backendFiles(): array
    {
        return [
            'denied original file' => ['f', false],
            'denied processed image' => ['p', false],
            'allowed original file' => ['f', true],
            'allowed processed image' => ['p', true],
        ];
    }

    #[DataProvider('backendFiles')]
    public function testSignedBackendDownloadChecksOriginalAndStreamsRequestedFile(string $type, bool $allowRead): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] = 'test-key';
        $hash = new HashService();
        $params = ['eID' => 'dumpFile', 't' => $type, $type => 42];
        $params['fal_token'] = $hash->hmac(implode('|', $params), 'BeResourceStorageDumpFile', HashAlgo::SHA3_256);
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest())->withQueryParams($params);

        $original = $this->createStub(File::class);
        $storage = $this->createMock(ResourceStorage::class);
        $original->method('getStorage')->willReturn($storage);
        $storage->expects(self::once())->method('checkFileActionPermission')
            ->with('read', self::identicalTo($original))->willReturn($allowRead);
        $resources = $this->createStub(ResourceFactory::class);
        $processedFiles = $this->createStub(ProcessedFileRepository::class);
        $requestedFile = $original;
        if ('p' === $type) {
            $processed = $this->createStub(ProcessedFile::class);
            $processed->method('getOriginalFile')->willReturn($original);
            $processed->method('getStorage')->willReturn($storage);
            $requestedFile = $processed;
            $processedFiles->method('findByUid')->willReturn($processed);
        } else {
            $resources->method('getFileObject')->willReturn($original);
        }
        $controller = new BePublicUrlController($resources, new ResponseFactory(), $processedFiles, $hash);
        if (!$allowRead) {
            $storage->expects(self::never())->method('streamFile');
            self::assertSame(403, $controller->dumpFile()->getStatusCode());

            return;
        }

        $response = (new ResponseFactory())->createResponse();
        $storage->expects(self::once())->method('streamFile')
            ->with(self::identicalTo($requestedFile))->willReturn($response);
        self::assertSame($response, $controller->dumpFile());
    }
}
