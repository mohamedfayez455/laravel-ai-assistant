<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Knowledge;

use MohamedFayez\AiAssistant\Tenancy\TenantKey;
use PHPUnit\Framework\TestCase;

final class TenantKeyTest extends TestCase
{
    public function test_the_key_rule(): void
    {
        foreach (['acme', 'A1', '42', 'a.b_c-d', 'x', str_repeat('a', 128)] as $valid) {
            self::assertTrue(TenantKey::isValid($valid), $valid);
        }

        foreach (['', '.hidden', '-x', '_x', 'a..b', '../globex', 'a/b', 'a b', 'é', str_repeat('a', 129), "a\n", 'a\\b', 'tenants/acme'] as $invalid) {
            self::assertFalse(TenantKey::isValid($invalid), $invalid);
        }

        self::assertFalse(TenantKey::isValid(42));
        self::assertFalse(TenantKey::isValid(null));
    }

    public function test_validate_throws(): void
    {
        self::assertSame('acme', TenantKey::validate('acme'));

        $this->expectException(\InvalidArgumentException::class);
        TenantKey::validate('../x');
    }

    public function test_partition_names_are_hashes_never_the_key(): void
    {
        self::assertSame('shared', TenantKey::partitionName(null));
        self::assertSame('tenant-'.substr(hash('sha256', 'acme'), 0, 32), TenantKey::partitionName('acme'));
        self::assertNotSame(TenantKey::partitionName('acme'), TenantKey::partitionName('Acme'));
        self::assertStringNotContainsString('acme', TenantKey::partitionName('acme'));
    }

    public function test_partition_file_pattern(): void
    {
        self::assertTrue(TenantKey::isPartitionFile('shared.kbi'));
        self::assertTrue(TenantKey::isPartitionFile(TenantKey::partitionName('acme').'.kbi'));

        foreach (['catalog.json', '.lock', 'shared.kbi.bak', 'tenant-acme.kbi', 'Shared.kbi', '.gitignore', 'notes.txt'] as $other) {
            self::assertFalse(TenantKey::isPartitionFile($other), $other);
        }
    }
}
