<?php
/**
 * includes/common/utils.php
 * 공통 유틸리티 헬퍼 함수
 */

if (!function_exists('e')) {
    /**
     * XSS 방지를 위한 HTML 특수문자 이스케이프 함수
     */
    function e($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('getBaseUrl')) {
    /**
     * 현재 요청의 기본 프로토콜 및 호스트 URL 반환 (예: https://example.com)
     */
    function getBaseUrl(): string {
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['SERVER_PORT'] ?? '') == 443) ? "https" : "http";
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return "{$protocol}://{$host}";
    }
}

if (!function_exists('safeExceptionMessage')) {
    /**
     * 사용자 응답에 넣어도 되는 예외 메시지만 반환한다.
     * DB 예외(PDOException)는 테이블·쿼리 구조가 드러나므로 원문을 error_log로 보내고
     * 일반 메시지로 교체한다. 코드가 의도적으로 던진 안내 예외는 그대로 전달한다.
     */
    function safeExceptionMessage(Throwable $e, string $fallback = '처리 중 오류가 발생했습니다. 잠시 후 다시 시도해주세요.'): string {
        if ($e instanceof PDOException) {
            error_log('[ssgs] DB exception: ' . $e->getMessage());
            return $fallback;
        }
        return $e->getMessage();
    }
}
