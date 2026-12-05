<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Constants;
use OCA\CustomerCheck\Exception\ValidationException;
use OCA\CustomerCheck\Service\FilesAccessService;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Actor-scoped Files resolution — confused-deputy / size / mime guards.
 */
final class FilesAccessServiceTest extends TestCase
{
	private function service(IRootFolder $root): FilesAccessService
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static function (string $s, array $a = []): string {
			foreach ($a as $v) {
				$pos = strpos($s, '%s');
				if ($pos === false) {
					break;
				}
				$s = substr_replace($s, (string)$v, $pos, 2);
			}

			return $s;
		});

		return new FilesAccessService($root, $l10n);
	}

	public function testRejectsEmptyActorOrZeroId(): void
	{
		$svc = $this->service($this->createMock(IRootFolder::class));
		try {
			$svc->resolveReadableFile('', 1);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_FILES_NOT_FOUND, $e->getErrorCode());
		}
		try {
			$svc->resolveReadableFile('ae', 0);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_FILES_NOT_FOUND, $e->getErrorCode());
		}
	}

	public function testRejectsMissingNode(): void
	{
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->with(42)->willReturn([]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);

		try {
			$this->service($root)->resolveReadableFile('ae', 42);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_FILES_NOT_FOUND, $e->getErrorCode());
		}
	}

	public function testRejectsFolderNode(): void
	{
		$folder = $this->createMock(Folder::class);
		$folder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturn([$folder]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);

		try {
			$this->service($root)->resolveReadableFile('ae', 7);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_FILES_NOT_FILE, $e->getErrorCode());
		}
	}

	public function testRejectsDisallowedMime(): void
	{
		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturn('application/zip');
		$file->method('getSize')->willReturn(100);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);

		try {
			$this->service($root)->resolveReadableFile('ae', 9, ['application/pdf'], 1000);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_ATTACHMENT_DENIED, $e->getErrorCode());
		}
	}

	public function testRejectsOversizedFile(): void
	{
		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturn('application/pdf');
		$file->method('getSize')->willReturn(20_000_000);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($userFolder);

		try {
			$this->service($root)->resolveReadableFile('ae', 9, ['application/pdf'], 10_000);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_ATTACHMENT_TOO_LARGE, $e->getErrorCode());
		}
	}

	public function testReturnsReadableFile(): void
	{
		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturn('application/pdf');
		$file->method('getSize')->willReturn(512);
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->with(11)->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);

		$result = $this->service($root)->resolveReadableFile(
			'ae',
			11,
			Constants::QUOTE_FILE_ALLOWED_MIMES,
			Constants::QUOTE_FILE_MAX_BYTES,
		);
		$this->assertSame($file, $result);
	}

	public function testLoadMailAttachmentsEnforcesCountAndTotal(): void
	{
		$root = $this->createMock(IRootFolder::class);
		$svc = $this->service($root);
		try {
			$svc->loadMailAttachments('ae', [1, 2, 3, 4, 5, 6]);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(Constants::ERR_ATTACHMENT_DENIED, $e->getErrorCode());
		}
	}

	public function testLoadMailAttachmentsReturnsBytes(): void
	{
		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturn('application/pdf');
		$file->method('getSize')->willReturn(4);
		$file->method('getName')->willReturn('quote.pdf');
		$file->method('getContent')->willReturn('%PDF');
		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->with(55)->willReturn([$file]);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);

		$out = $this->service($root)->loadMailAttachments('ae', [55, 55]);
		$this->assertCount(1, $out);
		$this->assertSame(55, $out[0]['fileId']);
		$this->assertSame('quote.pdf', $out[0]['filename']);
		$this->assertSame('%PDF', $out[0]['data']);
	}

	public function testLoadMailAttachmentsMarksStagedOutboundOnlyInsidePrefix(): void
	{
		$staged = $this->createMock(File::class);
		$staged->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$staged->method('getMimetype')->willReturn('application/pdf');
		$staged->method('getSize')->willReturn(4);
		$staged->method('getName')->willReturn('device.pdf');
		$staged->method('getContent')->willReturn('%PDF');
		$staged->method('getPath')->willReturn('/ae/files/CustomerCheck/Mail Outbound/device.pdf');

		$original = $this->createMock(File::class);
		$original->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$original->method('getMimetype')->willReturn('application/pdf');
		$original->method('getSize')->willReturn(4);
		$original->method('getName')->willReturn('contract.pdf');
		$original->method('getContent')->willReturn('%PDF');
		$original->method('getPath')->willReturn('/ae/files/Documents/contract.pdf');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getPath')->willReturn('/ae/files');
		$userFolder->method('getById')->willReturnCallback(static function (int $id) use ($staged, $original): array {
			return match ($id) {
				55 => [$staged],
				56 => [$original],
				default => [],
			};
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);

		$out = $this->service($root)->loadMailAttachments('ae', [55, 56]);
		$this->assertCount(2, $out);
		$this->assertTrue($out[0]['stagedOutbound'], 'device-upload copy inside Mail Outbound must be marked');
		$this->assertFalse($out[1]['stagedOutbound'], 'user-picked Files original must never be marked');
	}

	public function testDeleteStagedOutboundAttachmentDeletesOnlyInsideStaging(): void
	{
		$inside = $this->createMock(File::class);
		$inside->method('getPath')->willReturn('/ae/files/CustomerCheck/Mail Outbound/device.pdf');
		$inside->expects($this->once())->method('delete');

		$outside = $this->createMock(File::class);
		$outside->method('getPath')->willReturn('/ae/files/Documents/contract.pdf');
		$outside->expects($this->never())->method('delete');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getPath')->willReturn('/ae/files');
		$userFolder->method('getById')->willReturnCallback(static function (int $id) use ($inside, $outside): array {
			return match ($id) {
				55 => [$inside],
				56 => [$outside],
				default => [],
			};
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);
		$svc = $this->service($root);

		$this->assertTrue($svc->deleteStagedOutboundAttachment('ae', 55));
		$this->assertFalse($svc->deleteStagedOutboundAttachment('ae', 56), 'user file outside staging must survive even when caller claims it is staged');
		$this->assertFalse($svc->deleteStagedOutboundAttachment('ae', 99));
		$this->assertFalse($svc->deleteStagedOutboundAttachment('', 55));
		$this->assertFalse($svc->deleteStagedOutboundAttachment('ae', 0));
	}

	public function testAssertFileUnderFolderAcceptsDescendant(): void
	{
		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturn('image/jpeg');
		$file->method('getSize')->willReturn(100);
		$file->method('getPath')->willReturn('/ae/files/Customers/Acme/scan.jpg');

		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/ae/files/Customers/Acme');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturnCallback(static function (int $id) use ($file, $folder): array {
			return match ($id) {
				55 => [$file],
				77 => [$folder],
				default => [],
			};
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);

		$result = $this->service($root)->assertFileUnderFolder('ae', 55, 77);
		$this->assertSame($file, $result);
	}

	public function testAssertFileUnderFolderRejectsForeignPath(): void
	{
		$file = $this->createMock(File::class);
		$file->method('getType')->willReturn(FileInfo::TYPE_FILE);
		$file->method('getMimetype')->willReturn('image/jpeg');
		$file->method('getSize')->willReturn(100);
		$file->method('getPath')->willReturn('/ae/files/Personal/secret.jpg');

		$folder = $this->createMock(Folder::class);
		$folder->method('getPath')->willReturn('/ae/files/Customers/Acme');

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('getById')->willReturnCallback(static function (int $id) use ($file, $folder): array {
			return match ($id) {
				55 => [$file],
				77 => [$folder],
				default => [],
			};
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('ae')->willReturn($userFolder);

		try {
			$this->service($root)->assertFileUnderFolder('ae', 55, 77);
			$this->fail('Expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('fileId', $e->getFields());
		}
	}
}
