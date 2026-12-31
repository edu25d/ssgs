<?php
/**
 * api/grading/get_results.php
 * 실시간 채점 결과 폴링 엔드포인트 (Phase 3 제로-지식 student_hash 반환 지원)
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/response.php';

$userId = requireTeacherAuth();
session_write_close();

$assignmentId = (int)($_GET['assign_id'] ?? 0);
$lastId       = (int)($_GET['last_id'] ?? 0);

if (!$assignmentId) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    // 소유권 확인 (본인 템플릿 또는 본인 학급의 과제만 조회 가능)
    $ownStmt = $pdo->prepare("
        SELECT a.id
        FROM assignments a
        JOIN templates t ON a.template_id = t.id
        LEFT JOIN classes c ON a.class_id = c.id
        WHERE a.id = :aid AND (t.user_id = :t_uid OR c.user_id = :c_uid)
    ");
    $ownStmt->execute(['aid' => $assignmentId, 't_uid' => $userId, 'c_uid' => $userId]);
    if (!$ownStmt->fetch()) {
        jsonError('과제를 찾을 수 없거나 열람 권한이 없습니다.', 403);
    }

    $stmt = $pdo->prepare("
        SELECT e.id, e.assignment_id, e.student_id, s.student_hash,
               e.total_score, e.is_reviewed, e.raw_results, e.submitted_at 
        FROM exam_results e
        LEFT JOIN students s ON e.student_id = s.id
        WHERE e.assignment_id = :assign_id 
        ORDER BY e.id ASC
    ");

    $stmt->execute([
        'assign_id' => $assignmentId
    ]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as &$row) {
        $decoded = json_decode($row['raw_results'] ?? '[]', true);
        $row['raw_results'] = $decoded;
        $items = is_array($decoded) ? ($decoded['items'] ?? $decoded) : [];
        $pageOriginalUrls = [];
        if (is_array($items)) {
            foreach ($items as $it) {
                if (!is_array($it)) continue;
                $imgPath = (string)($it['image_path'] ?? '');
                if ($imgPath === '' || strpos($imgPath, 'drive:') === 0) continue;
                $pNum = (int)($it['page'] ?? 1);
                if ($pNum < 1) $pNum = 1;
                if (!isset($pageOriginalUrls[$pNum])) {
                    $pageOriginalUrls[$pNum] = $imgPath;
                }
            }
        }
        $row['page_original_urls'] = $pageOriginalUrls;
        $row['original_url'] = $pageOriginalUrls[1] ?? (reset($pageOriginalUrls) ?: null);
    }

    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($rows, JSON_UNESCAPED_UNICODE);
    exit;
} catch (Exception $e) {
    jsonError('채점 결과 조회 실패: ' . safeExceptionMessage($e));
}
