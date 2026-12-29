<?php
/**
 * api/auth/beta_apply.php
 * 비공개 베타 테스터 신청 접수 API
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/response.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('POST 요청만 허용됩니다.', 405);
}

$input = getJsonInput();
if (empty($input)) {
    $input = $_POST;
}

$name        = trim((string)($input['name'] ?? ''));
$email       = strtolower(trim((string)($input['email'] ?? '')));
$schoolLevel = trim((string)($input['school_level'] ?? ''));
$subject     = trim((string)($input['subject'] ?? ''));
$contact     = trim((string)($input['contact'] ?? ''));
$message     = trim((string)($input['message'] ?? ''));

if ($name === '' || $email === '' || $schoolLevel === '' || $subject === '') {
    jsonError('이름, 구글 이메일, 학교급, 담당 과목은 필수 입력 항목입니다.', 400);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonError('올바른 이메일 주소 형식이 아닙니다.', 400);
}

if (mb_strlen($name) > 80 || mb_strlen($email) > 150 || mb_strlen($schoolLevel) > 30 || mb_strlen($subject) > 60) {
    jsonError('입력 길이가 허용 범위를 초과했습니다.', 400);
}

try {
    // 이미 승인된 사용자인지 확인
    $userStmt = $pdo->prepare("SELECT id, role FROM users WHERE LOWER(email) = :email LIMIT 1");
    $userStmt->execute(['email' => $email]);
    $existingUser = $userStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingUser && ($existingUser['role'] ?? '') === 'internal') {
        jsonError('이미 이용 승인된 계정입니다. 로그인 화면에서 바로 구글 로그인을 이용해 주세요.', 409);
    }

    // 중복 대기/승인 신청 확인
    $dupStmt = $pdo->prepare("SELECT id, status FROM beta_applications WHERE LOWER(email) = :email ORDER BY id DESC LIMIT 1");
    $dupStmt->execute(['email' => $email]);
    $existingApp = $dupStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingApp) {
        if ($existingApp['status'] === 'approved') {
            jsonError('이미 승인 완료된 이메일입니다. 로그인 화면에서 바로 구글 로그인을 이용해 주세요.', 409);
        }
        if ($existingApp['status'] === 'pending') {
            jsonError('이미 베타 신청이 접수되어 검토 중입니다. 승인 후 입력하신 이메일로 이용하실 수 있습니다.', 409);
        }
    }

    $insStmt = $pdo->prepare("
        INSERT INTO beta_applications (name, email, school_level, subject, contact, message, status, created_at)
        VALUES (:name, :email, :school_level, :subject, :contact, :message, 'pending', NOW())
    ");
    $insStmt->execute([
        'name'         => $name,
        'email'        => $email,
        'school_level' => $schoolLevel,
        'subject'      => $subject,
        'contact'      => $contact !== '' ? $contact : null,
        'message'      => $message !== '' ? $message : null
    ]);

    jsonSuccess(['application_id' => (int)$pdo->lastInsertId()], '베타 테스터 신청이 정상적으로 접수되었습니다.');
} catch (Exception $e) {
    jsonError('신청 접수 중 오류가 발생했습니다: ' . safeExceptionMessage($e), 500);
}
