<?php
/**
 * api/google/restore_sheet.php
 * 구글 시트 및 드라이브 원본 파일로부터 채점 데이터 및 크롭 이미지 복원 (Zero-PII 직결 방식)
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/privacy_helper.php';
require_once APP_ROOT . '/includes/google/google_drive_helper.php';

$userId = requireTeacherAuth();
requireNonDemo('평가 데이터 복원');
requirePostAndCsrf();

session_write_close();

$input = getJsonInput();
if (empty($input)) {
    $input = $_POST;
}

$assignmentId = (int)($input['assign_id'] ?? $input['assignment_id'] ?? 0);
if (!$assignmentId) {
    jsonError('과제 ID가 누락되었습니다.');
}

$mode = (string)($input['mode'] ?? 'restore');

@set_time_limit(180);

$lockName = "ssg_assign_lifecycle_{$assignmentId}";
$lockAcquired = false;
$createdFiles = [];
$commitUncertain = false;

try {
    $lockStmt = $pdo->prepare("SELECT GET_LOCK(:ln, 0)");
    $lockStmt->execute(['ln' => $lockName]);
    $lockAcquired = ((int)$lockStmt->fetchColumn() === 1);
    if (!$lockAcquired) {
        throw new Exception("이미 이 평가의 보관 또는 복원 작업이 진행 중입니다. 잠시 후 다시 시도해주세요.");
    }

    // 선택 B: 이미지 누락 학생의 시트 채점 기록을 비워 미제출 상태로 초기화
    if ($mode === 'drop_missing') {
        $ownStmt = $pdo->prepare("
            SELECT a.status
            FROM assignments a
            JOIN classes c ON a.class_id = c.id
            WHERE a.id = :id AND c.user_id = :user_id
        ");
        $ownStmt->execute(['id' => $assignmentId, 'user_id' => $userId]);
        $stRow = $ownStmt->fetch(PDO::FETCH_ASSOC);
        if (!$stRow) {
            throw new Exception("배정 정보를 찾을 수 없거나 권한이 없습니다.");
        }
        if ((string)$stRow['status'] !== 'in_progress') {
            throw new Exception("진행 중 상태의 평가에서만 기록을 비울 수 있습니다.");
        }

        $rawStudentIds = $input['student_ids'] ?? [];
        $targetStudentIds = array_values(array_unique(array_filter(array_map('intval', is_array($rawStudentIds) ? $rawStudentIds : []), static function ($id) {
            return $id > 0;
        })));
        if (empty($targetStudentIds)) {
            throw new Exception("초기화할 학생이 선택되지 않았습니다.");
        }

        $placeholders = implode(',', array_fill(0, count($targetStudentIds), '?'));
        $delMissingStmt = $pdo->prepare("DELETE FROM exam_results WHERE assignment_id = ? AND student_id IN ({$placeholders})");
        $delMissingStmt->execute(array_merge([$assignmentId], $targetStudentIds));
        $deletedCount = $delMissingStmt->rowCount();

        jsonSuccess([
            'deleted_count' => $deletedCount
        ], "이미지 누락 학생 {$deletedCount}명의 기존 기록을 비우고 미제출 상태로 전환했습니다. 시험지를 다시 입력해 주세요.");
    }

    $accessToken = getValidAccessToken($pdo, $userId);
    if (!$accessToken) {
        throw new Exception("구글 드라이브 연동이 만료되었거나 연결되어 있지 않습니다.");
    }

    $assignStmt = $pdo->prepare("
        SELECT a.status, a.class_id, c.class_name, t.title AS exam_name, c.sheet_id, c.drive_folder_id, t.roi_data, t.pages_data, t.image_path 
        FROM assignments a 
        JOIN classes c ON a.class_id = c.id
        JOIN templates t ON a.template_id = t.id 
        WHERE a.id = :id AND c.user_id = :user_id
    ");
    $assignStmt->execute(['id' => $assignmentId, 'user_id' => $userId]);
    $assignment = $assignStmt->fetch(PDO::FETCH_ASSOC);

    if (!$assignment || empty($assignment['sheet_id'])) {
        throw new Exception("배정 정보나 연결된 학급 시트를 찾을 수 없습니다.");
    }

    $currentStatus = (string)($assignment['status'] ?? '');
    if ($currentStatus !== 'completed') {
        throw new Exception("보관(마감) 완료된 평가만 복원할 수 있습니다.");
    }

    // 부분 실패 후 재시도 시 학생이 가진 모든 쪽의 실제 로컬 파일까지 복원된 경우만 건너뛰기 위해 조회
    // (보관 상태의 exam_results 행에는 'drive:...' 또는 삭제된 옛 crop_url만 남아 있으므로 반드시 재다운로드 필요)
    $existingStudentIds = [];
    $exStmt = $pdo->prepare("SELECT student_id, raw_results FROM exam_results WHERE assignment_id = :aid AND student_id IS NOT NULL");
    $exStmt->execute(['aid' => $assignmentId]);
    foreach ($exStmt->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
        $exSid = (int)($exRow['student_id'] ?? 0);
        if ($exSid <= 0) continue;
        $rawDecoded = json_decode($exRow['raw_results'] ?? '[]', true);
        $rawItems = is_array($rawDecoded) ? ($rawDecoded['items'] ?? $rawDecoded) : [];
        if (!is_array($rawItems) || empty($rawItems)) continue;

        $expectedPages = [];
        $verifiedPages = [];
        foreach ($rawItems as $rit) {
            if (!is_array($rit)) continue;
            $rp = max(1, (int)($rit['page'] ?? 1));
            $expectedPages[$rp] = true;
            $ip = (string)($rit['image_path'] ?? '');
            $cu = (string)($rit['crop_url'] ?? '');
            if (($ip !== '' && strpos($ip, '/public/uploads/') === 0 && is_file(APP_ROOT . $ip))
                || ($cu !== '' && strpos($cu, '/public/uploads/') === 0 && is_file(APP_ROOT . $cu))) {
                $verifiedPages[$rp] = true;
            }
        }
        if (!empty($expectedPages) && count($verifiedPages) === count($expectedPages)) {
            $existingStudentIds[$exSid] = true;
        }
    }

    // 템플릿 원본 페이지별 물리 해상도 맵 구축 (SSOT Contract A)
    $templatePages = json_decode($assignment['pages_data'] ?? '[]', true) ?: [];
    $tplPageDims = [];
    foreach ($templatePages as $p) {
        $pNum = (int)($p['page_num'] ?? 1);
        $tW   = (int)($p['width'] ?? 0);
        $tH   = (int)($p['height'] ?? 0);
        if ($tW > 0 && $tH > 0) {
            $tplPageDims[$pNum] = ['w' => $tW, 'h' => $tH];
        }
    }
    if (empty($tplPageDims) && !empty($assignment['image_path'])) {
        $cleanTpl = ltrim($assignment['image_path'], '/');
        $tplImgPath = APP_ROOT . '/' . $cleanTpl;
        if (file_exists($tplImgPath)) {
            $sz = @getimagesize($tplImgPath);
            if ($sz) {
                $tplPageDims[1] = ['w' => (int)$sz[0], 'h' => (int)$sz[1]];
            }
        }
    }

    $studentRows = readExamScoresFromSheet($accessToken, $assignment['sheet_id'], $assignment['exam_name']);
    if (empty($studentRows)) {
        throw new Exception("구글 시트에서 복원할 채점 데이터를 찾지 못했습니다.");
    }

    $classFolderId = $assignment['drive_folder_id'];
    $examName      = $assignment['exam_name'];
    
    // 구글 드라이브 폴더 계층 ({classFolderId} -> 'sheet' -> {$examName})
    $sheetFolderId = getDriveFolderIdByName($accessToken, $classFolderId, 'sheet');
    $targetFolderId = null;
    if ($sheetFolderId) {
        $targetFolderId = getDriveFolderIdByName($accessToken, $sheetFolderId, $examName);
    }

    $cropDir     = APP_ROOT . "/public/uploads/crops/{$assignmentId}/";
    $originalDir = APP_ROOT . "/public/uploads/originals/{$assignmentId}/";
    if (!is_dir($cropDir))     @mkdir($cropDir, 0755, true);
    if (!is_dir($originalDir)) @mkdir($originalDir, 0755, true);

    $roiList = json_decode($assignment['roi_data'], true) ?: [];

    // 클래스 솔트 조회 (restore_sheet.php student_hash 조회용)
    $classSaltStmt = $pdo->prepare("SELECT class_salt FROM classes WHERE id = ?");
    $classSaltStmt->execute([$assignment['class_id']]);
    $classSalt = (string)$classSaltStmt->fetchColumn();

    $preparedStudents = [];
    $missingImageStudents = [];
    $unmatchedStudents = [];

    foreach ($studentRows as $student) {
        $studentName = $student['student_name'];
        $reconstructedResults = json_decode($student['raw_results_json'], true) ?: [];

        $stuStmt = $pdo->prepare("SELECT id FROM students WHERE class_id = :class_id AND student_hash = :hash");
        $stuStmt->execute(['class_id' => $assignment['class_id'], 'hash' => makeStudentHash($classSalt, $studentName)]);
        $studentData = $stuStmt->fetch(PDO::FETCH_ASSOC);
        
        $studentId = $studentData['id'] ?? null;
        if (!$studentId) {
            $unmatchedStudents[] = $studentName;
            continue;
        }

        // 부분 복원 재시도 시 이미 DB에 복원된 학생은 건너뜀
        if (isset($existingStudentIds[(int)$studentId])) {
            continue;
        }

        // 1. 구글 시트의 raw_results_json 내에서 페이지별 drive_file_id 맵 구축
        $pageDriveMap = []; // pNum => drive_file_id
        if (is_array($reconstructedResults)) {
            foreach ($reconstructedResults as $rItem) {
                $pNum = (int)($rItem['page'] ?? 1);
                if (!empty($rItem['drive_file_id'])) {
                    $pageDriveMap[$pNum] = $rItem['drive_file_id'];
                }
            }
        }

        // 2. drive_file_id 누락 시 비식별 가명 파일명 규칙으로 드라이브 폴백 검색
        $hashKey = substr(hash('sha256', (string)$studentId . '_' . (string)$assignmentId), 0, 10);
        if ($targetFolderId) {
            // 단일쪽 파일 폴백
            if (empty($pageDriveMap[1])) {
                $anonFileName = sprintf("%s_s_%s.jpg", $examName, $hashKey);
                $foundId = getDriveFileIdByName($accessToken, $targetFolderId, $anonFileName);
                if ($foundId) {
                    $pageDriveMap[1] = $foundId;
                } else {
                    // 레거시 실명 파일명 폴백
                    $legacyFileName = "{$examName}-{$studentName}.jpg";
                    $legacyId = getDriveFileIdByName($accessToken, $targetFolderId, $legacyFileName);
                    if ($legacyId) $pageDriveMap[1] = $legacyId;
                }
            }

            // 다쪽 파일 폴백 (p1, p2, p3...)
            for ($p = 1; $p <= max(2, count($tplPageDims)); $p++) {
                if (empty($pageDriveMap[$p])) {
                    $multiAnon = sprintf("%s_s_%s_p%d.jpg", $examName, $hashKey, $p);
                    $multiId = getDriveFileIdByName($accessToken, $targetFolderId, $multiAnon);
                    if ($multiId) {
                        $pageDriveMap[$p] = $multiId;
                    }
                }
            }
        }

        // 3. 학생의 페이지별 원본 파일 다운로드 및 메모리 로드 (파일이 없어도 시트 기록 유지를 위해 계속 진행)
        $pageImages = [];
        $pageDims = [];
        $pageOriginalUrls = [];

        foreach ($pageDriveMap as $pNum => $dFileId) {
            $isMulti = count($pageDriveMap) > 1;
            $origToken = bin2hex(random_bytes(8));
            $origFileName = $isMulti ? "student_restored_{$studentId}_{$origToken}_p{$pNum}.jpg" : "student_restored_{$studentId}_{$origToken}.jpg";
            $savePath = $originalDir . $origFileName;

            if (!downloadDriveFile($accessToken, $dFileId, $savePath)) {
                continue;
            }
            $createdFiles[] = $savePath;

            $img = @imagecreatefromjpeg($savePath);
            if ($img) {
                $pageImages[$pNum] = $img;
                $pageDims[$pNum] = ['w' => imagesx($img), 'h' => imagesy($img)];
                $pageOriginalUrls[$pNum] = "/public/uploads/originals/{$assignmentId}/" . $origFileName;
            }
        }

        $missingPages = [];

        // 4. 쪽 단위 크롭 수행 (해당 쪽 이미지가 없으면 1쪽으로 폴백하지 않고 죽은 경로를 정리)
        foreach ($roiList as $idx => $roi) {
            $rawId = $roi['id'] ?? $roi['item_id'] ?? $roi['num'] ?? ($idx + 1);
            $subId = $roi['sub_id'] ?? null;
            $displayNum = (string)($roi['display_num'] ?? ($subId ? "{$rawId}-{$subId}" : (string)$rawId));
            $itemId = $displayNum;
            $targetPage = (int)($roi['page'] ?? 1);
            if ($targetPage < 1) $targetPage = 1;

            $srcImage = $pageImages[$targetPage] ?? null;
            if (!$srcImage) {
                $missingPages[$targetPage] = true;
                if (is_array($reconstructedResults)) {
                    foreach ($reconstructedResults as &$resItem) {
                        $resId = (string)($resItem['display_num'] ?? $resItem['id'] ?? $resItem['item_id'] ?? '');
                        $isMatch = ($resId === $itemId) || (empty($subId) && ($resId === (string)$rawId));
                        if ($isMatch) {
                            $resItem['crop_url'] = '';
                            $resItem['image_path'] = '';
                            unset($resItem['drive_file_id']);
                        }
                    }
                    unset($resItem);
                }
                continue;
            }

            $imgW = $pageDims[$targetPage]['w'] ?? imagesx($srcImage);
            $imgH = $pageDims[$targetPage]['h'] ?? imagesy($srcImage);

            $tplW = $tplPageDims[$targetPage]['w'] ?? ($tplPageDims[1]['w'] ?? 1200);
            $tplH = $tplPageDims[$targetPage]['h'] ?? ($tplPageDims[1]['h'] ?? 1700);
            $scaleX = $imgW / (float)$tplW;
            $scaleY = $imgH / (float)$tplH;

            $type = strtolower($roi['type'] ?? 'objective');
            $isComposite = ($type === 'composite');

            if ($isComposite && !empty($roi['ans_rois']) && is_array($roi['ans_rois']) && count($roi['ans_rois']) >= 2) {
                // 복합 다답형 대표 이미지 복원
                $compositeSubCrops = [];
                foreach ($roi['ans_rois'] as $arIdx => $ar) {
                    if (!isset($ar['x'], $ar['y'], $ar['w'], $ar['h'])) continue;
                    $arW = $ar['w'] * $scaleX;
                    $arH = $ar['h'] * $scaleY;
                    $arCx = ($ar['x'] * $scaleX) + ($arW / 2);
                    $arCy = ($ar['y'] * $scaleY) + ($arH / 2);
                    $arNewW = $arW * 1.15;
                    $arNewH = $arH * 1.15;
                    $arNewX = max(0, min($arCx - ($arNewW / 2), $imgW - 10));
                    $arNewY = max(0, min($arCy - ($arNewH / 2), $imgH - 10));
                    $arNewW = max(10, min($arNewW, $imgW - $arNewX));
                    $arNewH = max(10, min($arNewH, $imgH - $arNewY));
                    $arCropRes = @imagecrop($srcImage, ['x' => (int)$arNewX, 'y' => (int)$arNewY, 'width' => (int)$arNewW, 'height' => (int)$arNewH]);
                    if ($arCropRes === false) $arCropRes = imagecreatetruecolor(10, 10);
                    $compositeSubCrops[] = $arCropRes;
                }
                $safeItemKey = str_replace(['-', ' '], ['_', ''], $itemId);
                $repFileName = sprintf("student_%d_item_%s_p%d_%s.jpg", $studentId, $safeItemKey, $targetPage, bin2hex(random_bytes(8)));
                $repSavePath = $cropDir . $repFileName;
                if (!empty($compositeSubCrops)) {
                    $pad = 6;
                    $combinedW = array_sum(array_map('imagesx', $compositeSubCrops)) + ($pad * (count($compositeSubCrops) + 1));
                    $maxH = max(array_map('imagesy', $compositeSubCrops));
                    $combinedH = $maxH + ($pad * 2);
                    $combinedRes = imagecreatetruecolor($combinedW, $combinedH);
                    $bgCol = imagecolorallocate($combinedRes, 248, 250, 252);
                    imagefill($combinedRes, 0, 0, $bgCol);
                    $borderCol = imagecolorallocate($combinedRes, 203, 213, 225);
                    $curX = $pad;
                    foreach ($compositeSubCrops as $ci => $subCr) {
                        $sW = imagesx($subCr);
                        $sH = imagesy($subCr);
                        imagecopy($combinedRes, $subCr, $curX, $pad, 0, 0, $sW, $sH);
                        imagerectangle($combinedRes, $curX - 1, $pad - 1, $curX + $sW, $pad + $sH, $borderCol);
                        imagedestroy($subCr);
                        $curX += $sW + $pad;
                    }
                    if (imagejpeg($combinedRes, $repSavePath, 85)) {
                        $createdFiles[] = $repSavePath;
                    }
                    imagedestroy($combinedRes);
                }
                $cropUrl = "/public/uploads/crops/{$assignmentId}/" . $repFileName;
            } else {
                $targetRoi = $roi['ans_roi'] ?? $roi['num_roi'] ?? $roi;
                if (!isset($targetRoi['x'], $targetRoi['y'], $targetRoi['w'], $targetRoi['h'])) continue;

                $w = $targetRoi['w'] * $scaleX;
                $h = $targetRoi['h'] * $scaleY;
                $cx = ($targetRoi['x'] * $scaleX) + ($w / 2);
                $cy = ($targetRoi['y'] * $scaleY) + ($h / 2);
                
                $newW = $w * 1.15;
                $newH = $h * 1.15;
                $newX = max(0, min($cx - ($newW / 2), $imgW - 10));
                $newY = max(0, min($cy - ($newH / 2), $imgH - 10));
                $newW = max(10, min($newW, $imgW - $newX));
                $newH = max(10, min($newH, $imgH - $newY));

                $cropRes = @imagecrop($srcImage, ['x' => (int)$newX, 'y' => (int)$newY, 'width' => (int)$newW, 'height' => (int)$newH]);
                if ($cropRes === false) {
                    $cropRes = imagecreatetruecolor(10, 10);
                }

                $safeItemKey = str_replace(['-', ' '], ['_', ''], $itemId);
                $cropFileName = sprintf("student_%d_item_%s_p%d_%s.jpg", $studentId, $safeItemKey, $targetPage, bin2hex(random_bytes(8)));
                $cropSavePath = $cropDir . $cropFileName;
                if (imagejpeg($cropRes, $cropSavePath, 90)) {
                    $createdFiles[] = $cropSavePath;
                }
                imagedestroy($cropRes);

                $cropUrl = "/public/uploads/crops/{$assignmentId}/" . $cropFileName;
            }

            $fullImageUrl = $pageOriginalUrls[$targetPage] ?? '';
            $currDriveId = $pageDriveMap[$targetPage] ?? null;

            if (is_array($reconstructedResults)) {
                foreach ($reconstructedResults as &$resItem) {
                    $resId = (string)($resItem['display_num'] ?? $resItem['id'] ?? $resItem['item_id'] ?? '');
                    $isMatch = ($resId === $itemId);
                    if (!$isMatch && empty($subId) && ($resId === (string)$rawId)) {
                        $isMatch = true;
                    }
                    if ($isMatch) {
                        $resItem['crop_url']   = $cropUrl;
                        $resItem['image_path'] = $fullImageUrl;
                        if ($currDriveId) {
                            $resItem['drive_file_id'] = $currDriveId;
                        } else {
                            unset($resItem['drive_file_id']);
                        }
                    }
                }
                unset($resItem);
            }
        }

        // ROI 목록에 없는 잔여 항목도 해당 쪽 이미지가 없으면 죽은 경로 정리
        if (is_array($reconstructedResults)) {
            foreach ($reconstructedResults as &$resItem) {
                $rp = max(1, (int)($resItem['page'] ?? 1));
                if (empty($pageImages[$rp])) {
                    $resItem['crop_url'] = '';
                    $resItem['image_path'] = '';
                    unset($resItem['drive_file_id']);
                    $missingPages[$rp] = true;
                }
            }
            unset($resItem);
        }

        if (!empty($missingPages)) {
            ksort($missingPages);
            $missingImageStudents[] = [
                'student_id'    => (int)$studentId,
                'name'          => $studentName,
                'missing_pages' => array_keys($missingPages)
            ];
        }

        // 메모리 해제
        foreach ($pageImages as $imgHandle) {
            if (is_resource($imgHandle) || (is_object($imgHandle) && $imgHandle instanceof GdImage)) {
                imagedestroy($imgHandle);
            }
        }

        // 미검수/미판독 문항이 남아있는 경우에만 is_reviewed = 0, 이미 모두 채점 완료되었으면 1로 복원
        $hasPendingItem = false;
        if (is_array($reconstructedResults)) {
            foreach ($reconstructedResults as $resItem) {
                $st = $resItem['status'] ?? null;
                if (!empty($resItem['needs_review']) || !empty($resItem['is_pending']) || $st === 'pending') {
                    $hasPendingItem = true;
                    break;
                }
            }
        }
        $restoredIsReviewed = $hasPendingItem ? 0 : 1;

        $preparedStudents[] = [
            'student_id'  => $studentId,
            'total_score' => $student['total_score'],
            'is_reviewed' => $restoredIsReviewed,
            'raw_results' => json_encode($reconstructedResults, JSON_UNESCAPED_UNICODE)
        ];
    }

    $restoredCount = count($preparedStudents);
    $totalRows = count($studentRows);

    if ($restoredCount === 0 && empty($existingStudentIds)) {
        throw new Exception("복원 가능한 학생 데이터가 0건입니다. (" . implode(', ', array_slice($unmatchedStudents, 0, 5)) . ")");
    }

    // 모든 준비 완료 후 짧은 DB 트랜잭션으로 일괄 반영 (항상 'in_progress'로 복원)
    $pdo->beginTransaction();

    $statusStmt = $pdo->prepare("UPDATE assignments SET status = 'in_progress' WHERE id = :assign_id AND status = 'completed'");
    $statusStmt->execute(['assign_id' => $assignmentId]);
    if ($statusStmt->rowCount() === 0) {
        throw new Exception("평가 상태가 변경되어 복원을 완료할 수 없습니다.");
    }

    $delStmt = $pdo->prepare("DELETE FROM exam_results WHERE assignment_id = :assign_id AND student_id = :student_id");
    $insStmt = $pdo->prepare("
        INSERT INTO exam_results (assignment_id, student_id, total_score, is_reviewed, raw_results, submitted_at) 
        VALUES (:assign_id, :student_id, :total_score, :is_reviewed, :raw_results, NOW())
    ");

    foreach ($preparedStudents as $ps) {
        $delStmt->execute(['assign_id' => $assignmentId, 'student_id' => $ps['student_id']]);
        $insStmt->execute([
            'assign_id'   => $assignmentId,
            'student_id'  => $ps['student_id'],
            'total_score' => $ps['total_score'],
            'is_reviewed' => $ps['is_reviewed'],
            'raw_results' => $ps['raw_results']
        ]);
    }

    $commitUncertain = true;
    $pdo->commit();
    $commitUncertain = false;

    $msg = "총 {$restoredCount}명의 채점 데이터가 진행 중 상태로 복원되었습니다.";
    if (!empty($missingImageStudents)) {
        $names = implode(', ', array_map(static function ($m) {
            return $m['name'] . '(' . implode(',', $m['missing_pages']) . '쪽)';
        }, $missingImageStudents));
        $msg = "진행 중으로 복원 완료 (이미지 누락 " . count($missingImageStudents) . "명: {$names}). 누락 학생의 기존 시트 채점 기록은 우선 유지되었습니다.";
    }

    jsonSuccess([
        'restored_count'         => $restoredCount,
        'total_count'            => $totalRows,
        'missing_image_students' => $missingImageStudents,
        'unmatched_students'     => $unmatchedStudents
    ], $msg);

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        try {
            $pdo->rollBack();
        } catch (Throwable $ignore) {}
    }
    if (!$commitUncertain && !empty($createdFiles)) {
        foreach ($createdFiles as $cf) {
            if (is_file($cf)) @unlink($cf);
        }
    }
    jsonError('복원 실패: ' . safeExceptionMessage($e));
} finally {
    if ($lockAcquired) {
        try {
            $relStmt = $pdo->prepare("SELECT RELEASE_LOCK(:ln)");
            $relStmt->execute(['ln' => $lockName]);
        } catch (Throwable $ignore) {}
    }
}
