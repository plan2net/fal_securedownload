<?php

declare(strict_types=1);

namespace BeechIt\FalSecuredownload\Tests\Unit;

use BeechIt\FalSecuredownload\EventListener\PageContentPreviewRenderingEventListener;
use TYPO3\CMS\Backend\View\Event\PageContentPreviewRenderingEvent;
use TYPO3\CMS\Backend\View\PageLayoutContext;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Domain\RawRecord;
use TYPO3\CMS\Core\Domain\RecordInterface;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PageContentPreviewTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    public function testStorageAndFolderAreRenderedAsText(): void
    {
        $cache = $this->createStub(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $manager = $this->createStub(CacheManager::class);
        $manager->method('getCache')->willReturn($cache);
        GeneralUtility::setSingletonInstance(CacheManager::class, $manager);
        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getName')->willReturn('Archive <2026> & media');
        $repository = $this->createStub(StorageRepository::class);
        $repository->method('findByUid')->willReturn($storage);

        $xml = '<T3FlexForms><data><sheet index="sDEF"><language index="lDEF">'
            . '<field index="settings.storage"><value index="vDEF">6</value></field>'
            . '<field index="settings.folder"><value index="vDEF">/a/&lt;draft&gt;/</value></field>'
            . '</language></sheet></data></T3FlexForms>';
        $raw = $this->createStub(RawRecord::class);
        $raw->method('get')->willReturn($xml);
        $record = $this->createStub(RecordInterface::class);
        $record->method('getRawRecord')->willReturn($raw);
        $event = new PageContentPreviewRenderingEvent('tt_content', 'falsecuredownload_filetree', $record, $this->createStub(PageLayoutContext::class));
        $listener = new class($repository) extends PageContentPreviewRenderingEventListener {
            #[\Override]
            protected function sL(string $key): string
            {
                return $key;
            }
        };
        $listener($event);
        self::assertStringContainsString('Archive &lt;2026&gt; &amp; media', $event->getPreviewContent());
        self::assertStringContainsString('/a/&lt;draft&gt;/', $event->getPreviewContent());
    }
}
