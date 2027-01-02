<?php
/**
 * views/templates/upload.php
 * 새 평가지 템플릿 등록 뷰 (PDF 고해상도 변환 & 다중 이미지 순차/순서 재정렬 지원)
 */

ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);

require_once dirname(__DIR__, 2) . '/config/db.php';
require_once APP_ROOT . '/includes/common/auth.php';
require_once APP_ROOT . '/includes/common/utils.php';

$userId = requireTeacherAuth();
requireNonDemo('평가지 템플릿 등록');
$username = $_SESSION['username'] ?? ('user_' . $userId);

$errorMessage = '';

// POST 처리: 단일 이미지 레거시 전송 및 AJAX 멀티파트 전송 통합 처리
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjax = (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
           || (!empty($_POST['is_ajax']));

    // post_max_size 초과 시 PHP가 $_POST와 $_FILES를 모두 비움
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > 0 && empty($_POST) && empty($_FILES)) {
        $err = "업로드 용량이 서버 허용 한도(post_max_size)를 초과했습니다. (전송 크기: " . round($contentLength / 1048576, 1) . "MB)";
        if ($isAjax) {
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => $err], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $errorMessage = $err;
    } else {
    $title = trim($_POST['title'] ?? '');

    if (!$title) {
        if ($isAjax) {
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => '평가지 제목은 필수입니다.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $errorMessage = "평가지 제목은 필수입니다.";
    } else {
        $uploadDir = APP_ROOT . "/template/images/{$username}/";
        if (!is_dir($uploadDir)) {
            @mkdir($uploadDir, 0755, true);
        }

        $pagesData = [];
        $firstWebPath = '';
        $pageCount = (int)($_POST['page_count'] ?? 0);
        $uploadErrDetail = '';

        // 1. 다중 페이지 멀티파트 수신 (page_file_0, page_file_1 ...)
        if ($pageCount > 0) {
            $pagesMeta = json_decode($_POST['pages_meta'] ?? '[]', true) ?: [];

            for ($i = 0; $i < $pageCount; $i++) {
                $fileKey = "page_file_{$i}";
                if (isset($_FILES[$fileKey]) && $_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) {
                    $errCode = (int)$_FILES[$fileKey]['error'];
                    if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
                        $uploadErrDetail = ($i + 1) . "쪽 이미지 파일 크기가 서버 단일 파일 제한(upload_max_filesize)을 초과했습니다.";
                    } else {
                        $uploadErrDetail = ($i + 1) . "쪽 파일 업로드 오류(코드: {$errCode})가 발생했습니다.";
                    }
                }
                if (isset($_FILES[$fileKey]) && $_FILES[$fileKey]['error'] === UPLOAD_ERR_OK) {
                    $ext = strtolower(pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION)) ?: 'jpg';
                    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) $ext = 'jpg';

                    $fileName = 'tpl_' . time() . '_' . uniqid() . "_p" . ($i + 1) . '.' . $ext;
                    $targetPath = $uploadDir . $fileName;
                    $webPath = "/template/images/{$username}/" . $fileName;

                    if (move_uploaded_file($_FILES[$fileKey]['tmp_name'], $targetPath)) {
                        $meta = $pagesMeta[$i] ?? [];
                        $pageUid = (string)($meta['page_uid'] ?? ('p_' . ($i + 1) . '_' . substr(uniqid(), -4)));
                        $pageTitle = (string)($meta['title'] ?? (($i + 1) . '쪽'));
                        
                        $imgSize = @getimagesize($targetPath);
                        $w = $imgSize ? $imgSize[0] : (int)($meta['width'] ?? 1200);
                        $h = $imgSize ? $imgSize[1] : (int)($meta['height'] ?? 1700);

                        $pagesData[] = [
                            'page_uid'   => $pageUid,
                            'page_num'   => $i + 1,
                            'title'      => $pageTitle,
                            'image_path' => $webPath,
                            'width'      => $w,
                            'height'     => $h
                        ];

                        if ($i === 0) {
                            $firstWebPath = $webPath;
                        }
                    }
                }
            }
        } 
        // 2. 단일 파일 레거시 폼 전송 호환 (template_image)
        elseif (isset($_FILES['template_image']) && $_FILES['template_image']['error'] === UPLOAD_ERR_OK) {
            $fileExt = strtolower(pathinfo($_FILES['template_image']['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
            if (in_array($fileExt, $allowedExts)) {
                $fileName = 'tpl_' . time() . '_' . uniqid() . '.' . $fileExt;
                $targetPath = $uploadDir . $fileName;
                $webPath = "/template/images/{$username}/" . $fileName;

                if (move_uploaded_file($_FILES['template_image']['tmp_name'], $targetPath)) {
                    $imgSize = @getimagesize($targetPath);
                    $firstWebPath = $webPath;
                    $pagesData[] = [
                        'page_uid'   => 'p_1_' . substr(uniqid(), -4),
                        'page_num'   => 1,
                        'title'      => '1쪽',
                        'image_path' => $webPath,
                        'width'      => $imgSize ? $imgSize[0] : 1200,
                        'height'     => $imgSize ? $imgSize[1] : 1700
                    ];
                }
            }
        }

        if (empty($pagesData) || empty($firstWebPath)) {
            $err = $uploadErrDetail ?: "유효한 평가지 파일이 업로드되지 않았습니다.";
            if ($isAjax) {
                if (ob_get_length()) ob_clean();
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'error' => $err], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $errorMessage = $err;
        } else {
            $pagesJson = json_encode($pagesData, JSON_UNESCAPED_UNICODE);

            $stmt = $pdo->prepare("
                INSERT INTO templates (user_id, title, image_path, pages_data, roi_data, created_at) 
                VALUES (:u, :t, :p, :pages, '[]', NOW())
            ");
            $stmt->execute([
                'u'     => $userId,
                't'     => $title,
                'p'     => $firstWebPath,
                'pages' => $pagesJson
            ]);

            $templateId = (int)$pdo->lastInsertId();

            $autoAiExtracted = false;

            // 3. AI 자동 문항 & ROI 추출 처리 (PDF 업로드 시)
            if (!empty($_POST['ai_auto_extract']) && isset($_FILES['original_pdf']) && $_FILES['original_pdf']['error'] === UPLOAD_ERR_OK) {
                $origExt = strtolower(pathinfo($_FILES['original_pdf']['name'], PATHINFO_EXTENSION));
                $origPdfName = "tpl_{$templateId}_original.pdf";
                $origPdfPath = $uploadDir . $origPdfName;
                if ($origExt === 'pdf' && move_uploaded_file($_FILES['original_pdf']['tmp_name'], $origPdfPath)) {
                    // 방안 A: 클라이언트 PDF.js에서 추출한 정밀 글리프(괄호/번호) 데이터 수신 및 영구 캐시 보존
                    $pageGlyphs = [];
                    if (!empty($_POST['page_glyphs'])) {
                        $pageGlyphs = json_decode($_POST['page_glyphs'], true) ?: [];
                        $glyphsPath = $uploadDir . "tpl_{$templateId}_glyphs.json";
                        file_put_contents($glyphsPath, json_encode($pageGlyphs, JSON_UNESCAPED_UNICODE));
                    }

                    require_once APP_ROOT . '/includes/common/upstage.php';
                    $upstageData = parseDocumentWithUpstage($origPdfPath);
                    if ($upstageData) {
                        $extractedRois = extractRoisFromUpstageData($upstageData, $pagesData, $pageGlyphs);
                        $privacyMaskRois = detectStudentInfoMaskRois($upstageData, $pagesData, $pageGlyphs);

                        // privacy_mask_data는 ROI 추출 성공 여부와 무관하게 항상 저장
                        $maskJson = !empty($privacyMaskRois) ? json_encode($privacyMaskRois, JSON_UNESCAPED_UNICODE) : null;
                        $upStmt = $pdo->prepare("UPDATE templates SET privacy_mask_data = :mask WHERE id = :id");
                        $upStmt->execute(['mask' => $maskJson, 'id' => $templateId]);

                        // [Phase 2] 정답표(이원목적분류표) 함께 업로드된 경우 파싱 및 ROI 즉시 바인딩
                        $parsedAnswers = [];
                        if (isset($_FILES['answer_key_file']) && $_FILES['answer_key_file']['error'] === UPLOAD_ERR_OK) {
                            require_once APP_ROOT . '/includes/common/answer_key_parser.php';
                            $ansKeyExt = strtolower(pathinfo($_FILES['answer_key_file']['name'], PATHINFO_EXTENSION));
                            $allowedAnsExts = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];
                            if (in_array($ansKeyExt, $allowedAnsExts, true)) {
                                $ansKeyTmp = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . "ssg_anskey_{$templateId}_" . bin2hex(random_bytes(8)) . '.' . $ansKeyExt;
                                if (move_uploaded_file($_FILES['answer_key_file']['tmp_name'], $ansKeyTmp)) {
                                    try {
                                        $parsedAnswers = parseAnswerKeyPdf($ansKeyTmp);
                                    } finally {
                                        if (is_file($ansKeyTmp)) @unlink($ansKeyTmp);
                                    }
                                }
                            } else {
                                error_log("[Upload] Rejected disallowed answer_key_file extension: {$ansKeyExt}");
                            }
                        } elseif (!empty($_POST['answer_key_text'])) {
                            require_once APP_ROOT . '/includes/common/answer_key_parser.php';
                            $parsedAnswers = parseAnswerKeyText($_POST['answer_key_text']);
                        }

                        if (!empty($parsedAnswers) && !empty($extractedRois)) {
                            $extractedRois = bindAnswerKeyToRois($extractedRois, $parsedAnswers);
                        }

                        // 선잇기 문항 감지 시 Gemini Vision 자동 크롭 및 정밀 분석 실행 (문항 시작~다음 문항 직전 영역 분석)
                        try {
                            require_once APP_ROOT . '/includes/common/gemini_matching.php';
                            autoAnalyzeMatchingRoisServerSide($extractedRois, $pagesData);
                        } catch (Throwable $e) {
                            error_log("[Upload] autoAnalyzeMatchingRoisServerSide error: " . $e->getMessage());
                        }

                        if (!empty($extractedRois)) {
                            $initialRoi = json_encode($extractedRois, JSON_UNESCAPED_UNICODE);
                            $upStmt2 = $pdo->prepare("UPDATE templates SET roi_data = :roi WHERE id = :id");
                            $upStmt2->execute(['roi' => $initialRoi, 'id' => $templateId]);
                            $autoAiExtracted = true;
                        }
                    }
                }
            }

            $aiRequested = !empty($_POST['ai_auto_extract']) && isset($_FILES['original_pdf']) && $_FILES['original_pdf']['error'] === UPLOAD_ERR_OK;
            $aiWarning = ($aiRequested && !$autoAiExtracted)
                ? 'AI 문항 자동 인식에 실패했거나 인식된 문항이 없습니다. 에디터에서 [AI 영역 다시 인식]을 누르거나 수동으로 영역을 지정해주세요.'
                : null;

            if ($isAjax) {
                if (ob_get_length()) ob_clean();
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'success'           => true,
                    'template_id'       => $templateId,
                    'auto_ai_extracted' => $autoAiExtracted,
                    'ai_warning'        => $aiWarning,
                    'redirect'          => '/views/templates/editor.php?id=' . $templateId . ($autoAiExtracted ? '&ai=1' : '')
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            header("Location: /views/templates/editor.php?id=" . $templateId . ($autoAiExtracted ? '&ai=1' : ''));
            exit;
        }
    }
    }
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(getCsrfToken()) ?>">
    <title>새 평가지 템플릿 등록 - 쌤글라스</title>
    <script src="/public/js/csrf.js"></script>
    <link rel="stylesheet" href="/public/assets/css/theme-c.css?v=<?= @filemtime(APP_ROOT . '/public/assets/css/theme-c.css') ?: '1' ?>">
    <link rel="stylesheet" href="/public/assets/css/dashboard.css?v=<?= @filemtime(APP_ROOT . '/public/assets/css/dashboard.css') ?: '1' ?>">
    <!-- PDF.js CDN (Mozilla 공식) -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <script>
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
    </script>
    <style>
        :root {
            --primary: #1c60f2;
            --primary-hover: #123eb8;
            --primary-light: #e6f0ff;
            --primary-strong: #123eb8;
            --success: #15803d;
            --danger: #dc2626;
            --gray-100: #ebf1fa;
            --gray-200: #dce5f2;
            --gray-300: #c7d5e8;
            --gray-600: #5b6b82;
            --gray-800: #1e293b;
            --radius: 10px;
        }
        * { box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Pretendard", "Segoe UI", Roboto, sans-serif;
            background-color: var(--bg, #f4f7fb);
            margin: 0;
            padding: 0;
            color: var(--text, #1e293b);
        }
        .container { 
            background: white; 
            max-width: 680px; 
            margin: 0 auto; 
            padding: 35px; 
            border-radius: var(--radius); 
            box-shadow: 0 6px 24px rgba(0,0,0,0.08); 
            border: 1px solid var(--gray-300);
        }
        h2 { margin-top: 0; color: #1e293b; font-size: 1.6rem; text-align: center; font-weight: 800; }
        .subtitle { text-align: center; color: var(--gray-600); font-size: 0.95rem; margin-bottom: 25px; }
        
        .form-group { margin-bottom: 24px; }
        label { display: block; font-weight: 700; margin-bottom: 8px; color: #334155; font-size: 0.95rem; }
        input[type="text"] { 
            width: 100%; 
            padding: 13px 16px; 
            border: 1.5px solid #cbd5e1; 
            border-radius: 8px; 
            font-size: 1rem; 
            transition: border-color 0.2s;
        }
        input[type="text"]:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(13,110,253,0.15); }
        
        /* AI 안내 배너 및 토글 */
        .ai-banner {
            background: linear-gradient(135deg, var(--primary-light) 0%, var(--gray-100) 100%);
            border: 1.5px solid var(--gray-300);
            border-radius: 10px;
            padding: 14px 18px;
            margin-bottom: 22px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
        }
        .ai-banner-icon { font-size: 1.5rem; flex-shrink: 0; }
        .ai-banner-title { font-size: 0.95rem; font-weight: 800; color: var(--primary-strong); margin-bottom: 4px; }
        .ai-banner-desc { font-size: 0.85rem; color: var(--primary-strong); line-height: 1.5; }
        .ai-banner-desc strong { color: var(--primary-hover); }
        
        .ai-toggle-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #faf8f4;
            border: 1.5px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            margin-top: 14px;
        }
        .ai-toggle-label {
            font-size: 0.92rem;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .ai-badge {
            background: var(--primary);
            color: white;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.78rem;
            font-weight: 800;
        }
        .switch {
            position: relative;
            display: inline-block;
            width: 44px;
            height: 24px;
        }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider {
            position: absolute;
            cursor: pointer;
            top: 0; left: 0; right: 0; bottom: 0;
            background-color: #cbd5e1;
            transition: .3s;
            border-radius: 24px;
        }
        .slider:before {
            position: absolute;
            content: "";
            height: 18px;
            width: 18px;
            left: 3px;
            bottom: 3px;
            background-color: white;
            transition: .3s;
            border-radius: 50%;
        }
        input:checked + .slider { background-color: var(--primary); }
        input:checked + .slider:before { transform: translateX(20px); }
        
        /* 드롭존 영역 */
        .dropzone {
            border: 2px dashed #94a3b8;
            border-radius: 12px;
            padding: 32px 20px;
            text-align: center;
            background: #f8fafc;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .dropzone:hover, .dropzone.dragover {
            border-color: var(--primary);
            background: var(--primary-light);
        }
        .dropzone-icon { font-size: 2.8rem; margin-bottom: 8px; display: block; }
        .dropzone-text { font-size: 1.05rem; font-weight: 700; color: #1e293b; margin-bottom: 4px; }
        .dropzone-subtext { font-size: 0.85rem; color: #64748b; }

        /* 페이지 썸네일 스트립 */
        .pages-strip-container {
            margin-top: 20px;
            display: none;
        }
        .strip-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 12px;
        }
        .strip-title {
            font-size: 0.95rem;
            font-weight: 800;
            color: #1e293b;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .badge-count {
            background: #e2e8f0;
            color: #475569;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.8rem;
            font-weight: 700;
        }
        .btn-add-more {
            background: #faf8f4;
            border: 1px solid #cbd5e1;
            color: #334155;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.2s;
        }
        .btn-add-more:hover { background: #e2e8f0; }

        .pages-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(135px, 1fr));
            gap: 12px;
            max-height: 380px;
            overflow-y: auto;
            padding: 4px;
        }
        .page-card {
            background: white;
            border: 2px solid #cbd5e1;
            border-radius: 8px;
            padding: 8px;
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            box-shadow: 0 2px 5px rgba(0,0,0,0.04);
            transition: transform 0.15s, border-color 0.15s;
        }
        .page-card:hover { border-color: var(--primary); }
        .page-card.dragging { opacity: 0.4; border-color: #64748b; }
        .page-thumb-wrap {
            width: 100%;
            height: 160px;
            background: #f1f5f9;
            border-radius: 4px;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 6px;
        }
        .page-thumb {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
        .page-info {
            width: 100%;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .page-badge {
            font-size: 0.8rem;
            font-weight: 800;
            color: #0f172a;
            background: #e2e8f0;
            padding: 2px 6px;
            border-radius: 4px;
        }
        .page-actions {
            display: flex;
            gap: 3px;
        }
        .btn-tool {
            background: transparent;
            border: none;
            cursor: pointer;
            font-size: 0.85rem;
            padding: 2px 4px;
            border-radius: 4px;
            color: #64748b;
        }
        .btn-tool:hover { background: #fee2e2; color: #dc2626; }
        .btn-reorder:hover { background: #e0f2fe; color: #0284c7; }

        .btn-submit { 
            width: 100%; 
            padding: 15px; 
            background: var(--primary); 
            color: white; 
            border: none; 
            border-radius: 8px; 
            font-size: 1.05rem; 
            font-weight: 800; 
            cursor: pointer; 
            transition: background 0.2s; 
            margin-top: 20px;
        }
        .btn-submit:hover { background: var(--primary-hover); }
        .btn-submit:disabled { background: #94a3b8; cursor: not-allowed; }
        .btn-back { 
            display: block; 
            text-align: center; 
            margin-top: 16px; 
            color: var(--gray-600); 
            text-decoration: none; 
            font-size: 0.92rem; 
            font-weight: 600; 
        }
        .btn-back:hover { color: #1e293b; }
        .error { background: #fee2e2; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 20px; font-size: 0.92rem; font-weight: 600; }

        /* 로딩 오버레이 */
                /* 탭 네비게이션 스타일 */
        .upload-tabs {
            display: flex;
            gap: 10px;
            margin-bottom: 24px;
            border-bottom: 2px solid var(--gray-200);
            padding-bottom: 12px;
        }
        .upload-tab-btn {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 12px 10px;
            white-space: nowrap;
            background: #f8fafc;
            border: 1.5px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.92rem;
            font-weight: 700;
            color: #475569;
            cursor: pointer;
            transition: all 0.2s ease;
        }
        .upload-tab-btn:hover {
            background: var(--primary-light);
            border-color: var(--gray-300);
            color: var(--primary);
        }
        .upload-tab-btn.active {
            background: var(--primary);
            border-color: var(--primary);
            color: white;
            box-shadow: 0 3px 10px rgba(185,90,20,0.25);
        }
        .upload-tab-btn.active .tab-badge {
            background: rgba(255,255,255,0.28);
            color: white;
        }
        .tab-badge {
            font-size: 0.78rem;
            padding: 2px 6px;
            white-space: nowrap;
            flex-shrink: 0;
            border-radius: 12px;
            font-weight: 700;
            background: #e2e8f0;
            color: #475569;
            transition: all 0.2s;
        }
        .tab-badge.badge-registered {
            background: #dcfce7;
            color: #15803d;
        }
        .upload-tab-btn.active .tab-badge.badge-registered {
            background: #22c55e;
            color: white;
        }
        .tab-content {
            display: none;
        }
        .tab-content.active {
            display: block;
        }

        /* 정답표 서브탭 */
        .ans-subtabs {
            display: flex;
            gap: 8px;
            margin-bottom: 14px;
        }
        .ans-subtab-btn {
            padding: 8px 16px;
            border: 1.5px solid #cbd5e1;
            border-radius: 6px;
            background: #f8fafc;
            font-size: 0.88rem;
            font-weight: 700;
            color: #475569;
            cursor: pointer;
            transition: all 0.15s;
        }
        .ans-subtab-btn:hover { background: #e2e8f0; }
        .ans-subtab-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .ans-subtab-content { display: none; }
        .ans-subtab-content.active { display: block; }

        /* 정답표 등록 상태 요약 카드 */
        .status-card {
            background: #f0fdf4;
            border: 1.5px solid #86efac;
            border-radius: 8px;
            padding: 14px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 14px;
        }
        .status-card-info {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .status-card-icon { font-size: 1.8rem; }
        .status-card-title { font-size: 0.95rem; font-weight: 800; color: #166534; margin-bottom: 2px; }
        .status-card-desc { font-size: 0.82rem; color: #15803d; }
        .btn-card-reset {
            background: #fee2e2;
            border: 1px solid #fca5a5;
            color: #b91c1c;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            transition: 0.2s;
        }
        .btn-card-reset:hover { background: #fecaca; }

        .loading-overlay {
            position: fixed;
            top: 0; left: 0; width: 100%; height: 100vh;
            background: rgba(15, 23, 42, 0.7);
            backdrop-filter: blur(4px);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            color: white;
            display: none;
        }
        .spinner {
            width: 50px;
            height: 50px;
            border: 4px solid rgba(255,255,255,0.2);
            border-top-color: #60a5fa;
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
            margin-bottom: 16px;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        .loading-text { font-size: 1.15rem; font-weight: 800; }
        @media (max-width: 600px) {
            .container { padding: 24px 16px; }
            .upload-tabs { flex-direction: column; }
        }
        .loading-subtext { font-size: 0.88rem; color: #cbd5e1; margin-top: 6px; }

        /* C안 Stitch 통일 레이아웃 */
        .upload-shell-wrap {
            max-width: 1120px;
            margin: 0 auto;
            padding: 24px 28px;
        }
        .upload-top-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 16px;
        }
        .upload-top-left {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .upload-back-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 12px;
            border-radius: 8px;
            background: #ffffff;
            border: 1px solid var(--border-strong, #c7d5e8);
            color: var(--text, #1e293b);
            text-decoration: none;
            font-size: 0.86rem;
            font-weight: 700;
        }
        .upload-back-pill:hover {
            border-color: var(--primary);
            color: var(--primary-strong);
            background: var(--primary-light);
        }
        .upload-page-title {
            margin: 0;
            font-size: 1.3rem;
            font-weight: 800;
            color: var(--gray-900, #0f172a);
        }
        .upload-meta-card {
            background: #ffffff;
            border: 1px solid var(--border, #dce5f2);
            border-radius: 12px;
            padding: 18px 20px;
            margin-bottom: 16px;
            display: grid;
            grid-template-columns: 1fr auto;
            gap: 16px;
            align-items: end;
        }
        .upload-meta-card .form-group {
            margin-bottom: 0;
        }
        .upload-meta-card .ai-toggle-box {
            margin-top: 0;
            min-width: 280px;
            background: #f8fafd;
            border: 1px solid var(--border, #dce5f2);
            padding: 10px 14px;
            border-radius: 10px;
        }
        .ai-badge {
            background: var(--primary-light) !important;
            color: var(--primary-strong) !important;
            border: 1px solid var(--primary-border, #b3ceff);
        }
        .switch input:checked + .slider {
            background-color: var(--primary) !important;
        }
        .upload-two-col {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            align-items: stretch;
        }
        .upload-panel-card {
            background: #ffffff;
            border: 1px solid var(--border, #dce5f2);
            border-radius: 12px;
            padding: 18px 20px;
            display: flex;
            flex-direction: column;
        }
        .exam-subbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 41px;
            padding: 0 12px;
            background: #f1f5f9;
            border-radius: 9px;
            margin-bottom: 12px;
            font-size: 0.82rem;
            font-weight: 600;
            color: var(--text-muted, #5b6b82);
        }
        .upload-panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 14px;
        }
        .upload-panel-title {
            font-size: 1rem;
            font-weight: 800;
            color: var(--gray-900, #0f172a);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .upload-panel-badge {
            font-size: 0.76rem;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 999px;
            background: var(--gray-100);
            color: var(--text-muted, #5b6b82);
            border: 1px solid var(--border, #dce5f2);
        }
        .upload-panel-badge.ready {
            background: var(--primary-light);
            color: var(--primary-strong);
            border-color: var(--primary-border, #b3ceff);
        }
        .dropzone {
            background: #f8fafd !important;
            border: 1.5px dashed var(--border-strong, #c7d5e8) !important;
            border-radius: 10px !important;
            padding: 24px 16px !important;
            min-height: 196px;
            display: flex !important;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        .dropzone:hover, .dropzone.dragover {
            background: var(--primary-light) !important;
            border-color: var(--primary) !important;
        }
        .pages-strip-container {
            background: #f8fafd !important;
            border: 1px solid var(--border, #dce5f2) !important;
            border-radius: 10px !important;
            padding: 12px !important;
            margin-top: 0 !important;
        }
        .pages-grid {
            display: grid !important;
            grid-template-columns: repeat(auto-fill, minmax(124px, 1fr)) !important;
            gap: 10px !important;
        }
        .page-card {
            min-width: 0;
            overflow: hidden;
            background: #ffffff !important;
            border: 1px solid var(--border, #dce5f2) !important;
            border-radius: 8px !important;
        }
        .page-badge {
            background: var(--primary-light) !important;
            color: var(--primary-strong) !important;
        }
        .badge-count {
            background: var(--primary) !important;
            color: #ffffff !important;
        }
        .btn-add-more {
            background: #ffffff !important;
            color: var(--primary-strong) !important;
            border: 1px solid var(--primary-border, #b3ceff) !important;
            border-radius: 7px !important;
        }
        .ans-subtabs {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
            background: #f1f5f9;
            padding: 4px;
            border-radius: 9px;
            margin-bottom: 12px;
        }
        .ans-subtab-btn {
            background: transparent;
            border: none;
            border-radius: 7px;
            padding: 8px 10px;
            font-size: 0.84rem;
            font-weight: 700;
            color: #475569;
        }
        .ans-subtab-btn.active {
            background: #ffffff !important;
            color: var(--primary-strong) !important;
            box-shadow: 0 1px 4px rgba(15, 23, 42, 0.08);
        }
        .upload-footer-bar {
            margin-top: 16px;
            background: #ffffff;
            border: 1px solid var(--border, #dce5f2);
            border-radius: 12px;
            padding: 14px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .upload-readiness-text {
            font-size: 0.9rem;
            font-weight: 700;
            color: var(--text-muted, #5b6b82);
        }
        .upload-readiness-text b {
            color: var(--primary-strong);
        }
        .btn-submit {
            width: auto !important;
            margin-top: 0 !important;
            padding: 11px 24px !important;
            background: var(--primary) !important;
            color: #ffffff !important;
            border-radius: 9px !important;
            font-size: 0.95rem !important;
            font-weight: 700 !important;
        }
        .btn-submit:hover:not(:disabled) {
            background: var(--primary-hover) !important;
        }
        .btn-submit:disabled {
            background: var(--gray-300, #c7d5e8) !important;
            cursor: not-allowed;
            opacity: 0.85;
        }
        @media (max-width: 980px) {
            .upload-shell-wrap {
                padding: 16px;
            }
            .upload-meta-card,
            .upload-two-col {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
<?php
$activeTab = 'templates';
$pendingReviewCount = 0;
?>
<div class="ssg-app-shell">
    <?php include APP_ROOT . '/includes/components/sidebar.php'; ?>
    <main class="ssg-main">
        <div class="upload-shell-wrap">
            <div class="upload-top-head">
                <div class="upload-top-left">
                    <a href="/views/templates/list.php" class="upload-back-pill">← 템플릿 보관함</a>
                    <h1 class="upload-page-title">새 평가지 템플릿 등록</h1>
                </div>
            </div>

            <?php if (!empty($errorMessage)): ?>
                <div class="error"><?= e($errorMessage) ?></div>
            <?php endif; ?>

            <form id="uploadForm" action="" method="POST" enctype="multipart/form-data" onsubmit="event.preventDefault(); submitTemplate();">
                <input type="hidden" name="is_ajax" value="1">
                <span id="tabBadge-exam" style="display:none;">0쪽</span>

                <!-- 상단 기본 정보 카드: 평가지 제목 + AI 자동 인식 토글 -->
                <div class="upload-meta-card">
                    <div class="form-group">
                        <label for="title">평가지 제목 <span style="font-size:0.78rem; font-weight:500; color:#64748b;">(시험지 업로드 시 파일명에서 자동 입력)</span></label>
                        <input type="text" name="title" id="title" required placeholder="예: 3학년 과학 3단원 평가" value="<?= e($_POST['title'] ?? '') ?>" oninput="syncUploadSummary()">
                    </div>
                    <div class="ai-toggle-box" id="aiToggleBox">
                        <div class="ai-toggle-label">
                            <span>AI 문항·정답란 자동 인식</span>
                            <span class="ai-badge">추천</span>
                        </div>
                        <label class="switch">
                            <input type="checkbox" id="aiToggle" checked>
                            <span class="slider"></span>
                        </label>
                    </div>
                </div>

                <!-- 좌우 2단 등록 카드 -->
                <div class="upload-two-col">
                    <!-- 좌측: 1. 시험지 파일 등록 -->
                    <section class="upload-panel-card">
                        <div class="upload-panel-head">
                            <div class="upload-panel-title">
                                <span>📄 1. 시험지 파일 등록</span>
                            </div>
                            <span class="upload-panel-badge" id="badgePageCount">0쪽</span>
                        </div>
                        <div class="exam-subbar">
                            <span>PDF 1개 또는 시험지 이미지 여러 장 선택</span>
                            <span>드래그 순서 변경 가능</span>
                        </div>
                        <input type="file" id="examFileInput" accept="application/pdf,image/jpeg,image/png,image/webp" multiple style="display: none;">

                        <div class="dropzone" id="examDropzone">
                            <span class="dropzone-icon">📄</span>
                            <div class="dropzone-text" id="examDropTitle">PDF 문서 또는 시험지 이미지 끌어다 놓기</div>
                            <div class="dropzone-subtext" id="examDropSub">클릭하여 파일을 선택하거나 여러 장의 이미지를 동시에 드롭하세요.</div>
                        </div>

                        <div class="pages-strip-container" id="examPagesStrip">
                            <div class="strip-header">
                                <div class="strip-title">
                                    <span>📑 등록된 시험지 페이지</span>
                                    <span id="examFileNameLabel" style="font-size:0.78rem; color:#64748b; font-weight:600; max-width:200px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"></span>
                                </div>
                                <button type="button" class="btn-add-more" onclick="document.getElementById('examFileInput').click()">＋ 페이지 추가</button>
                            </div>
                            <div class="pages-grid" id="examPagesGrid"></div>
                        </div>
                    </section>

                    <!-- 우측: 2. 정답표 입력 (선택) -->
                    <section class="upload-panel-card">
                        <div class="upload-panel-head">
                            <div class="upload-panel-title">
                                <span>📋 2. 정답표 입력 (선택)</span>
                            </div>
                            <span class="upload-panel-badge" id="tabBadge-anskey">선택</span>
                        </div>

                        <div class="ans-subtabs">
                            <button type="button" class="ans-subtab-btn active" id="ansSubtabBtn-file" onclick="switchAnsSubtab('file')">📁 파일 업로드</button>
                            <button type="button" class="ans-subtab-btn" id="ansSubtabBtn-text" onclick="switchAnsSubtab('text')">📝 직접 붙여넣기</button>
                        </div>

                        <div class="ans-subtab-content active" id="ansSubtabContent-file">
                            <input type="file" id="ansKeyFileInput" accept="application/pdf,image/jpeg,image/png,image/webp" style="display: none;">
                            <div class="dropzone" id="ansKeyDropzone">
                                <span class="dropzone-icon" style="font-size: 2rem; margin-bottom: 6px;">📑</span>
                                <div class="dropzone-text" id="ansKeyDropTitle" style="font-size: 0.96rem;">이원목적분류표 또는 정답표 끌어다 놓기</div>
                                <div class="dropzone-subtext" id="ansKeyDropSub">클릭하여 PDF 문서 또는 정답표 이미지를 선택하세요.</div>
                            </div>

                            <div class="pages-strip-container" id="ansKeyPagesStrip">
                                <div class="strip-header">
                                    <div class="strip-title">
                                        <span>📑 등록된 정답표</span>
                                        <span class="badge-count" id="badgeAnsKeyPageCount">0쪽</span>
                                        <span id="ansKeyFileNameLabel" style="font-size:0.78rem; color:#64748b; font-weight:600; max-width:160px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;"></span>
                                    </div>
                                    <button type="button" class="btn-card-reset" onclick="clearAnswerKey()">등록 취소</button>
                                </div>
                                <div class="pages-grid" id="ansKeyPagesGrid"></div>
                            </div>
                        </div>

                        <div class="ans-subtab-content" id="ansSubtabContent-text">
                            <textarea id="ansKeyTextarea" oninput="syncUploadSummary()" style="width: 100%; height: 180px; padding: 12px 14px; border: 1.5px solid #c7d5e8; border-radius: 8px; font-family: monospace; font-size: 0.88rem; line-height: 1.5; resize: vertical;" placeholder="한글(.hwp)이나 엑셀 표에서 문항 번호와 정답, 배점 영역을 복사(Ctrl+C)하여 여기에 붙여넣기(Ctrl+V) 하세요.&#10;&#10;예시:&#10;1  3  4점&#10;2  5  3점&#10;3  [단답형] 광합성  5점"></textarea>
                            <div style="font-size: 0.8rem; color: #64748b; margin-top: 6px;">* 표 복사 내용이나 텍스트를 붙여넣으면 문항 번호와 정답을 자동 인식합니다.</div>
                        </div>

                        <div class="status-card" id="ansKeyStatusCard" style="display: none;">
                            <div class="status-card-info">
                                <span class="status-card-icon" id="ansKeyCardIcon">✅</span>
                                <div>
                                    <div class="status-card-title" id="ansKeyCardTitle">선택된 정답표: 파일명.pdf</div>
                                    <div class="status-card-desc" id="ansKeyCardDesc">시험지와 함께 자동 분석되어 정답·배점이 채워집니다.</div>
                                </div>
                            </div>
                            <button type="button" class="btn-card-reset" onclick="clearAnswerKey()">등록 취소</button>
                        </div>
                    </section>
                </div>

                <!-- 하단 준비 상태 요약 & 등록 버튼 -->
                <div class="upload-footer-bar">
                    <div class="upload-readiness-text" id="uploadReadinessSummary">
                        시험지 파일을 먼저 등록해주세요.
                    </div>
                    <button type="button" class="btn-submit" id="submitBtn" onclick="submitTemplate()" disabled>평가지 등록하고 문항 확인하기 →</button>
                </div>
            </form>
        </div>
    </main>
</div>

    <!-- 로딩 모달 -->
    <div class="loading-overlay" id="loadingOverlay">
        <div class="spinner"></div>
        <div class="loading-text" id="loadingTitle">PDF 변환 중...</div>
        <div class="loading-subtext" id="loadingDesc"></div>
    </div>

    <script>
        // 전역 상태 격리 (SSOT Contract A 호환)
        // 1. 시험지 상태
        let examPagesQueue = [];          // [{ page_uid, blob, previewUrl, width, height, sourceName }]
        let originalExamPdfFile = null;   // 원본 시험지 PDF 파일 객체
        let examPageGlyphsMap = {};       // 페이지별 정밀 글리프(괄호/번호) 맵

        // 2. 정답표 상태
        let selectedAnswerKeyFile = null; // 정답표 파일 객체 (PDF or 이미지)
        let pastedAnswerKeyText = '';     // 직접 붙여넣은 텍스트
        let currentAnsSubtab = 'file';    // 'file' | 'text'

        // DOM 요소 캐시
        const examDropzone = document.getElementById('examDropzone');
        const examFileInput = document.getElementById('examFileInput');
        const examPagesStrip = document.getElementById('examPagesStrip');
        const examPagesGrid = document.getElementById('examPagesGrid');
        const badgePageCount = document.getElementById('badgePageCount');
        const tabBadgeExam = document.getElementById('tabBadge-exam');

        const tabBadgeAnskey = document.getElementById('tabBadge-anskey');
        const ansKeyDropzone = document.getElementById('ansKeyDropzone');
        const ansKeyFileInput = document.getElementById('ansKeyFileInput');
        const ansKeyTextarea = document.getElementById('ansKeyTextarea');
        const ansKeyStatusCard = document.getElementById('ansKeyStatusCard');
        const ansKeyCardTitle = document.getElementById('ansKeyCardTitle');
        const ansKeyCardDesc = document.getElementById('ansKeyCardDesc');

        const overlay = document.getElementById('loadingOverlay');
        const overlayTitle = document.getElementById('loadingTitle');
        const overlayDesc = document.getElementById('loadingDesc');

        // [탭 전환 함수]
        function switchTab(tabName) {
            document.querySelectorAll('.upload-tab-btn').forEach(btn => btn.classList.remove('active'));
            document.querySelectorAll('.tab-content').forEach(tc => tc.classList.remove('active'));

            const activeBtn = document.getElementById(`tabBtn-${tabName}`);
            const activeContent = document.getElementById(`tabContent-${tabName}`);
            if (activeBtn && activeContent) {
                activeBtn.classList.add('active');
                activeContent.classList.add('active');
            }
        }

        // [정답표 서브탭 전환 함수]
        function switchAnsSubtab(mode) {
            currentAnsSubtab = mode;
            document.querySelectorAll('.ans-subtab-btn').forEach(btn => btn.classList.remove('active'));
            document.querySelectorAll('.ans-subtab-content').forEach(sc => sc.classList.remove('active'));

            const activeSubBtn = document.getElementById(`ansSubtabBtn-${mode}`);
            const activeSubContent = document.getElementById(`ansSubtabContent-${mode}`);
            if (activeSubBtn && activeSubContent) {
                activeSubBtn.classList.add('active');
                activeSubContent.classList.add('active');
            }
        }

        // [방안 A] PDF.js 텍스트 레이어로부터 정답 괄호 ( ) 및 문항 번호 글리프 좌표 정밀 추출
        function extractPageGlyphsFromTextContent(textContent, viewport) {
            const items = textContent.items || [];
            if (!items.length) return { brackets: [], numbers: {} };

            const scale = viewport.scale || 2.0;
            const viewW = viewport.width;
            const viewH = viewport.height;

            // 1. 각 텍스트 아이템을 캔버스 뷰포트 좌표계로 정밀 변환
            const parsedItems = items.map(item => {
                const [vx, vy] = viewport.convertToViewportPoint(item.transform[4], item.transform[5]);
                const fontH = Math.hypot(item.transform[2], item.transform[3]) * scale;
                const fontW = Math.hypot(item.transform[0], item.transform[1]) * scale;
                const widthPx = (item.width || 0) * scale;
                const str = (item.str || '').trim();

                return {
                    str: item.str || '',
                    cleanStr: str,
                    vx: vx,
                    vy: vy, // baseline Y
                    widthPx: widthPx,
                    fontH: Math.max(fontH, fontW, 14),
                    charW: item.str && item.str.length > 0 ? (widthPx / item.str.length) : 0
                };
            });

            const brackets = [];
            const numbers = {}; // qNum -> array of candidate positions or best position
            const student_header_items = []; // [정밀 마스킹] 상단 인적사항 텍스트 글리프 ('학교', '학년', '반', '번', '이름' 등)
            const title_items = [];          // [정밀 마스킹 침범 방지 가드] 상단 제목, 과목, 단원명, 출처(<과학>, 쪽수) 글리프
            const entry_blanks = [];         // [정밀 마스킹 기재란] 상단 밑줄(__), 빈 괄호(( )), 점선 글리프

            // 1-1. 상단 인적사항 및 제목/출처 정밀 글리프 분류 (상단 28% 이내)
            const headerYLimit = viewH * 0.28;
            parsedItems.forEach((item) => {
                if (item.vy > headerYLimit || !item.cleanStr) return;

                // 문항 시작 패턴("1. ", "1)")은 인적사항/헤더에서 제외
                if (/^\s*\d{1,2}\s*[\.\s\)]/u.test(item.cleanStr)) return;

                const itemBox = {
                    x: Math.round(item.vx),
                    y: Math.round(item.vy - 0.85 * item.fontH),
                    w: Math.round(item.widthPx),
                    h: Math.round(item.fontH),
                    midX: item.vx + item.widthPx / 2,
                    midY: item.vy - 0.35 * item.fontH,
                    normX: item.vx / viewW,
                    normY: (item.vy - 0.85 * item.fontH) / viewH,
                    normW: item.widthPx / viewW,
                    normH: item.fontH / viewH,
                    text: item.cleanStr
                };

                const isStudentKeyword = /(초등|학\s*교|학\s*년|반|번|번\s*호|이\s*름|성\s*명)/u.test(item.cleanStr);
                const isBlank = /^[_─–—\.\s·]+$/.test(item.cleanStr) || /^\(\s*\)$/.test(item.cleanStr);

                if (isStudentKeyword) {
                    student_header_items.push(itemBox);
                } else if (isBlank) {
                    entry_blanks.push(itemBox);
                } else {
                    title_items.push(itemBox);
                }
            });

            // 2. 문항 번호 글리프 감지 ("1.", "2 ", "5." 등)
            // 풋터(하단 9% 쪽수) 및 기사 인용 날짜("2023. 3. 12.") 오인식 배제
            parsedItems.forEach((item, idx) => {
                // 하단 9% 영역(쪽 번호 footer)은 번호 후보에서 원천 배제
                if (item.vy > viewH * 0.91) return;

                const m = item.cleanStr.match(/^(\d{1,2})\s*([\.|\s|\)|번]|$)/);
                if (m) {
                    const qNum = parseInt(m[1], 10);
                    if (qNum >= 1 && qNum <= 100) {
                        // 날짜 및 인용구 검사: 바로 앞 아이템에 연도(202X)나 출처 기호(『)가 있으면 배제
                        const prevStr = (idx > 0) ? parsedItems[idx - 1].cleanStr : '';
                        if (/202\d|『|년|\/|-/.test(prevStr)) return;

                        const numW = Math.max(Math.round(item.widthPx + 8), (qNum >= 10 ? 40 : 34));
                        const numH = Math.max(Math.round(item.fontH + 6), 26);
                        const numX = Math.round(item.vx - 2);
                        const numY = Math.round(item.vy - 0.85 * item.fontH);

                        const candidate = {
                            x: Math.max(0, numX),
                            y: Math.max(0, numY),
                            w: numW,
                            h: numH,
                            midX: numX + numW / 2,
                            midY: numY + numH / 2,
                            normX: numX / viewW,
                            normY: numY / viewH,
                            normW: numW / viewW,
                            normH: numH / viewH
                        };

                        if (!numbers[qNum]) {
                            numbers[qNum] = candidate;
                        }
                    }
                }
            });

            // 3. 정답 괄호 ( ) 정밀 감지
            for (let i = 0; i < parsedItems.length; i++) {
                const item = parsedItems[i];
                const str = item.str;

                // A. 단일 텍스트 아이템 내에 '(' 와 ')' 가 모두 존재하는 경우
                const lParenIdx = str.search(/[\(\（]/);
                if (lParenIdx !== -1) {
                    const rParenIdx = str.substring(lParenIdx + 1).search(/[\)\）]/);
                    if (rParenIdx !== -1) {
                        const actualRParenIdx = lParenIdx + 1 + rParenIdx;
                        const inside = str.substring(lParenIdx + 1, actualRParenIdx).trim();
                        const afterR = str.substring(actualRParenIdx + 1).trim();

                        // [Q5 & Q11 해결] 지시문 괄호 완벽 배제:
                        // 1) 괄호 바로 뒤 텍스트 또는 다음 텍스트 아이템 전방 탐색
                        let nextText = afterR;
                        if (!nextText && (i + 1 < parsedItems.length)) {
                            nextText = parsedItems[i + 1].cleanStr;
                        }
                        const isInstructionClause = /^(안에서|안에|안의|속에서|속에|속의|중에서|중에|중의|에\s*들어갈|을\s*골라|을\s*찾아|을\s*채우|에\s*써|에\s*알맞은)/u.test(nextText)
                            || (/다음\s*(문장|글|중)/.test(str) && /(안에서|안에|속에서|속에)/.test(nextText));
                        if (isInstructionClause) {
                            continue;
                        }

                        // 빈 괄호 또는 선택지 괄호 (실천 , 모른 척 등 쉼표/슬래시 포함)
                        const isAnswerBracket = (inside === '' || /^\s*$/.test(inside) || /^·+$/.test(inside) || /,|\/|vs/i.test(inside));

                        if (isAnswerBracket) {
                            const leftX = item.vx + (lParenIdx * item.charW);
                            const rightX = item.vx + ((actualRParenIdx + 1) * item.charW);
                            const dist = Math.max(rightX - leftX, 20);

                            const midX = (leftX + rightX) / 2;
                            const midY = item.vy - (0.35 * item.fontH);

                            // [요청 1 반영] 가로는 괄호 외곽에 딱 맞추고, 세로는 상하 여유 공간(32~36px) 확보
                            const boxW = Math.max(Math.round(dist), 38);
                            const boxH = Math.max(Math.round(item.fontH * 1.35 + 8), 34);
                            const boxX = Math.round(leftX);
                            const boxY = Math.round(midY - boxH / 2);

                            brackets.push({
                                x: boxX,
                                y: boxY,
                                w: boxW,
                                h: boxH,
                                midX: midX,
                                midY: midY,
                                normX: boxX / viewW,
                                normY: boxY / viewH,
                                normW: boxW / viewW,
                                normH: boxH / viewH,
                                isChoiceBracket: /,|\/|vs/i.test(inside),
                                text: str.substring(lParenIdx, actualRParenIdx + 1)
                            });
                            continue;
                        }
                    }
                }

                // B. '(' 가 있고 ')' 는 이후 텍스트 아이템에 분리되어 있는 경우 (Q8, Q17 장폭 괄호 등)
                if (/[\(\（]/.test(str)) {
                    const lIdx = str.lastIndexOf('(') !== -1 ? str.lastIndexOf('(') : str.lastIndexOf('（');
                    const afterL = str.substring(lIdx + 1).trim();
                    // '(' 뒤에 '1) 학교생활...' 처럼 긴 일반 문장이 이어지면 배제
                    if (afterL.length > 2 && !/^·+$/.test(afterL)) {
                        continue;
                    }

                    const leftX = item.vx + (lIdx * item.charW);

                    // [Q8, Q17 해결] 최대 35개 아이템까지 탐색하여 장폭 빈칸 괄호 완벽 페어링
                    for (let j = i + 1; j < Math.min(parsedItems.length, i + 35); j++) {
                        const nextItem = parsedItems[j];
                        // 기준선(baseline) 오차 10px 이내 동일 행 검사
                        if (Math.abs(nextItem.vy - item.vy) > 10) break;

                        const rIdx = nextItem.str.indexOf(')') !== -1 ? nextItem.str.indexOf(')') : nextItem.str.indexOf('）');
                        if (rIdx !== -1) {
                            const afterR = nextItem.str.substring(rIdx + 1).trim();
                            // 지시문 괄호 배제
                            let nextText = afterR;
                            if (!nextText && (j + 1 < parsedItems.length)) {
                                nextText = parsedItems[j + 1].cleanStr;
                            }
                            const isInstructionClause = /^(안에서|안에|안의|속에서|속에|속의|중에서|중에|중의|에\s*들어갈|을\s*골라|을\s*찾아|을\s*채우|에\s*써|에\s*알맞은)/u.test(nextText);
                            if (isInstructionClause) break;

                            const rightX = nextItem.vx + ((rIdx + 1) * nextItem.charW);
                            const dist = rightX - leftX;

                            // 괄호 간 거리가 최대 450px(단답형 전폭) 이내인 경우 모두 인정
                            if (dist > 15 && dist < 450) {
                                const midX = (leftX + rightX) / 2;
                                const midY = ((item.vy + nextItem.vy) / 2) - (0.35 * item.fontH);

                                // [요청 1 반영] 좌측 괄호부터 우측 괄호까지 정확히 포괄하고 상하 넉넉히
                                const boxW = Math.max(Math.round(dist), 38);
                                const boxH = Math.max(Math.round(item.fontH * 1.35 + 8), 34);
                                const boxX = Math.round(leftX);
                                const boxY = Math.round(midY - boxH / 2);

                                brackets.push({
                                    x: boxX,
                                    y: boxY,
                                    w: boxW,
                                    h: boxH,
                                    midX: midX,
                                    midY: midY,
                                    normX: boxX / viewW,
                                    normY: boxY / viewH,
                                    normW: boxW / viewW,
                                    normH: boxH / viewH,
                                    isChoiceBracket: false,
                                    text: '( )'
                                });
                                i = j;
                                break;
                            }
                        }
                    }
                }
            }

            return {
                brackets,
                numbers,
                student_header_items,
                title_items,
                entry_blanks
            };
        }

        // [주관식 2·3단계] 캔버스 고속 스캔을 통한 수평 밑줄(1~3줄) 및 사각형 박스 감지
        function detectPageLinesAndBoxes(canvas, viewport, textContent) {
            const W = canvas.width;
            const H = canvas.height;
            const ctx = canvas.getContext('2d');

            const underlines = [];
            const boxes = [];
            const header_lines = []; // [정밀 마스킹] 상단 헤더 영역 표 테두리 및 밑줄 가로선

            try {
                // 다운샘플링 스캔: 높이 방향 2px 간격으로 고속 탐색
                const imgData = ctx.getImageData(0, 0, W, H);
                const data = imgData.data;

                // 2단 시험지 기준 좌/우 컬럼 영역 정의
                const columns = (W > 800) ? [
                    { isLeft: true,  minX: Math.round(W * 0.05), maxX: Math.round(W * 0.49) },
                    { isLeft: false, minX: Math.round(W * 0.51), maxX: Math.round(W * 0.95) }
                ] : [
                    { isLeft: true,  minX: Math.round(W * 0.05), maxX: Math.round(W * 0.95) }
                ];

                // 컬럼 폭의 최소 35% 이상 가로선만 인정 (단어 밑줄, 분수선, 짧은 기호 배제)
                const minLineLen = Math.round(W * 0.14);
                const yStart = Math.round(H * 0.08); // 헤더(상단 8%) 제외
                // [수정 F] 하단 3번째 밑줄까지 포괄하도록 풋터 한계를 91% → 96%로 완화
                const yEnd = Math.round(H * 0.96);

                columns.forEach(col => {
                    const foundRuns = [];

                    for (let y = yStart; y < yEnd; y += 1) {
                        let runStart = -1;
                        for (let x = col.minX; x <= col.maxX; x += 3) {
                            const idx = (y * W + x) * 4;
                            const brightness = (data[idx] + data[idx + 1] + data[idx + 2]) / 3;
                            const isDark = (brightness < 130);

                            if (isDark) {
                                if (runStart === -1) runStart = x;
                            } else {
                                if (runStart !== -1) {
                                    const len = x - runStart;
                                    if (len >= minLineLen) {
                                        foundRuns.push({ y, x1: runStart, x2: x, len });
                                    }
                                    runStart = -1;
                                }
                            }
                        }
                        if (runStart !== -1) {
                            const len = col.maxX - runStart;
                            if (len >= minLineLen) {
                                foundRuns.push({ y, x1: runStart, x2: col.maxX, len });
                            }
                        }
                    }

                    // 연속된 Y좌표 선 굵기 병합 (선 두께 1~4px 통합)
                    const mergedLines = [];
                    let curGroup = [];

                    foundRuns.forEach(r => {
                        if (!curGroup.length) {
                            curGroup.push(r);
                        } else {
                            const last = curGroup[curGroup.length - 1];
                            if (r.y - last.y <= 4 && Math.abs(r.x1 - last.x1) < 30 && Math.abs(r.x2 - last.x2) < 30) {
                                curGroup.push(r);
                            } else {
                                const avgY = Math.round(curGroup.reduce((s, c) => s + c.y, 0) / curGroup.length);
                                const minX1 = Math.min(...curGroup.map(c => c.x1));
                                const maxX2 = Math.max(...curGroup.map(c => c.x2));
                                mergedLines.push({ y: avgY, x1: minX1, x2: maxX2, len: maxX2 - minX1 });
                                curGroup = [r];
                            }
                        }
                    });
                    if (curGroup.length) {
                        const avgY = Math.round(curGroup.reduce((s, c) => s + c.y, 0) / curGroup.length);
                        const minX1 = Math.min(...curGroup.map(c => c.x1));
                        const maxX2 = Math.max(...curGroup.map(c => c.x2));
                        mergedLines.push({ y: avgY, x1: minX1, x2: maxX2, len: maxX2 - minX1 });
                    }

                    // 각 선이 밑줄(Underline)인지, 아니면 사각형 박스/표(Box) 테두리인지 판별
                    // 선의 양 끝(x1, x2)에서 수직 아래 방향 검사
                    mergedLines.forEach(line => {
                        let hasDownVert = false;
                        for (let dy = 6; dy <= 22; dy += 4) {
                            const checkY = line.y + dy;
                            if (checkY >= H) break;
                            const idx1 = (checkY * W + line.x1) * 4;
                            const idx2 = (checkY * W + line.x2) * 4;
                            const b1 = (data[idx1] + data[idx1 + 1] + data[idx1 + 2]) / 3;
                            const b2 = (data[idx2] + data[idx2 + 1] + data[idx2 + 2]) / 3;
                            if (b1 < 130 && b2 < 130) {
                                hasDownVert = true;
                                break;
                            }
                        }

                        if (!hasDownVert) {
                            // 양 끝이 트여 있는 순수 밑줄 (학생 작성용 밑줄)
                            underlines.push({
                                y: line.y,
                                x: line.x1,
                                w: line.len,
                                normX: line.x1 / W,
                                normY: line.y / H,
                                normW: line.len / W,
                                normH: 30 / H,
                                isLeft: col.isLeft
                            });
                        }
                    });
                });

                // [정밀 마스킹] 상단 헤더 영역(0 ~ 28%) 전폭 수평선(표 테두리선, 인적사항 밑줄) 고속 스캔
                const headerYEnd = Math.round(H * 0.28);
                const minHeaderLineLen = Math.max(30, Math.round(W * 0.02)); // 30px 이상 길이의 밑줄선 감지
                const foundHeaderRuns = [];

                for (let y = 10; y < headerYEnd; y += 2) {
                    let runStart = -1;
                    for (let x = Math.round(W * 0.04); x <= Math.round(W * 0.96); x += 3) {
                        const idx = (y * W + x) * 4;
                        const brightness = (data[idx] + data[idx + 1] + data[idx + 2]) / 3;
                        if (brightness < 130) {
                            if (runStart === -1) runStart = x;
                        } else {
                            if (runStart !== -1) {
                                const len = x - runStart;
                                if (len >= minHeaderLineLen) {
                                    foundHeaderRuns.push({ y, x1: runStart, x2: x, len });
                                }
                                runStart = -1;
                            }
                        }
                    }
                    if (runStart !== -1) {
                        const len = Math.round(W * 0.96) - runStart;
                        if (len >= minHeaderLineLen) {
                            foundHeaderRuns.push({ y, x1: runStart, x2: Math.round(W * 0.96), len });
                        }
                    }
                }

                // 연속된 Y좌표 병합
                let curHGroup = [];
                foundHeaderRuns.forEach(r => {
                    if (!curHGroup.length) {
                        curHGroup.push(r);
                    } else {
                        const last = curHGroup[curHGroup.length - 1];
                        if (r.y - last.y <= 4 && Math.abs(r.x1 - last.x1) < 25 && Math.abs(r.x2 - last.x2) < 25) {
                            curHGroup.push(r);
                        } else {
                            const avgY = Math.round(curHGroup.reduce((s, c) => s + c.y, 0) / curHGroup.length);
                            const minX1 = Math.min(...curHGroup.map(c => c.x1));
                            const maxX2 = Math.max(...curHGroup.map(c => c.x2));
                            header_lines.push({
                                y: avgY,
                                x: minX1,
                                w: maxX2 - minX1,
                                normX: minX1 / W,
                                normY: avgY / H,
                                normW: (maxX2 - minX1) / W
                            });
                            curHGroup = [r];
                        }
                    }
                });
                if (curHGroup.length) {
                    const avgY = Math.round(curHGroup.reduce((s, c) => s + c.y, 0) / curHGroup.length);
                    const minX1 = Math.min(...curHGroup.map(c => c.x1));
                    const maxX2 = Math.max(...curHGroup.map(c => c.x2));
                    header_lines.push({
                        y: avgY,
                        x: minX1,
                        w: maxX2 - minX1,
                        normX: minX1 / W,
                        normY: avgY / H,
                        normW: (maxX2 - minX1) / W
                    });
                }
            } catch (scanErr) {
                console.warn("[Line Scanner] 캔버스 라인 스캔 건너뜀:", scanErr);
            }

            return { underlines, boxes, header_lines };
        }

        // ==================== 이벤트 리스너 및 시험지/정답표 파이프라인 ====================

        // 1. 시험지 드래그 앤 드롭 & 파일 선택 이벤트
        examDropzone.addEventListener('click', () => examFileInput.click());
        examDropzone.addEventListener('dragover', (e) => { e.preventDefault(); examDropzone.classList.add('dragover'); });
        examDropzone.addEventListener('dragleave', () => examDropzone.classList.remove('dragover'));
        examDropzone.addEventListener('drop', (e) => {
            e.preventDefault();
            examDropzone.classList.remove('dragover');
            if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                handleExamIncomingFiles(Array.from(e.dataTransfer.files));
            }
        });

        examFileInput.addEventListener('change', (e) => {
            if (e.target.files && e.target.files.length > 0) {
                handleExamIncomingFiles(Array.from(e.target.files));
                examFileInput.value = ''; // 재선택 가능하도록 리셋
            }
        });

        // 2. 정답표 파일 드래그 앤 드롭 & 파일 선택 이벤트
        ansKeyDropzone.addEventListener('click', () => ansKeyFileInput.click());
        ansKeyDropzone.addEventListener('dragover', (e) => { e.preventDefault(); ansKeyDropzone.classList.add('dragover'); });
        ansKeyDropzone.addEventListener('dragleave', () => ansKeyDropzone.classList.remove('dragover'));
        ansKeyDropzone.addEventListener('drop', (e) => {
            e.preventDefault();
            ansKeyDropzone.classList.remove('dragover');
            if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                handleAnsKeyFile(e.dataTransfer.files[0]);
            }
        });

        ansKeyFileInput.addEventListener('change', (e) => {
            if (e.target.files && e.target.files[0]) {
                handleAnsKeyFile(e.target.files[0]);
                ansKeyFileInput.value = '';
            }
        });

        // 3. 정답표 텍스트 직접 입력 리스너
        ansKeyTextarea.addEventListener('input', () => {
            const val = ansKeyTextarea.value.trim();
            pastedAnswerKeyText = val;
            if (val) {
                selectedAnswerKeyFile = null; // 텍스트 입력 시 파일은 초기화
                renderAnsKeyPagesPreview([]);
                const linesCount = val.split('\n').filter(l => l.trim().length > 0).length;
                ansKeyCardTitle.textContent = `입력된 정답표 텍스트 (${linesCount}행)`;
                ansKeyCardDesc.textContent = `직접 붙여넣은 텍스트가 시험지 문항에 자동 바인딩됩니다.`;
                ansKeyStatusCard.style.display = 'flex';
                tabBadgeAnskey.textContent = '텍스트';
                tabBadgeAnskey.className = 'tab-badge badge-registered';
            } else {
                if (!selectedAnswerKeyFile) {
                    ansKeyStatusCard.style.display = 'none';
                    tabBadgeAnskey.textContent = '선택';
                    tabBadgeAnskey.className = 'tab-badge';
                }
            }
        });

        function renderAnsKeyPagesPreview(previews, fileName = '') {
            const strip = document.getElementById('ansKeyPagesStrip');
            const grid = document.getElementById('ansKeyPagesGrid');
            const badge = document.getElementById('badgeAnsKeyPageCount');
            const nameLabel = document.getElementById('ansKeyFileNameLabel');
            const ansDropEl = document.getElementById('ansKeyDropzone');
            if (!strip || !grid || !badge) return;

            grid.innerHTML = '';
            if (!previews || previews.length === 0) {
                strip.style.display = 'none';
                if (ansDropEl) ansDropEl.style.display = 'flex';
                badge.textContent = '0쪽';
                if (nameLabel) nameLabel.textContent = '';
                syncUploadSummary();
                return;
            }
            strip.style.display = 'block';
            if (ansDropEl) ansDropEl.style.display = 'none';
            badge.textContent = `${previews.length}쪽`;
            if (nameLabel) {
                nameLabel.textContent = fileName ? `· ${fileName}` : '';
                nameLabel.title = fileName || '';
            }
            syncUploadSummary();

            previews.forEach((p, idx) => {
                const card = document.createElement('div');
                card.className = 'page-card';
                const safeName = fileName || '';
                card.innerHTML = `
                    <div class="page-thumb-wrap">
                        <img src="${p.url}" class="page-thumb" alt="정답표 ${idx + 1}쪽">
                    </div>
                    <div class="page-info">
                        <span class="page-badge">${idx + 1}쪽</span>
                        <span style="font-size:0.72rem; color:#64748b; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:92px;" title="${safeName}">${safeName}</span>
                    </div>
                `;
                grid.appendChild(card);
            });
        }

        async function handleAnsKeyFile(file) {
            selectedAnswerKeyFile = file;
            pastedAnswerKeyText = '';
            ansKeyTextarea.value = '';
            ansKeyStatusCard.style.display = 'none';

            const ext = file.name.split('.').pop().toLowerCase();
            const previews = [];

            try {
                if (file.type === 'application/pdf' || ext === 'pdf') {
                    showLoading("정답표 PDF 미리보기 생성 중...", file.name);
                    const arrayBuffer = await file.arrayBuffer();
                    const pdf = await pdfjsLib.getDocument({ data: arrayBuffer }).promise;
                    for (let pageNum = 1; pageNum <= pdf.numPages; pageNum++) {
                        const page = await pdf.getPage(pageNum);
                        const viewport = page.getViewport({ scale: 1.0 });
                        const canvas = document.createElement('canvas');
                        canvas.width = viewport.width;
                        canvas.height = viewport.height;
                        await page.render({ canvasContext: canvas.getContext('2d'), viewport }).promise;
                        previews.push({ url: canvas.toDataURL('image/jpeg', 0.85) });
                    }
                    hideLoading();
                } else if (file.type.startsWith('image/') || ['jpg', 'jpeg', 'png', 'webp'].includes(ext)) {
                    previews.push({ url: URL.createObjectURL(file) });
                }
            } catch (err) {
                hideLoading();
                console.error('정답표 미리보기 오류:', err);
            }

            renderAnsKeyPagesPreview(previews, file.name);
            tabBadgeAnskey.textContent = previews.length > 0 ? `${previews.length}쪽` : '등록됨';
            tabBadgeAnskey.className = 'tab-badge badge-registered';
        }

        function clearAnswerKey() {
            selectedAnswerKeyFile = null;
            pastedAnswerKeyText = '';
            ansKeyFileInput.value = '';
            ansKeyTextarea.value = '';
            ansKeyStatusCard.style.display = 'none';
            renderAnsKeyPagesPreview([]);
            tabBadgeAnskey.textContent = '선택';
            tabBadgeAnskey.className = 'tab-badge';
        }

        function autoFillTitleFromFileName(fileName) {
            const titleEl = document.getElementById('title');
            if (!titleEl || titleEl.value.trim() !== '' || !fileName) return;
            const cleaned = String(fileName)
                .replace(/\.[^/.]+$/, '')
                .replace(/[_]+/g, ' ')
                .replace(/\s+/g, ' ')
                .trim();
            if (cleaned) titleEl.value = cleaned;
        }

        function syncUploadSummary() {
            const el = document.getElementById('uploadReadinessSummary');
            const badgeExam = document.getElementById('badgePageCount');
            const badgeAns = document.getElementById('tabBadge-anskey');
            const submitEl = document.getElementById('submitBtn');
            const examCnt = Array.isArray(examPagesQueue) ? examPagesQueue.length : 0;
            const ansGrid = document.getElementById('ansKeyPagesGrid');
            const ansCnt = ansGrid ? ansGrid.children.length : (selectedAnswerKeyFile ? 1 : 0);
            const ansTxt = (document.getElementById('ansKeyTextarea')?.value || '').trim();

            if (badgeExam) badgeExam.classList.toggle('ready', examCnt > 0);
            if (badgeAns) badgeAns.classList.toggle('ready', ansCnt > 0 || ansTxt.length > 0);
            if (submitEl) submitEl.disabled = (examCnt === 0);

            if (!el) return;
            if (examCnt === 0) {
                el.innerHTML = '시험지 파일을 먼저 등록해주세요.';
                return;
            }
            const ansLabel = ansCnt > 0 ? `정답표 ${ansCnt}쪽` : (ansTxt.length > 0 ? '정답표 텍스트 입력됨' : '정답표 미등록(선택)');
            el.innerHTML = `<b>시험지 ${examCnt}쪽</b> · ${ansLabel} 준비됨`;
        }

        // 시험지 파일 수신 처리 (다쪽 PDF 자동 분할 및 낱장 이미지 복수 등록 완벽 지원)
        async function handleExamIncomingFiles(fileList) {
            showLoading("시험지 파일 분석 중...", "파일 형식을 확인하고 있습니다.");

            if (fileList && fileList.length > 0) {
                autoFillTitleFromFileName(fileList[0].name);
            }

            for (let file of fileList) {
                const ext = file.name.split('.').pop().toLowerCase();
                if (file.type === 'application/pdf' || ext === 'pdf') {
                    // 다쪽 PDF는 단독 문서로서 큐를 새로 구성
                    examPagesQueue = [];
                    originalExamPdfFile = file;
                    examPageGlyphsMap = {};
                    await processExamPdfFile(file);
                } else if (file.type.startsWith('image/') || ['jpg','jpeg','png','webp'].includes(ext)) {
                    // 낱장 이미지는 순서대로 큐에 추가
                    await processExamImageFile(file);
                }
            }

            hideLoading();
            renderExamPagesGrid();
            syncUploadSummary();
        }

        // 시험지 PDF 파일 처리 (PDF.js 고해상도 렌더링 2.0x & 방안 A 정밀 글리프 좌표 추출)
        async function processExamPdfFile(file) {
            originalExamPdfFile = file;
            examPageGlyphsMap = {};
            try {
                showLoading("시험지 PDF 렌더링 중...", `${file.name} 문서를 고화질 이미지로 변환하고 있습니다.`);
                const arrayBuffer = await file.arrayBuffer();
                const pdf = await pdfjsLib.getDocument({ data: new Uint8Array(arrayBuffer) }).promise;
                const numPages = pdf.numPages;

                for (let i = 1; i <= numPages; i++) {
                    showLoading(`PDF 렌더링 중 (${i}/${numPages}쪽)...`, "인식률 향상을 위한 고해상도 캔버스 및 글리프 분석 중");
                    const page = await pdf.getPage(i);
                    const scale = 2.0; // 300 DPI급 고화질
                    const viewport = page.getViewport({ scale: scale });

                    // 1. 방안 A: 텍스트 레이어 글리프 추출
                    let textContent = null;
                    try {
                        textContent = await page.getTextContent();
                        const glyphs = extractPageGlyphsFromTextContent(textContent, viewport);
                        examPageGlyphsMap[i] = glyphs;
                    } catch (glyphErr) {
                        console.warn(`[Glyph Extraction] ${i}쪽 글리프 추출 건너뜀:`, glyphErr);
                        examPageGlyphsMap[i] = { brackets: [], numbers: {} };
                    }

                    // 2. 고화질 캔버스 렌더링
                    const offCanvas = document.createElement('canvas');
                    offCanvas.width = viewport.width;
                    offCanvas.height = viewport.height;
                    const ctx = offCanvas.getContext('2d');

                    await page.render({ canvasContext: ctx, viewport: viewport }).promise;

                    // 3. 고속 캔버스 스캔: 수평 밑줄 및 사각형 박스 감지
                    try {
                        const linesAndBoxes = detectPageLinesAndBoxes(offCanvas, viewport, textContent);
                        if (examPageGlyphsMap[i]) {
                            examPageGlyphsMap[i].underlines = linesAndBoxes.underlines || [];
                            examPageGlyphsMap[i].boxes = linesAndBoxes.boxes || [];
                            examPageGlyphsMap[i].header_lines = linesAndBoxes.header_lines || [];
                        }
                    } catch (lineErr) {
                        console.warn(`[Line Extraction] ${i}쪽 밑줄 스캔 건너뜀:`, lineErr);
                    }

                    // 안정적인 toBlob (서버 전송용) 및 toDataURL (클라이언트 UI 프리뷰용) 생성
                    const blob = await new Promise(r => offCanvas.toBlob(r, 'image/jpeg', 0.90));
                    const dataUrl = offCanvas.toDataURL('image/jpeg', 0.80);

                    examPagesQueue.push({
                        page_uid: 'p_' + (examPagesQueue.length + 1) + '_' + Math.random().toString(36).substr(2, 4),
                        blob: blob,
                        previewUrl: dataUrl,
                        width: Math.round(viewport.width),
                        height: Math.round(viewport.height),
                        sourceName: `${file.name} (${i}쪽)`
                    });
                }
            } catch (err) {
                console.error("PDF 파싱 에러:", err);
                alert("PDF 변환 중 오류가 발생했습니다: " + err.message);
            }
        }

        // 시험지 낱장 이미지 파일 처리 (FileReader dataURL 기반 안정적 렌더링)
        async function processExamImageFile(file) {
            return new Promise((resolve) => {
                const reader = new FileReader();
                reader.onload = function(evt) {
                    const img = new Image();
                    img.onload = function() {
                        examPagesQueue.push({
                            page_uid: 'p_' + (examPagesQueue.length + 1) + '_' + Math.random().toString(36).substr(2, 4),
                            blob: file,
                            previewUrl: evt.target.result,
                            width: img.naturalWidth,
                            height: img.naturalHeight,
                            sourceName: file.name
                        });
                        resolve();
                    };
                    img.onerror = function() {
                        console.warn("이미지 로드 실패:", file.name);
                        resolve();
                    };
                    img.src = evt.target.result;
                };
                reader.onerror = function() {
                    console.warn("파일 읽기 실패:", file.name);
                    resolve();
                };
                reader.readAsDataURL(file);
            });
        }

        // 페이지 썸네일 그리드 렌더링 (다쪽 순서 재배치 및 삭제 지원)
        function renderExamPagesGrid() {
            examPagesGrid.innerHTML = "";
            const pageCount = examPagesQueue.length;
            badgePageCount.innerText = `${pageCount}쪽`;
            tabBadgeExam.innerText = `${pageCount}쪽`;
            const examNameLabel = document.getElementById('examFileNameLabel');

            const dropEl = document.getElementById('examDropzone');
            if (pageCount === 0) {
                examPagesStrip.style.display = "none";
                if (dropEl) dropEl.style.display = "flex";
                if (examNameLabel) examNameLabel.textContent = '';
                syncUploadSummary();
                return;
            }
            if (dropEl) dropEl.style.display = "none";

            const firstSrc = (originalExamPdfFile && originalExamPdfFile.name)
                ? originalExamPdfFile.name
                : (examPagesQueue[0] && examPagesQueue[0].sourceName ? examPagesQueue[0].sourceName : '');
            if (examNameLabel) {
                examNameLabel.textContent = firstSrc ? `· ${firstSrc}` : '';
                examNameLabel.title = firstSrc;
            }

            examPagesStrip.style.display = "block";

            examPagesQueue.forEach((page, index) => {
                const card = document.createElement('div');
                card.className = "page-card";
                card.draggable = true;
                card.dataset.index = index;
                const srcName = page.sourceName || firstSrc || '';

                card.innerHTML = `
                    <div class="page-thumb-wrap">
                        <img src="${page.previewUrl}" class="page-thumb" alt="${index + 1}쪽">
                    </div>
                    <div class="page-info">
                        <span class="page-badge">${index + 1}쪽</span>
                        <div class="page-actions">
                            ${index > 0 ? `<button type="button" class="btn-tool btn-reorder" onclick="moveExamPage(${index}, -1)" title="앞으로">◀</button>` : ''}
                            ${index < examPagesQueue.length - 1 ? `<button type="button" class="btn-tool btn-reorder" onclick="moveExamPage(${index}, 1)" title="뒤로">▶</button>` : ''}
                            <button type="button" class="btn-tool" onclick="deleteExamPage(${index})" title="삭제">🗑️</button>
                        </div>
                    </div>
                    ${srcName ? `<div style="font-size:0.71rem; color:#64748b; padding:0 6px 5px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="${srcName}">${srcName}</div>` : ''}
                `;

                // 드래그 앤 드롭 순서 변경 리스너
                card.addEventListener('dragstart', handleExamDragStart);
                card.addEventListener('dragover', handleExamDragOver);
                card.addEventListener('drop', handleExamDrop);
                card.addEventListener('dragend', handleExamDragEnd);

                examPagesGrid.appendChild(card);
            });
        }

        function deleteExamPage(index) {
            examPagesQueue.splice(index, 1);
            renderExamPagesGrid();
        }

        function moveExamPage(index, direction) {
            const targetIndex = index + direction;
            if (targetIndex < 0 || targetIndex >= examPagesQueue.length) return;
            const temp = examPagesQueue[index];
            examPagesQueue[index] = examPagesQueue[targetIndex];
            examPagesQueue[targetIndex] = temp;
            renderExamPagesGrid();
        }

        // 드래그 앤 드롭 재정렬 핸들러
        let dragSrcIdx = null;
        function handleExamDragStart(e) {
            dragSrcIdx = Number(this.dataset.index);
            this.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
        }
        function handleExamDragOver(e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
        }
        function handleExamDrop(e) {
            e.stopPropagation();
            const dropTargetIdx = Number(this.dataset.index);
            if (dragSrcIdx !== null && dragSrcIdx !== dropTargetIdx) {
                const moved = examPagesQueue.splice(dragSrcIdx, 1)[0];
                examPagesQueue.splice(dropTargetIdx, 0, moved);
                renderExamPagesGrid();
            }
        }
        function handleExamDragEnd() {
            this.classList.remove('dragging');
        }

        function showLoading(title, desc) {
            overlayTitle.innerText = title;
            overlayDesc.innerText = desc;
            overlay.style.display = "flex";
        }
        function hideLoading() {
            overlay.style.display = "none";
        }

        // 최종 평가지 템플릿 생성 제출 (AJAX 멀티파트)
        async function submitTemplate() {

            const titleInput = document.getElementById('title');
            const title = titleInput.value.trim();

            if (!title) {
                alert("평가지 제목을 입력해주세요.");
                titleInput.focus();
                return;
            }

            if (examPagesQueue.length === 0) {
                alert("최소 1페이지 이상의 시험지 파일(PDF 또는 이미지)을 [시험지 등록] 탭에서 등록해주세요.");
                switchTab('exam');
                return;
            }

            const aiToggle = document.getElementById('aiToggle');
            const isAiEnabled = !!(aiToggle && aiToggle.checked && originalExamPdfFile);
            const hasAnswerKey = !!(selectedAnswerKeyFile || pastedAnswerKeyText);

            if (hasAnswerKey && isAiEnabled) {
                showLoading("✨ AI 시험지 및 정답표 자동 분석 중...", `총 ${examPagesQueue.length}개 시험지 페이지와 정답표를 AI가 자동 연계하여 문항, 정답, 배점을 구성하고 있습니다.`);
            } else if (isAiEnabled) {
                showLoading("✨ Upstage AI 시험지 자동 분석 중...", `총 ${examPagesQueue.length}개 페이지의 문항 번호와 정답 영역을 AI가 자동 계산하고 있습니다.`);
            } else {
                showLoading("평가지 템플릿 생성 중...", `총 ${examPagesQueue.length}개 페이지를 서버에 안전하게 등록하고 있습니다.`);
            }

            const submitBtn = document.getElementById('submitBtn');
            submitBtn.disabled = true;

            try {
                const formData = new FormData();
                formData.append('title', title);
                formData.append('page_count', examPagesQueue.length);
                formData.append('is_ajax', '1');

                if (isAiEnabled) {
                    formData.append('ai_auto_extract', '1');
                    formData.append('original_pdf', originalExamPdfFile, originalExamPdfFile.name);
                    formData.append('page_glyphs', JSON.stringify(examPageGlyphsMap));
                }

                if (selectedAnswerKeyFile) {
                    formData.append('answer_key_file', selectedAnswerKeyFile, selectedAnswerKeyFile.name);
                } else if (pastedAnswerKeyText) {
                    formData.append('answer_key_text', pastedAnswerKeyText);
                }

                const pagesMeta = examPagesQueue.map((p, idx) => ({
                    page_uid: p.page_uid,
                    page_num: idx + 1,
                    title: `${idx + 1}쪽`,
                    width: p.width,
                    height: p.height
                }));
                formData.append('pages_meta', JSON.stringify(pagesMeta));

                examPagesQueue.forEach((p, idx) => {
                    formData.append(`page_file_${idx}`, p.blob, `page_${idx + 1}.jpg`);
                });

                const response = await fetch('/views/templates/upload.php', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json' },
                    body: formData
                });

                const rawText = await response.text();
                let result;
                try {
                    result = JSON.parse(rawText);
                } catch (parseErr) {
                    throw new Error("서버 응답 오류 (HTML): " + rawText.substring(0, 150));
                }

                if (result.success && result.redirect) {
                    if (result.ai_warning) {
                        alert(result.ai_warning);
                    }
                    location.href = result.redirect;
                } else {
                    hideLoading();
                    submitBtn.disabled = false;
                    alert("업로드 실패: " + (result.error || "알 수 없는 오류가 발생했습니다."));
                }
            } catch (err) {
                hideLoading();
                submitBtn.disabled = false;
                alert("서버 전송 중 네트워크 오류가 발생했습니다: " + err.message);
            }
        }
    </script>
</body>
</html>