<?php

use PHPUnit\Framework\TestCase;

final class SafeExceptionMessageTest extends TestCase
{
    public function testPdoExceptionIsHidden(): void
    {
        $e = new PDOException("SQLSTATE[42S22]: Unknown column 'a.created_at' in 'order clause'");
        $msg = safeExceptionMessage($e);
        self::assertStringNotContainsString('created_at', $msg);
        self::assertStringNotContainsString('SQLSTATE', $msg);
    }

    public function testPdoExceptionUsesCustomFallback(): void
    {
        $e = new PDOException('connection failed');
        self::assertSame('다시 시도해주세요.', safeExceptionMessage($e, '다시 시도해주세요.'));
    }

    public function testGuidanceExceptionPassesThrough(): void
    {
        $e = new Exception('구글 연동이 만료되었습니다. 다시 연결해주세요.');
        self::assertSame(
            '구글 연동이 만료되었습니다. 다시 연결해주세요.',
            safeExceptionMessage($e)
        );
    }
}
