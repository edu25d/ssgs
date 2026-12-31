<?php
/**
 * api/templates/delete_assignment.php
 * 배정된 평가 안전 삭제 엔드포인트 (결과 및 로컬 업로드 이미지 정리 포함)
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/response.php';

$userId = requireTeacherAuth();
requireNonDemo('평가 삭제');
requirePostAndCsrf();

$inputData = getJsonInput();
$assignId  = (int)($inputData['assign_id'] ?? ($_POST['assign_id'] ?? 0));

if (!$assignId) {
    jsonError('삭제할 평가 ID가 누락되었습니다.', 400);
}

function removeDirRecursive($dir) {
    if (!is_dir($dir)) return;
    $items = @scandir($dir);
    if (!$items) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            removeDirRecursive($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

try {
    // 1. 소유권 확인 (템플릿 소유자 또는 학급 소유자)
    $stmt = $pdo->prepare("
        SELECT a.id, t.title AS template_title
        FROM assignments a
        JOIN templates t ON a.template_id = t.id
        JOIN classes c ON a.class_id = c.id
        WHERE a.id = :id AND (t.user_id = :tu OR c.user_id = :cu)
    ");
    $stmt->execute(['id' => $assignId, 'tu' => $userId, 'cu' => $userId]);
    $assign = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$assign) {
        jsonError('해당 평가를 찾을 수 없거나 삭제 권한이 없습니다.', 404);
    }

    // 2. DB 트랜잭션으로 채점 결과 및 배정 삭제
    $pdo->beginTransaction();
    $delRes = $pdo->prepare("DELETE FROM exam_results WHERE assignment_id = :aid");
    $delRes->execute(['aid' => $assignId]);

    $delAssign = $pdo->prepare("DELETE FROM assignments WHERE id = :id");
    $delAssign->execute(['id' => $assignId]);
    $pdo->commit();

    // 3. 로컬 임시 업로드(크롭/원본) 폴더 정리
    removeDirRecursive(APP_ROOT . "/public/uploads/crops/{$assignId}");
    removeDirRecursive(APP_ROOT . "/public/uploads/originals/{$assignId}");

    jsonSuccess([], "'{$assign['template_title']}' 평가가 삭제되었습니다.");
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    jsonError('평가 삭제 실패: ' . safeExceptionMessage($e), 500);
}
