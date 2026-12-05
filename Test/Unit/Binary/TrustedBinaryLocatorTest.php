<?php

declare(strict_types=1);

namespace Spmt\SeUpdater\Test\Unit\Binary;

use PHPUnit\Framework\TestCase;
use Spmt\SeUpdater\Binary\TrustedBinaryLocator;
use Spmt\SeUpdater\Test\Unit\TempRoot;

class TrustedBinaryLocatorTest extends TestCase
{
    private const DEV = 'rust/se-updater/target/release/se-updater';
    private const VENDOR = 'vendor/spmt/magento2-spmt-se-updater/bin/se-updater';

    private ?TempRoot $root = null;

    protected function tearDown(): void
    {
        $this->root?->remove();
    }

    public function testTrustsPrivateBinaryInsideRoot(): void
    {
        $this->root = new TempRoot(0755);
        $binary = $this->root->executable(self::DEV, "#!/bin/sh\n");

        $this->assertSame($binary, $this->locator()->locate());
    }

    public function testPrefersVendorBinaryOverDevelopmentBuild(): void
    {
        $this->root = new TempRoot(0755);
        $this->root->executable(self::DEV, "#!/bin/sh\n");
        $vendor = $this->root->executable(self::VENDOR, "#!/bin/sh\n");

        $this->assertSame($vendor, $this->locator()->locate());
    }

    public function testAcceptsGroupWritableBinaryWhenRootIsGroupWritable(): void
    {
        $this->root = new TempRoot(02775);
        $binary = $this->root->executable(self::DEV, "#!/bin/sh\n", 02775, 0775);

        $this->assertSame($binary, $this->locator()->locate());
    }

    public function testRejectsGroupWritableBinaryWhenRootIsNot(): void
    {
        $this->root = new TempRoot(0755);
        $this->root->executable(self::DEV, "#!/bin/sh\n", 0755, 0775);

        $locator = $this->locator();
        $this->assertNull($locator->locate());
        $this->assertStringContainsString('group-writable while the Magento root is not', $locator->reason());
    }

    public function testRejectsWorldWritableDirectory(): void
    {
        $this->root = new TempRoot(02775);
        $this->root->executable(self::DEV, "#!/bin/sh\n", 0777);

        $locator = $this->locator();
        $this->assertNull($locator->locate());
        $this->assertStringContainsString('world-writable', $locator->reason());
    }

    public function testRejectsBinaryOwnedByAnotherUser(): void
    {
        $this->root = new TempRoot(0755);
        $binary = $this->root->executable(self::DEV, "#!/bin/sh\n");
        // The locator trusts root-owned binaries. As root (CI containers) the file would be owned by
        // root, so give it a third owner: neither root nor the simulated current user 4242424.
        if (posix_geteuid() === 0 && !@chown($binary, 4343434)) {
            $this->markTestSkipped('running as root and cannot give the binary another owner');
        }

        $locator = new TrustedBinaryLocator($this->root->path, [self::DEV], 4242424);
        $this->assertNull($locator->locate());
        $this->assertStringContainsString('owned by uid', $locator->reason());
    }

    public function testRejectsSymlinkLeavingTheRoot(): void
    {
        $this->root = new TempRoot(0755);
        $outside = new TempRoot(0755);
        $target = $outside->executable('se-updater', "#!/bin/sh\n");
        mkdir($this->root->path . '/rust/se-updater/target/release', 0755, true);
        symlink($target, $this->root->path . '/' . self::DEV);

        $locator = $this->locator();
        $result = $locator->locate();
        $outside->remove();

        $this->assertNull($result);
        $this->assertStringContainsString('outside the Magento root', $locator->reason());
    }

    public function testAcceptsSymlinkThatStaysInsideTheRoot(): void
    {
        $this->root = new TempRoot(0755);
        $real = $this->root->executable('packages/magento2-spmt-se-updater/bin/se-updater', "#!/bin/sh\n");
        mkdir($this->root->path . '/vendor/spmt', 0755, true);
        symlink($this->root->path . '/packages/magento2-spmt-se-updater', $this->root->path . '/vendor/spmt/magento2-spmt-se-updater');

        $this->assertSame($real, $this->locator()->locate());
    }

    public function testRejectsNonExecutableAndMissingBinaries(): void
    {
        $this->root = new TempRoot(0755);
        $this->root->executable(self::DEV, "#!/bin/sh\n", 0755, 0644);

        $locator = $this->locator();
        $this->assertNull($locator->locate());
        $this->assertStringContainsString('not executable', $locator->reason());
        $this->assertStringContainsString('not found', $locator->reason());
    }

    private function locator(): TrustedBinaryLocator
    {
        return new TrustedBinaryLocator($this->root->path, [self::VENDOR, self::DEV], posix_geteuid());
    }
}
