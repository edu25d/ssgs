<?php

use PHPUnit\Framework\TestCase;

final class EnvBoolTest extends TestCase
{
    private string $key = 'SSGS_TEST_FLAG';

    protected function tearDown(): void
    {
        unset($_ENV[$this->key], $_SERVER[$this->key]);
        putenv($this->key);
    }

    private function set(string $value): void
    {
        $_ENV[$this->key] = $value;
    }

    public function testFalseStringIsFalse(): void
    {
        // (bool)'false' === true 함정 방지 (DEV_MODE 우회 버그 재발 방지)
        $this->set('false');
        self::assertFalse(envBool($this->key));
    }

    public function testTrueValues(): void
    {
        foreach (['true', '1', 'yes', 'on', 'TRUE'] as $v) {
            $this->set($v);
            self::assertTrue(envBool($this->key), "값: {$v}");
        }
    }

    public function testFalseValues(): void
    {
        foreach (['false', '0', 'no', 'off', ''] as $v) {
            $this->set($v);
            self::assertFalse(envBool($this->key), "값: {$v}");
        }
    }

    public function testMissingKeyUsesDefault(): void
    {
        self::assertFalse(envBool($this->key));
        self::assertTrue(envBool($this->key, true));
    }
}
