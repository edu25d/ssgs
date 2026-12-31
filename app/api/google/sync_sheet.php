<?php
/**
 * api/google/sync_sheet.php
 * 평가 마감 처리: 구글 시트로 최종 점수 동기화, 제로-PII 드라이브 원본 백업 및 로컬 이미지 완전 파기
 */

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/privacy_helper.php';
require_once APP_ROOT . '/includes/google/google_drive_helper.php';

$userId = requireTeacherAuth();
requireNonDemo('구글 시트 동기화');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('POST 요청만 허용됩니다.', 405);
}

$sessionNamesCache = $_SESSION['sheet_student_names'] ?? [];
session_write_close();

// 일괄 업로드 타임아웃 방지 (3분)
@set_time_limit(180);

$input = getJsonInput();
if (empty($input)) {
    $input = $_POST;
}

$assignId = (int)($input['assign_id'] ?? $input['assignment_id'] ?? 0);

if (!$assignId) {
    jsonError('평가 ID가 누락되었습니다.');
}

$lockName = "ssg_assign_lifecycle_{$assignId}";
$lockAcquired = false;

try {
    $lockStmt = $pdo->prepare("SELECT GET_LOCK(:ln, 0)");
    $lockStmt->execute(['ln' => $lockName]);
    $lockAcquired = ((int)$lockStmt->fetchColumn() === 1);
    if (!$lockAcquired) {
        throw new Exception("이미 이 평가의 보관 또는 복원 작업이 진행 중입니다. 잠시 후 다시 시도해주세요.");
    }

    $accessToken = getValidAccessToken($pdo, $userId);
    if (!$accessToken) {
        throw new Exception("구글 연동이 만료되었거나 연결되어 있지 않습니다.");
    }

    $stmt = $pdo->prepare("
        SELECT 
            a.status,
            t.title AS exam_name, 
            t.roi_data,
            t.pages_data,
            t.image_path,
            c.id AS class_id,
            c.sheet_id, 
            c.class_name, 
            c.class_salt,
            c.drive_folder_id,
            u.google_root_folder_id
        FROM assignments a
        JOIN templates t ON a.template_id = t.id
        JOIN classes c ON a.class_id = c.id
        JOIN users u ON c.user_id = u.id
        WHERE a.id = :assign_id AND c.user_id = :user_id
    ");
    $stmt->execute([
        'assign_id' => $assignId,
        'user_id'   => $userId
    ]);
    $assignInfo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$assignInfo || empty($assignInfo['sheet_id'])) {
        throw new Exception("연동된 구글 시트 정보를 찾을 수 없습니다.");
    }

    if (($assignInfo['status'] ?? '') === 'completed') {
        throw new Exception("이미 보관(마감) 완료된 평가입니다.");
    }

    $examName      = $assignInfo['exam_name'];
    $spreadsheetId = $assignInfo['sheet_id'];
    $classFolderId = !empty($assignInfo['drive_folder_id']) ? $assignInfo['drive_folder_id'] : $assignInfo['google_root_folder_id'];

    if (!$classFolderId) {
        throw new Exception("학급 구글 드라이브 폴더 정보를 찾을 수 없습니다.");
    }

    // 1단계: 구글 드라이브 폴더 계층 확보 ({classFolderId} -> 'sheet' -> {$examName})
    $sheetFolderId = getOrCreateDriveFolder($accessToken, 'sheet', $classFolderId);
    if (!$sheetFolderId) {
        throw new Exception("드라이브 'sheet' 폴더 생성에 실패했습니다.");
    }

    $examFolderId = getOrCreateDriveFolder($accessToken, $examName, $sheetFolderId);
    if (!$examFolderId) {
        throw new Exception("드라이브 시험 폴더 [{$examName}] 생성에 실패했습니다.");
    }

    // Phase 3: 교사 구글 시트에서 학생 실명 명단 조회 (SSOT 연동)
    $classId   = (int)$assignInfo['class_id'];
    $classSalt = !empty($assignInfo['class_salt']) ? $assignInfo['class_salt'] : getOrCreateClassSalt($pdo, $classId);
    $sheetStudentLookup = []; // hash => realName

    $sheetUrl = "https://sheets.googleapis.com/v4/spreadsheets/" . urlencode($spreadsheetId) . "/values/A5:B55";
    $ch = curl_init($sheetUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $sheetRes = curl_exec($ch);
    $sheetCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($sheetCode === 200) {
        $sheetJson = json_decode($sheetRes, true);
        $values = $sheetJson['values'] ?? [];
        foreach ($values as $row) {
            $stName = trim($row[0] ?? '');
            if (empty($stName)) continue;
            $stHash = makeStudentHash($classSalt, $stName);
            $sheetStudentLookup[$stHash] = $stName;
        }
    }

    if (empty($sheetStudentLookup) && !empty($sessionNamesCache[$classId]) && is_array($sessionNamesCache[$classId])) {
        $sheetStudentLookup = $sessionNamesCache[$classId];
    }

    // 2단계: 채점 결과 전체 조회 (가명 student_hash 조회)
    $resStmt = $pdo->prepare("
        SELECT 
            e.id AS result_id, 
            e.student_id,
            s.student_hash,
            e.total_score, 
            e.raw_results
        FROM exam_results e
        LEFT JOIN students s ON e.student_id = s.id
        WHERE e.assignment_id = :assign_id
        ORDER BY e.id ASC
    ");
    $resStmt->execute(['assign_id' => $assignId]);
    $results = $resStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($results)) {
        throw new Exception("마감할 채점 결과 데이터가 존재하지 않습니다.");
    }

    // 구글 시트 실명 매핑 주입 (실명 미매칭 시 가명 폴백 금지 — 즉시 중단)
    $missingNameCount = 0;
    foreach ($results as &$r) {
        $sh = $r['student_hash'] ?? '';
        if ($sh === '' || !isset($sheetStudentLookup[$sh]) || trim((string)$sheetStudentLookup[$sh]) === '') {
            $missingNameCount++;
        } else {
            $r['student_name'] = $sheetStudentLookup[$sh];
        }
    }
    unset($r);

    if ($missingNameCount > 0) {
        throw new Exception("구글 시트에서 학생 실명({$missingNameCount}명)을 확인하지 못해 보관을 중단했습니다. 학급 시트 연동 상태를 확인한 뒤 다시 시도해주세요.");
    }

    // 드라이브 기존 파일 목록 조회 (내용 MD5 해시 일치 시에만 재사용)
    $existingFilesMap = listDriveFilesInFolder($accessToken, $examFolderId);

    // 3단계: 학생별 마스킹 시험지 원본을 제로-PII 가명 파일명으로 드라이브 백업 업로드 (초고속 병렬 처리)
    $origDir = APP_ROOT . '/public/uploads/originals/' . $assignId;
    $uploadQueue = [];
    $reusedDriveIds = [];
    $verifiedLocalOrigPaths = [];
    $verifiedLocalCropPaths = [];
    $studentPageMeta = []; // studentId => [ pNum => queueKey ]

    if (is_dir($origDir)) {
        foreach ($results as $res) {
            $studentId = (int)$res['student_id'];
            $hashKey = substr(hash('sha256', (string)$studentId . '_' . (string)$assignId), 0, 10);
            $pageFileMap = [];

            // 3-1. raw_results에 저장된 실제 image_path 우선 수집 (난수 토큰/구버전 모두 대응)
            $rawArr = is_string($res['raw_results'] ?? null)
                ? json_decode($res['raw_results'], true)
                : ($res['raw_results'] ?? []);
            $rawItems = is_array($rawArr) ? ($rawArr['items'] ?? $rawArr) : [];
            if (is_array($rawItems)) {
                foreach ($rawItems as $it) {
                    if (!is_array($it)) continue;
                    $cropUrl = (string)($it['crop_url'] ?? '');
                    if ($cropUrl !== '' && strpos($cropUrl, "/public/uploads/crops/{$assignId}/") === 0) {
                        $verifiedLocalCropPaths[APP_ROOT . $cropUrl] = true;
                    }
                    $imgPath = (string)($it['image_path'] ?? '');
                    if ($imgPath === '' || strpos($imgPath, '/public/uploads/originals/') !== 0) continue;
                    $localPath = APP_ROOT . $imgPath;
                    if (file_exists($localPath)) {
                        $pNum = max(1, (int)($it['page'] ?? 1));
                        if (!isset($pageFileMap[$pNum])) {
                            $pageFileMap[$pNum] = $localPath;
                        }
                    }
                }
            }

            // 3-2. 디스크 파일명 패턴 폴백 (구버전 {studentId}.jpg / {studentId}_p{n}.jpg + 난수 {studentId}_{token}.jpg)
            $candidates = array_merge(
                file_exists($origDir . '/' . $studentId . '.jpg') ? [$origDir . '/' . $studentId . '.jpg'] : [],
                glob($origDir . '/' . $studentId . '_*.jpg') ?: [],
                file_exists($origDir . '/student_restored_' . $studentId . '.jpg') ? [$origDir . '/student_restored_' . $studentId . '.jpg'] : [],
                glob($origDir . '/student_restored_' . $studentId . '_*.jpg') ?: []
            );
            foreach ($candidates as $cPath) {
                if (!is_file($cPath)) continue;
                $bName = basename($cPath);
                if (preg_match('/_p(\d+)\.jpg$/', $bName, $m)) {
                    $pNum = (int)$m[1];
                } else {
                    $pNum = 1;
                }
                if (!isset($pageFileMap[$pNum])) {
                    $pageFileMap[$pNum] = $cPath;
                }
            }

            ksort($pageFileMap);
            $isMulti = count($pageFileMap) > 1;
            foreach ($pageFileMap as $pNum => $fPath) {
                $qKey = "{$studentId}_{$pNum}";
                $driveName = ($isMulti || preg_match('/_p\d+\.jpg$/', basename($fPath)))
                    ? sprintf("%s_s_%s_p%d.jpg", $examName, $hashKey, $pNum)
                    : sprintf("%s_s_%s.jpg", $examName, $hashKey);
                $localMd5 = @md5_file($fPath) ?: '';
                $existingMeta = $existingFilesMap[$driveName] ?? null;
                if (is_array($existingMeta) && !empty($existingMeta['id']) && $localMd5 !== '' && $existingMeta['md5'] === $localMd5) {
                    $reusedDriveIds[$qKey] = $existingMeta['id'];
                    $verifiedLocalOrigPaths[$fPath] = true;
                } else {
                    $uploadQueue[] = [
                        'key'      => $qKey,
                        'path'     => $fPath,
                        'name'     => $driveName,
                        'parentId' => $examFolderId
                    ];
                }
                $studentPageMeta[$studentId][$pNum] = $qKey;
            }
        }
    }

    // 드라이브 초고속 병렬 업로드 실행 (배치 6건, 재시도 시 기존 파일 재사용)
    $freshUploadedIds = !empty($uploadQueue) ? uploadDriveFilesParallel($accessToken, $uploadQueue, 6) : [];
    $uploadedIds = array_merge($reusedDriveIds, $freshUploadedIds);

    // 모든 원본 파일이 드라이브에 실제로 업로드되었는지 검증 (실패 시 로컬 원본 파기 차단)
    if (!empty($uploadQueue)) {
        $failedUploads = 0;
        foreach ($uploadQueue as $uq) {
            $qKey = $uq['key'];
            if (empty($uploadedIds[$qKey])) {
                $failedUploads++;
            }
        }
        if ($failedUploads > 0) {
            throw new Exception("구글 드라이브 원본 백업 중 {$failedUploads}건이 실패하여 보관을 중단했습니다. 서버 원본 파일은 안전하게 보존되었습니다.");
        }
        foreach ($uploadQueue as $uq) {
            if (!empty($uq['path'])) {
                $verifiedLocalOrigPaths[$uq['path']] = true;
            }
        }
    }

    // 장시간 업로드 후 토큰 만료 대비 재확인
    $refreshedToken = getValidAccessToken($pdo, $userId);
    if ($refreshedToken) {
        $accessToken = $refreshedToken;
    }

    // 업로드된 드라이브 ID들을 학생 채점 결과 객체 및 DB에 주입
    foreach ($results as &$res) {
        $studentId = (int)$res['student_id'];
        $resultId  = (int)$res['result_id'];
        
        $pageMap = $studentPageMeta[$studentId] ?? [];
        $pageDriveMap = [];
        $primaryDriveFileId = null;

        foreach ($pageMap as $pNum => $qKey) {
            $fId = $uploadedIds[$qKey] ?? null;
            if ($fId) {
                $pageDriveMap[$pNum] = $fId;
                if (!$primaryDriveFileId || $pNum === 1) {
                    $primaryDriveFileId = $fId;
                }
            }
        }

        if ($primaryDriveFileId) {
            $res['drive_file_id'] = $primaryDriveFileId;

            $rawArr = is_string($res['raw_results'] ?? null)
                ? json_decode($res['raw_results'], true)
                : ($res['raw_results'] ?? []);

            if (is_array($rawArr)) {
                foreach ($rawArr as &$item) {
                    $itemPage = (int)($item['page'] ?? 1);
                    $itemDriveId = $pageDriveMap[$itemPage] ?? $primaryDriveFileId;
                    $item['drive_file_id'] = $itemDriveId;
                    $item['image_path']    = 'drive:' . $itemDriveId;
                }
                unset($item);

                $updatedRawJson = json_encode($rawArr, JSON_UNESCAPED_UNICODE);
                $res['raw_results'] = $updatedRawJson;

                // DB의 exam_results 레코드 즉시 갱신 (마감 후 expand_crop.php 지원)
                $upResStmt = $pdo->prepare("UPDATE exam_results SET raw_results = :raw WHERE id = :id");
                $upResStmt->execute(['raw' => $updatedRawJson, 'id' => $resultId]);
            }
        }
    }
    unset($res);

    // 4단계: 문항별 메타데이터 추출 + 빈 시험지 문항 크롭 드라이브 업로드 후 구글 시트에 최종 기록
    $cropWarnings = [];
    $questionMeta = buildSheetQuestionMetadataAndUploadCrops($accessToken, $examFolderId, $assignInfo, $results, $existingFilesMap, $cropWarnings);
    $syncResult = writeExamScoresToSheet($accessToken, $spreadsheetId, $examName, $results, $questionMeta);
    if (!$syncResult) {
        throw new Exception("구글 시트 데이터 전송에 실패했습니다.");
    }

    $sheetGid = is_array($syncResult) ? ($syncResult['sheet_gid'] ?? null) : null;

    // 5단계: 검증 완료된 로컬 원본 및 연결된 크롭 파일만 안전 파기 (미검증 파일 삭제 방지)
    $cropsDir = APP_ROOT . '/public/uploads/crops/' . $assignId;
    foreach (array_keys($verifiedLocalCropPaths) as $cFile) {
        if (is_file($cFile)) @unlink($cFile);
    }
    if (is_dir($cropsDir)) {
        @rmdir($cropsDir); // 비어 있을 때만 제거
    }

    foreach (array_keys($verifiedLocalOrigPaths) as $oFile) {
        if (is_file($oFile)) @unlink($oFile);
    }
    if (is_dir($origDir)) {
        @rmdir($origDir); // 비어 있을 때만 제거
    }

    // sheet_gid 컬럼 부재 시 자동 추가 (Self-Healing)
    try {
        $pdo->query("SELECT sheet_gid FROM assignments LIMIT 1");
    } catch (Exception $e) {
        $pdo->exec("ALTER TABLE assignments ADD COLUMN sheet_gid VARCHAR(64) NULL DEFAULT NULL");
    }

    // 평가 상태 'completed' 및 sheet_gid 저장
    $upStmt = $pdo->prepare("UPDATE assignments SET status = 'completed', sheet_gid = :sheet_gid WHERE id = :id");
    $upStmt->execute([
        'sheet_gid' => $sheetGid !== null ? (string)$sheetGid : null,
        'id'        => $assignId
    ]);

    $doneMsg = '평가가 성공적으로 마감되었으며, 학생 시험지 원본이 구글 드라이브에 안전하게 비식별 백업되고 서버 디스크에서 완전 파기되었습니다.';
    if (!empty($cropWarnings)) {
        $doneMsg .= ' (주의: ' . implode(' ', $cropWarnings) . ')';
    }
    jsonSuccess(['warnings' => $cropWarnings], $doneMsg);

} catch (Exception $e) {
    jsonError('마감 오류: ' . safeExceptionMessage($e));
} finally {
    if ($lockAcquired) {
        try {
            $relStmt = $pdo->prepare("SELECT RELEASE_LOCK(:ln)");
            $relStmt->execute(['ln' => $lockName]);
        } catch (Throwable $ignore) {}
    }
}
