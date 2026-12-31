<?php
/**
 * api/templates/save.php
 * 템플릿 ROI 및 문항 정답/배점 설정 저장 API
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';

$userId = requireTeacherAuth();
requirePostAndCsrf();

$inputData  = getJsonInput();
$templateId = (int)($inputData['template_id'] ?? 0);
$roiData    = $inputData['roi_data'] ?? null;
$pagesData  = $inputData['pages_data'] ?? null;
$privacyMaskData = $inputData['privacy_mask_data'] ?? null;

if (!$templateId || !is_array($roiData)) {
    jsonError('올바르지 않은 데이터 형식입니다.', 400);
}

// 소유권 확인
$stmt = $pdo->prepare("SELECT id, image_path FROM templates WHERE id = :id AND user_id = :u");
$stmt->execute(['id' => $templateId, 'u' => $userId]);
$templateRow = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$templateRow) {
    jsonError('해당 템플릿에 대한 수정 권한이 없습니다.', 403);
}

// SSOT Contract B 정규화: roi_data 내 page 및 page_uid 무결성 보장
$normalizedRoi = [];
foreach ($roiData as $idx => $item) {
    if (!is_array($item)) continue;
    $item['id'] = (int)($item['id'] ?? ($idx + 1));
    $item['page'] = (int)($item['page'] ?? 1);
    if ($item['page'] < 1) $item['page'] = 1;
    if (empty($item['page_uid'])) {
        $item['page_uid'] = 'p_' . $item['page'];
    }
    // Phase 3 확장 필드 무결성 보장
    // 등록/editor에서 결정된 type을 그대로 유지한다. 비어 있을 때만 Type System 기준 기본값으로 채운다.
    // sub_type은 소문항 구성/구분 등 보조 정보에만 사용하며, type과 동일하게 채우지 않는다.
    $item['type'] = (string)($item['type'] ?? 'objective');
    $item['sub_type'] = isset($item['sub_type']) ? (string)$item['sub_type'] : null;
    $item['answer'] = (string)($item['answer'] ?? '');
    $item['score'] = is_numeric($item['score'] ?? 0) ? (floor($item['score']) == $item['score'] ? (int)$item['score'] : (float)$item['score']) : 0;
    $item['has_partial_score'] = (bool)($item['has_partial_score'] ?? false);
    if (!isset($item['sub_scores']) || !is_array($item['sub_scores'])) {
        $item['sub_scores'] = (object)[];
    }
    $item['criteria'] = (string)($item['criteria'] ?? '');
    if (isset($item['matching_direction'])) {
        $item['matching_direction'] = in_array($item['matching_direction'], ['vertical', 'horizontal'], true) ? $item['matching_direction'] : 'vertical';
    }
    if (isset($item['matching_info']) && is_array($item['matching_info'])) {
        $item['matching_info'] = $item['matching_info'];
    }
    $normalizedRoi[] = $item;
}
$roiJson = json_encode($normalizedRoi, JSON_UNESCAPED_UNICODE);

// SSOT Contract A 정규화: pages_data 처리
$pagesJson = null;
$firstPageImg = null;
if (is_array($pagesData) && !empty($pagesData)) {
    $normalizedPages = [];
    foreach ($pagesData as $pIdx => $pItem) {
        if (!is_array($pItem)) continue;
        $pageNum = (int)($pItem['page_num'] ?? ($pIdx + 1));
        $normalizedPages[] = [
            'page_uid'   => (string)($pItem['page_uid'] ?? ('p_' . $pageNum . '_' . substr(md5(uniqid()), 0, 4))),
            'page_num'   => $pageNum,
            'title'      => (string)($pItem['title'] ?? ($pageNum . '쪽')),
            'image_path' => (string)($pItem['image_path'] ?? ''),
            'width'      => (int)($pItem['width'] ?? 0),
            'height'     => (int)($pItem['height'] ?? 0),
        ];
    }
    if (!empty($normalizedPages)) {
        $pagesJson = json_encode($normalizedPages, JSON_UNESCAPED_UNICODE);
        if (!empty($normalizedPages[0]['image_path'])) {
            $firstPageImg = $normalizedPages[0]['image_path'];
        }
    }
}

try {
    $maskJson = null;
    if ($privacyMaskData !== null) {
        $maskJson = is_string($privacyMaskData) ? $privacyMaskData : json_encode($privacyMaskData, JSON_UNESCAPED_UNICODE);
    }

    if ($pagesJson !== null) {
        $updateSql = "UPDATE templates SET roi_data = :roi, pages_data = :pages" 
                   . ($firstPageImg ? ", image_path = :img" : "")
                   . ($privacyMaskData !== null ? ", privacy_mask_data = :mask" : "")
                   . " WHERE id = :id";
        $params = [
            'roi'   => $roiJson,
            'pages' => $pagesJson,
            'id'    => $templateId
        ];
        if ($firstPageImg) {
            $params['img'] = $firstPageImg;
        }
        if ($privacyMaskData !== null) {
            $params['mask'] = $maskJson;
        }
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($params);
    } else {
        $updateSql = "UPDATE templates SET roi_data = :roi"
                   . ($privacyMaskData !== null ? ", privacy_mask_data = :mask" : "")
                   . " WHERE id = :id";
        $params = [
            'roi' => $roiJson,
            'id'  => $templateId
        ];
        if ($privacyMaskData !== null) {
            $params['mask'] = $maskJson;
        }
        $updateStmt = $pdo->prepare($updateSql);
        $updateStmt->execute($params);
    }

    // 연결된 과제의 기존 채점 결과(exam_results) 배점 자동 동기화 -> 정오표/검수화면 즉시 반영
    $roiMap = [];
    foreach ($normalizedRoi as $r) {
        $rawId = (string)($r['id'] ?? '');
        $subId = isset($r['sub_id']) && $r['sub_id'] !== null && $r['sub_id'] !== '' ? (string)$r['sub_id'] : '';
        $dispNum = (string)($r['display_num'] ?? ($subId !== '' ? "{$rawId}-{$subId}" : $rawId));
        if ($dispNum !== '') $roiMap[$dispNum] = $r;
        if ($subId !== '') $roiMap["{$rawId}_{$subId}"] = $r;
        elseif ($rawId !== '') $roiMap[$rawId] = $r;
    }

    $assignStmt = $pdo->prepare("SELECT id FROM assignments WHERE template_id = :tid");
    $assignStmt->execute(['tid' => $templateId]);
    $assignIds = $assignStmt->fetchAll(PDO::FETCH_COLUMN);

    if (!empty($assignIds) && !empty($roiMap)) {
        $placeholders = implode(',', array_fill(0, count($assignIds), '?'));
        $resStmt = $pdo->prepare("SELECT id, raw_results, is_reviewed FROM exam_results WHERE assignment_id IN ($placeholders)");
        $resStmt->execute($assignIds);
        $examRows = $resStmt->fetchAll(PDO::FETCH_ASSOC);

        $upResStmt = $pdo->prepare("UPDATE exam_results SET raw_results = :raw, total_score = :total, is_reviewed = :rev WHERE id = :id");
        foreach ($examRows as $resRow) {
            $rawList = json_decode($resRow['raw_results'] ?? '[]', true);
            if (!is_array($rawList) || empty($rawList)) continue;

            $changed = false;
            $allGraded = true;
            $newTotalScore = 0.0;

            foreach ($rawList as &$item) {
                $rawId = (string)($item['item_id'] ?? $item['id'] ?? '');
                $subId = isset($item['sub_id']) && $item['sub_id'] !== null && $item['sub_id'] !== '' ? (string)$item['sub_id'] : '';
                $dispNum = (string)($item['display_num'] ?? ($subId !== '' ? "{$rawId}-{$subId}" : $rawId));

                $tpl = $roiMap[$dispNum] ?? ($subId !== '' ? ($roiMap["{$rawId}_{$subId}"] ?? null) : ($roiMap[$rawId] ?? null));
                if ($tpl) {
                    $oldScore = (float)($item['score'] ?? 0);
                    $newScore = (float)($tpl['score'] ?? 0);
                    $currentStatus = isset($item['status']) ? (int)$item['status'] : -1;

                    if (abs($oldScore - $newScore) > 0.001) {
                        $item['score'] = $newScore;
                        $changed = true;
                        if ($currentStatus === 1) {
                            $item['currentScore'] = $newScore;
                        } elseif ($currentStatus === 2) {
                            $item['status'] = -1;
                            $item['currentScore'] = 0.0;
                            $item['appeal'] = true;
                            $item['appeal_reason'] = "배점 변경({$oldScore}점 ➔ {$newScore}점): 재검수 필요";
                        }
                    }
                    if (($item['criteria'] ?? '') !== ($tpl['criteria'] ?? '')) {
                        $item['criteria'] = $tpl['criteria'] ?? '';
                        $changed = true;
                    }
                }

                $st = isset($item['status']) ? (int)$item['status'] : -1;
                if ($st === -1) $allGraded = false;
                $newTotalScore += (float)($item['currentScore'] ?? 0);
            }
            unset($item);

            if ($changed) {
                $upResStmt->execute([
                    'raw'   => json_encode($rawList, JSON_UNESCAPED_UNICODE),
                    'total' => round($newTotalScore, 1),
                    'rev'   => $allGraded ? (int)$resRow['is_reviewed'] : 0,
                    'id'    => (int)$resRow['id']
                ]);
            }
        }
    }

    jsonSuccess(['template_id' => $templateId], '템플릿 설정이 성공적으로 저장되었습니다.');
} catch (PDOException $e) {
    jsonError('DB 저장 중 오류: ' . safeExceptionMessage($e), 500);
}
