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

if (!function_exists('getCsrfToken')) {
    /**
     * 세션 기반 CSRF 토큰을 반환한다. 없으면 새로 생성한다.
     */
    function getCsrfToken(): string {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('verifyCsrfToken')) {
    /**
     * 요청 헤더(X-CSRF-Token), POST 폼 필드, 또는 JSON 바디의 CSRF 토큰을 검증한다.
     */
    function verifyCsrfToken(?string $token = null): bool {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (!is_string($sessionToken) || $sessionToken === '') {
            return false;
        }
        if ($token === null) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
            if ($token === null) {
                $raw = file_get_contents('php://input');
                if ($raw !== false && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded) && isset($decoded['csrf_token'])) {
                        $token = (string)$decoded['csrf_token'];
                    }
                }
            }
        }
        return is_string($token) && $token !== '' && hash_equals($sessionToken, $token);
    }
}

if (!function_exists('requirePostAndCsrf')) {
    /**
     * POST 메서드 및 CSRF 토큰을 강제한다.
     */
    function requirePostAndCsrf(bool $checkCsrf = true): void {
        $isApi = (function_exists('isApiRequest') && isApiRequest())
            || (!empty($_SERVER['HTTP_X_CSRF_TOKEN']))
            || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (isset($_SERVER['HTTP_SEC_FETCH_DEST']) && $_SERVER['HTTP_SEC_FETCH_DEST'] === 'empty');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            if ($isApi && function_exists('jsonError')) {
                jsonError('허용되지 않은 요청 방식입니다. (POST 필요)', 405);
            }
            http_response_code(405);
            echo "<script>alert('허용되지 않은 요청 방식입니다.'); history.back();</script>";
            exit;
        }

        if ($checkCsrf && !verifyCsrfToken()) {
            if ($isApi && function_exists('jsonError')) {
                jsonError('보안 토큰(CSRF)이 유효하지 않습니다. 페이지를 새로고침 해주세요.', 403, ['csrf_error' => true]);
            }
            http_response_code(403);
            echo "<script>alert('보안 토큰이 만료되었거나 유효하지 않습니다. 페이지를 새로고침 후 다시 시도해주세요.'); history.back();</script>";
            exit;
        }
    }
}
