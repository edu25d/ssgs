<?php
/**
 * includes/google/google_drive_helper.php
 * Google Drive 및 Google Sheets API 연동 비즈니스 로직
 */

require_once dirname(__DIR__, 2) . '/config/db.php';

/**
 * 1. 액세스 토큰 만료 시 Refresh Token으로 자동 갱신
 */
function getValidAccessToken($pdo, $userId) {
    $stmt = $pdo->prepare("SELECT google_access_token, google_refresh_token FROM users WHERE id = :id");
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user || empty($user['google_access_token'])) return null;

    $ch = curl_init('https://www.googleapis.com/oauth2/v1/tokeninfo?access_token=' . $user['google_access_token']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        return $user['google_access_token'];
    }

    if (!empty($user['google_refresh_token'])) {
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'client_id'     => env('GOOGLE_CLIENT_ID', ''),
                'client_secret' => env('GOOGLE_CLIENT_SECRET', ''),
                'refresh_token' => $user['google_refresh_token'],
                'grant_type'    => 'refresh_token'
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true
        ]);
        $response = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (isset($response['access_token'])) {
            $newToken = $response['access_token'];
            $upStmt = $pdo->prepare("UPDATE users SET google_access_token = :at WHERE id = :id");
            $upStmt->execute(['at' => $newToken, 'id' => $userId]);
            return $newToken;
        }
    }
    return null;
}

/**
 * 2. 구글 드라이브 폴더 생성
 */
function createDriveFolder($accessToken, $folderName, $parentId = null) {
    $metaData = [
        'name' => (string)$folderName,
        'mimeType' => 'application/vnd.google-apps.folder'
    ];
    if ($parentId) $metaData['parents'] = [$parentId];

    $ch = curl_init('https://www.googleapis.com/drive/v3/files');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($metaData),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);
    return $res['id'] ?? null;
}



/**
 * 2-1. 구글 드라이브 폴더 ID 검색
 */
function getDriveFolderIdByName($accessToken, $parentId, $folderName) {
    $cleanName = str_replace("'", "\\'", $folderName);
    $query = urlencode("'{$parentId}' in parents and name = '{$cleanName}' and mimeType = 'application/vnd.google-apps.folder' and trashed = false");
    $url = "https://www.googleapis.com/drive/v3/files?q={$query}&fields=files(id)";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);

    return $res['files'][0]['id'] ?? null;
}

/**
 * 2-2. 폴더 검색 후 없으면 자동 생성 (Self-Creating)
 */
function getOrCreateDriveFolder($accessToken, $folderName, $parentId) {
    $existingId = getDriveFolderIdByName($accessToken, $parentId, $folderName);
    if ($existingId) {
        return $existingId;
    }
    return createDriveFolder($accessToken, $folderName, $parentId);
}

/**
 * 3. 구글 빈 스프레드시트 생성
 */
function createDriveSpreadsheet($accessToken, $title, $parentId) {
    $metaData = [
        'name' => (string)$title,
        'mimeType' => 'application/vnd.google-apps.spreadsheet',
        'parents' => [$parentId]
    ];
    $ch = curl_init('https://www.googleapis.com/drive/v3/files');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($metaData),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);
    return $res['id'] ?? null;
}




/**
 * 4. 마스터 시트를 지정 폴더에 복사
 */
function copyMasterSheetToFolder($accessToken, $masterSheetId, $folderId, $className) {
    $url = "https://www.googleapis.com/drive/v3/files/" . $masterSheetId . "/copy";
    
    $postData = json_encode([
        'name' => "[쌤글래스] " . $className,
        'parents' => [$folderId]
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $postData,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer " . $accessToken,
            "Content-Type: application/json"
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $response = curl_exec($ch);
    curl_close($ch);

    return json_decode($response, true);
}

/**
 * 5. 드라이브 파일 업로드 ('학생이름.jpg')
 */
function uploadDriveFile($accessToken, $filePath, $fileName, $parentId) {
    if (!file_exists($filePath)) return null;

    $boundary = '-------' . md5((string)time());
    $url = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart';

    $metadata = json_encode([
        'name' => (string)$fileName,
        'parents' => [$parentId]
    ]);

    $fileData = file_get_contents($filePath);
    $mimeType = mime_content_type($filePath) ?: 'image/jpeg';

    $body = "--{$boundary}\r\n";
    $body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n";
    $body .= "{$metadata}\r\n";
    $body .= "--{$boundary}\r\n";
    $body .= "Content-Type: {$mimeType}\r\n\r\n";
    $body .= "{$fileData}\r\n";
    $body .= "--{$boundary}--";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: multipart/related; boundary=' . $boundary,
            'Content-Length: ' . strlen($body)
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);
    return $res['id'] ?? null;
}




/**
 * 5-2. 드라이브 다중 파일 초고속 병렬 업로드 (cURL multi 기반)
 * 
 * @param string $accessToken
 * @param array $fileQueue [ ['key' => '...', 'path' => '...', 'name' => '...', 'parentId' => '...'], ... ]
 * @param int $batchSize 동시 업로드 커넥션 수 (기본 4)
 * @return array [ 'key' => 'drive_file_id', ... ]
 */
function listDriveFilesInFolder($accessToken, $folderId) {
    $map = [];
    if (!$accessToken || !$folderId) return $map;

    $pageToken = null;
    do {
        $query = urlencode("'{$folderId}' in parents and trashed = false");
        $url = "https://www.googleapis.com/drive/v3/files?q={$query}&fields=nextPageToken,files(id,name,md5Checksum)&pageSize=1000";
        if ($pageToken) {
            $url .= '&pageToken=' . urlencode($pageToken);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $accessToken],
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true
        ]);
        $res = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (!empty($res['files']) && is_array($res['files'])) {
            foreach ($res['files'] as $f) {
                if (!empty($f['name']) && !empty($f['id']) && !isset($map[$f['name']])) {
                    $map[$f['name']] = [
                        'id'  => $f['id'],
                        'md5' => (string)($f['md5Checksum'] ?? '')
                    ];
                }
            }
        }
        $pageToken = $res['nextPageToken'] ?? null;
    } while (!empty($pageToken));

    return $map;
}

function uploadDriveFilesParallel($accessToken, array $fileQueue, $batchSize = 6) {
    if (empty($fileQueue)) return [];

    $results = [];
    $pendingQueue = array_values($fileQueue);
    $maxRetries = 2;

    for ($attempt = 0; $attempt <= $maxRetries && !empty($pendingQueue); $attempt++) {
        if ($attempt > 0) {
            // 동시 보관 시 Google Drive API 일시적 속도 제한/타임아웃 회피용 짧은 대기 (1.2s → 2.0s)
            usleep($attempt === 1 ? 1200000 : 2000000);
        }

        $nextFailed = [];
        $chunks = array_chunk($pendingQueue, $batchSize);

        foreach ($chunks as $chunk) {
            $mh = curl_multi_init();
            $curlHandles = [];
            $chunkByKey = [];

            foreach ($chunk as $item) {
                $key      = $item['key'];
                $filePath = $item['path'];
                $fileName = $item['name'];
                $parentId = $item['parentId'];

                if (!file_exists($filePath)) {
                    $results[$key] = null;
                    continue;
                }

                $boundary = '-------' . md5((string)(microtime(true) . '_' . $key));
                $url = 'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart';

                $metadata = json_encode([
                    'name'    => (string)$fileName,
                    'parents' => [$parentId]
                ]);

                $fileData = file_get_contents($filePath);
                $mimeType = mime_content_type($filePath) ?: 'image/jpeg';

                $body = "--{$boundary}\r\n";
                $body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n";
                $body .= "{$metadata}\r\n";
                $body .= "--{$boundary}\r\n";
                $body .= "Content-Type: {$mimeType}\r\n\r\n";
                $body .= "{$fileData}\r\n";
                $body .= "--{$boundary}--";

                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POSTFIELDS     => $body,
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: Bearer ' . $accessToken,
                        'Content-Type: multipart/related; boundary=' . $boundary,
                        'Content-Length: ' . strlen($body)
                    ],
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT        => 60
                ]);

                curl_multi_add_handle($mh, $ch);
                $curlHandles[$key] = $ch;
                $chunkByKey[$key] = $item;
            }

            if (empty($curlHandles)) {
                curl_multi_close($mh);
                continue;
            }

            $running = null;
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh, 0.1);
                }
            } while ($running > 0 && $status === CURLM_OK);

            foreach ($curlHandles as $key => $ch) {
                $resp = curl_multi_getcontent($ch);
                $data = json_decode($resp, true);
                $fileId = $data['id'] ?? null;
                $results[$key] = $fileId;
                if (empty($fileId) && isset($chunkByKey[$key])) {
                    $nextFailed[] = $chunkByKey[$key];
                }
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }

            curl_multi_close($mh);
        }

        $pendingQueue = $nextFailed;
    }

    return $results;
}

/**
 * 6. 드라이브 파일 ID 검색 (파일명으로)
 */
function getDriveFileIdByName($accessToken, $parentId, $fileName) {
    $query = urlencode("'{$parentId}' in parents and name = '{$fileName}' and trashed = false");
    $url = "https://www.googleapis.com/drive/v3/files?q={$query}&fields=files(id)";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);

    return $res['files'][0]['id'] ?? null;
}

/**
 * 7. 드라이브 파일 다운로드
 */
function downloadDriveFile($accessToken, $fileId, $savePath) {
    $url = "https://www.googleapis.com/drive/v3/files/{$fileId}?alt=media";
    $ch = curl_init($url);
    $fp = fopen($savePath, 'w+');

    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);

    return ($httpCode === 200);
}

/**
 * 8. _평가템플릿 sheetId 검색 및 마스터 시트 복사 예외처리
 */
function getOrCopyTemplateSheetId($accessToken, $targetSpreadsheetId, $templateTitle = '_평가템플릿') {
    $url = "https://sheets.googleapis.com/v4/spreadsheets/{$targetSpreadsheetId}?fields=sheets.properties";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);

    if (!empty($res['sheets'])) {
        foreach ($res['sheets'] as $sheet) {
            if (($sheet['properties']['title'] ?? '') === $templateTitle) {
                return $sheet['properties']['sheetId'];
            }
        }
    }

    $masterSpreadsheetId = env('GOOGLE_MASTER_SHEET_ID', '1lxwqbkb3aRl1-wTL1kl1UKXBKPdn-jx0lfrKK9eIpCI'); 

    if (!$masterSpreadsheetId) {
        throw new Exception("마스터 시트 ID(GOOGLE_MASTER_SHEET_ID)가 설정되지 않았습니다.");
    }

    $mUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$masterSpreadsheetId}?fields=sheets.properties";
    $mCh = curl_init($mUrl);
    curl_setopt_array($mCh, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $mRaw = curl_exec($mCh);
    $mHttpCode = curl_getinfo($mCh, CURLINFO_HTTP_CODE);
    $mRes = json_decode($mRaw, true);
    curl_close($mCh);

    if (isset($mRes['error'])) {
        throw new Exception("구글 API 접근 거부 (" . $mHttpCode . "): " . $mRes['error']['message'] . " / 마스터 시트 공유 권한을 '링크가 있는 모든 사용자'로 변경해 보세요.");
    }

    $masterTemplateSheetId = null;
    if (!empty($mRes['sheets'])) {
        foreach ($mRes['sheets'] as $sheet) {
            if (($sheet['properties']['title'] ?? '') === $templateTitle) {
                $masterTemplateSheetId = $sheet['properties']['sheetId'];
                break;
            }
        }
    }

    if (!$masterTemplateSheetId) {
        throw new Exception("마스터 시트에 접근은 성공했으나, '{$templateTitle}' 탭을 찾을 수 없습니다.");
    }

    $copyUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$masterSpreadsheetId}/sheets/{$masterTemplateSheetId}:copyTo";
    $copyBody = json_encode(['destinationSpreadsheetId' => $targetSpreadsheetId]);
    $cCh = curl_init($copyUrl);
    curl_setopt_array($cCh, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $copyBody,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $cRaw = curl_exec($cCh);
    $cRes = json_decode($cRaw, true);
    curl_close($cCh);

    if (isset($cRes['error'])) {
        throw new Exception("템플릿 복사 실패: " . $cRes['error']['message']);
    }

    return $cRes['sheetId'] ?? null;
}

/**
 * 9. 템플릿 복사 및 시험 탭 생성
 */
function duplicateSheetToExam($accessToken, $spreadsheetId, $templateSheetId, $examName) {
    $url = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}?fields=sheets.properties";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);

    $requests = [];
    $sheetCount = 0;

    if (!empty($res['sheets'])) {
        $sheetCount = count($res['sheets']);
        foreach ($res['sheets'] as $sheet) {
            if (($sheet['properties']['title'] ?? '') === $examName) {
                $requests[] = [
                    'deleteSheet' => ['sheetId' => $sheet['properties']['sheetId']]
                ];
                $sheetCount--;
            }
        }
    }

    $requests[] = [
        'duplicateSheet' => [
            'sourceSheetId' => $templateSheetId,
            'newSheetName'   => $examName,
            'insertSheetIndex' => $sheetCount
        ]
    ];

    $batchUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}:batchUpdate";
    $bCh = curl_init($batchUrl);
    curl_setopt_array($bCh, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => json_encode(['requests' => $requests]),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $bRes = json_decode(curl_exec($bCh), true);
    curl_close($bCh);

    $newSheetId = null;
    if (!empty($bRes['replies'])) {
        foreach ($bRes['replies'] as $reply) {
            if (isset($reply['duplicateSheet']['properties']['sheetId'])) {
                $newSheetId = $reply['duplicateSheet']['properties']['sheetId'];
            }
        }
    }

    if ($newSheetId !== null) {
        $unhideBody = json_encode([
            'requests' => [
                [
                    'updateSheetProperties' => [
                        'properties' => ['sheetId' => $newSheetId, 'hidden' => false],
                        'fields' => 'hidden'
                    ]
                ]
            ]
        ]);
        $uCh = curl_init($batchUrl);
        curl_setopt_array($uCh, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => $unhideBody,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $accessToken,
                'Content-Type: application/json'
            ],
            CURLOPT_SSL_VERIFYPEER => true
        ]);
        curl_exec($uCh);
        curl_close($uCh);
    }

    return $newSheetId;
}

/**
 * 9-1. 구글 드라이브 파일 공개 읽기 권한 부여 (빈 시험지 문항 이미지 =IMAGE() 표시용)
 */
function setDriveFileAnyoneReadable($accessToken, $fileId) {
    if (!$accessToken || !$fileId) return false;
    $url = "https://www.googleapis.com/drive/v3/files/{$fileId}/permissions";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => json_encode(['role' => 'reader', 'type' => 'anyone']),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($code >= 200 && $code < 300);
}

/**
 * 9-1b. 여러 드라이브 파일에 일괄로 anyone/reader 권한 부여 (병렬 배치 + 실패 수집)
 * @return array [ 'ok' => string[], 'failed' => string[] ]
 */
function setDriveFilesAnyoneReadableParallel($accessToken, array $fileIds, $batchSize = 6) {
    $ok = [];
    $failed = [];
    $uniqueIds = array_values(array_unique(array_filter($fileIds)));
    if (!$accessToken || empty($uniqueIds)) {
        return ['ok' => $ok, 'failed' => $failed];
    }

    $payload = json_encode(['role' => 'reader', 'type' => 'anyone']);
    $chunks = array_chunk($uniqueIds, max(1, (int)$batchSize));

    foreach ($chunks as $chunk) {
        $mh = curl_multi_init();
        $handles = [];

        foreach ($chunk as $fId) {
            $url = "https://www.googleapis.com/drive/v3/files/{$fId}/permissions";
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json'
                ],
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_SSL_VERIFYPEER => true
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$fId] = $ch;
        }

        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                curl_multi_select($mh, 0.1);
            }
        } while ($running > 0 && $status === CURLM_OK);

        foreach ($handles as $fId => $ch) {
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($code >= 200 && $code < 300) {
                $ok[] = $fId;
            } else {
                $failed[] = $fId;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }

        curl_multi_close($mh);
    }

    return ['ok' => $ok, 'failed' => $failed];
}

/**
 * 9-2. 문항별 메타데이터(유형·배점·정답) 추출 및 빈 시험지 문항 크롭 이미지 드라이브 업로드
 */
function buildSheetQuestionMetadataAndUploadCrops($accessToken, $examFolderId, $templateMeta, $examData, array $existingFilesMap = [], array &$warnings = []) {
    $firstRaw = is_string($examData[0]['raw_results'] ?? null)
        ? json_decode($examData[0]['raw_results'], true)
        : ($examData[0]['raw_results'] ?? []);
    if (!is_array($firstRaw)) $firstRaw = [];

    $rois = is_string($templateMeta['roi_data'] ?? null)
        ? (json_decode($templateMeta['roi_data'], true) ?: [])
        : ($templateMeta['roi_data'] ?? []);
    $pages = is_string($templateMeta['pages_data'] ?? null)
        ? (json_decode($templateMeta['pages_data'], true) ?: [])
        : ($templateMeta['pages_data'] ?? []);

    if (empty($pages) && !empty($templateMeta['image_path'])) {
        $pages = [[
            'page_num'   => 1,
            'image_path' => $templateMeta['image_path'],
            'width'      => 1200,
            'height'     => 1700
        ]];
    }

    // 페이지 번호 -> 이미지 경로/크기 매핑
    $pageInfoMap = [];
    foreach ($pages as $idx => $p) {
        $pNum = (int)($p['page_num'] ?? ($idx + 1));
        $pageInfoMap[$pNum] = $p;
    }

    // ROI 매핑 (item_id / display_num / id)
    $roiById = [];
    foreach ($rois as $idx => $r) {
        $rId = (string)($r['display_num'] ?? $r['id'] ?? ($idx + 1));
        $roiById[$rId] = $r;
        if (!isset($roiById[(string)($idx + 1)])) {
            $roiById[(string)($idx + 1)] = $r;
        }
    }

    $tmpDir = sys_get_temp_dir() . '/ssg_qcrops_' . uniqid();
    if (!is_dir($tmpDir)) @mkdir($tmpDir, 0755, true);

    $uploadQueue = [];
    $reusedCropIds = [];
    $metaList = [];
    $gdCache = [];

    foreach ($firstRaw as $idx => $subItem) {
        $qNum = $idx + 1;
        $itemId = (string)($subItem['item_id'] ?? $subItem['display_num'] ?? $subItem['id'] ?? $qNum);
        $roi = $roiById[$itemId] ?? $roiById[(string)$qNum] ?? ($rois[$idx] ?? null);

        $rawType = strtolower((string)($subItem['type'] ?? $roi['type'] ?? 'objective'));
        if (in_array($rawType, ['subjective', 'essay', '서술형'])) {
            $typeLabel = '서술형';
        } elseif (in_array($rawType, ['short', 'text', '단답형'])) {
            $typeLabel = '단답형';
        } else {
            $typeLabel = '객관식';
        }

        $maxScore = (float)($subItem['score'] ?? $roi['score'] ?? 0);
        if ($maxScore <= 0 && !empty($roi['score'])) $maxScore = (float)$roi['score'];
        $answerText = trim((string)($roi['answer'] ?? $subItem['correct_answer'] ?? $subItem['answer'] ?? '-'));
        if ($answerText === '') $answerText = '-';

        $cropPath = null;
        if ($roi && function_exists('imagecreatefromstring')) {
            $pNum = (int)($roi['page'] ?? 1);
            $pInfo = $pageInfoMap[$pNum] ?? ($pageInfoMap[1] ?? null);
            $relImg = $pInfo['image_path'] ?? '';
            $absImg = $relImg ? (APP_ROOT . (strpos($relImg, '/') === 0 ? $relImg : '/' . $relImg)) : '';

            if ($absImg && file_exists($absImg)) {
                if (!isset($gdCache[$absImg])) {
                    $imgBytes = @file_get_contents($absImg);
                    $gdCache[$absImg] = $imgBytes ? @imagecreatefromstring($imgBytes) : false;
                }
                $srcImg = $gdCache[$absImg];
                if ($srcImg) {
                    $imgW = imagesx($srcImg);
                    $imgH = imagesy($srcImg);
                    $baseW = (float)($pInfo['width'] ?? $imgW);
                    $baseH = (float)($pInfo['height'] ?? $imgH);
                    if ($baseW <= 0) $baseW = $imgW;
                    if ($baseH <= 0) $baseH = $imgH;

                    $rx = (float)($roi['x'] ?? 0);
                    $ry = (float)($roi['y'] ?? 0);
                    $rw = (float)($roi['w'] ?? 300);
                    $rh = (float)($roi['h'] ?? 120);

                    if (!empty($roi['num_roi']['w'])) {
                        $nx = (float)$roi['num_roi']['x'];
                        $ny = (float)$roi['num_roi']['y'];
                        $nw = (float)$roi['num_roi']['w'];
                        $nh = (float)$roi['num_roi']['h'];
                        $x2 = max($rx + $rw, $nx + $nw);
                        $y2 = max($ry + $rh, $ny + $nh);
                        $rx = min($rx, $nx);
                        $ry = min($ry, $ny);
                        $rw = $x2 - $rx;
                        $rh = $y2 - $ry;
                    }

                    $scaleX = $imgW / $baseW;
                    $scaleY = $imgH / $baseH;
                    $pad = 16;
                    $cx = max(0, (int)round($rx * $scaleX) - $pad);
                    $cy = max(0, (int)round($ry * $scaleY) - $pad);
                    $cw = min($imgW - $cx, max(60, (int)round($rw * $scaleX) + $pad * 2));
                    $ch = min($imgH - $cy, max(40, (int)round($rh * $scaleY) + $pad * 2));

                    $cropImg = imagecreatetruecolor($cw, $ch);
                    imagecopy($cropImg, $srcImg, 0, 0, $cx, $cy, $cw, $ch);
                    $tmpFile = $tmpDir . "/Q{$qNum}.jpg";
                    $driveCropName = "Q{$qNum}_question.jpg";
                    if (imagejpeg($cropImg, $tmpFile, 85)) {
                        $cropPath = $tmpFile;
                        $localMd5 = @md5_file($tmpFile) ?: '';
                        $existingMeta = $existingFilesMap[$driveCropName] ?? null;
                        if (is_array($existingMeta) && !empty($existingMeta['id']) && $localMd5 !== '' && $existingMeta['md5'] === $localMd5) {
                            $reusedCropIds["q_{$qNum}"] = $existingMeta['id'];
                        } else {
                            $uploadQueue[] = [
                                'key'      => "q_{$qNum}",
                                'path'     => $tmpFile,
                                'name'     => $driveCropName,
                                'parentId' => $examFolderId
                            ];
                        }
                    }
                    imagedestroy($cropImg);
                }
            }
        }

        $metaList[] = [
            'qNum'      => $qNum,
            'label'     => "Q{$qNum}",
            'type'      => $typeLabel,
            'maxScore'  => $maxScore,
            'answer'    => $answerText,
            'driveId'   => null,
            'cropPath'  => $cropPath
        ];
    }

    foreach ($gdCache as $im) {
        if ($im) imagedestroy($im);
    }

    if (!empty($uploadQueue) || !empty($reusedCropIds)) {
        $uploaded = !empty($uploadQueue) ? uploadDriveFilesParallel($accessToken, $uploadQueue, 6) : [];
        $allIds = array_merge($reusedCropIds, $uploaded);

        $permTargetIds = [];
        foreach ($metaList as &$m) {
            $k = "q_{$m['qNum']}";
            if (!empty($allIds[$k])) {
                $m['driveId'] = $allIds[$k];
                $permTargetIds[] = $m['driveId'];
            }
        }
        unset($m);

        $permRes = setDriveFilesAnyoneReadableParallel($accessToken, $permTargetIds, 6);
        if (!empty($permRes['failed'])) {
            $warnings[] = '문항 크롭 이미지 ' . count($permRes['failed']) . '건의 공개 권한 설정에 실패해 시트 내 일부 이미지가 표시되지 않을 수 있습니다.';
        }
    }

    // 임시 크롭 파일 정리
    if (is_dir($tmpDir)) {
        foreach (glob($tmpDir . '/*') as $f) {
            if (is_file($f)) @unlink($f);
        }
        @rmdir($tmpDir);
    }

    return $metaList;
}

/**
 * 10. 평가 결과 및 동적 수식 일괄 기록 (추천 통합안: KPI + 히트맵 + 헤더 링크/메모 + 재지도 문항 상세)
 */
function writeExamScoresToSheet($accessToken, $spreadsheetId, $examName, $examData, $questionMeta = []) {
    if (empty($examData)) return false;

    $templateSheetId = getOrCopyTemplateSheetId($accessToken, $spreadsheetId, '_평가템플릿');
    if (!$templateSheetId) {
        throw new Exception("마스터 및 학급 시트에서 '_평가템플릿'을 찾을 수 없습니다.");
    }

    $newSheetId = duplicateSheetToExam($accessToken, $spreadsheetId, $templateSheetId, $examName);

    $studentCount    = count($examData);
    $firstStudentRow = 6;
    $lastStudentRow  = $firstStudentRow + $studentCount - 1;

    $firstRaw = is_string($examData[0]['raw_results'] ?? null)
        ? json_decode($examData[0]['raw_results'], true)
        : ($examData[0]['raw_results'] ?? []);

    $itemCount = is_array($firstRaw) ? count($firstRaw) : 0;

    if (empty($questionMeta) && $itemCount > 0) {
        foreach ($firstRaw as $idx => $subItem) {
            $qNum = $idx + 1;
            $questionMeta[] = [
                'qNum'     => $qNum,
                'label'    => "Q{$qNum}",
                'type'     => '문항',
                'maxScore' => (float)($subItem['score'] ?? 0),
                'answer'   => '-',
                'driveId'  => null
            ];
        }
    }

    $headerRow = ["번호", "학생 이름", "총점"];
    for ($i = 0; $i < $itemCount; $i++) {
        $m = $questionMeta[$i] ?? ['qNum' => $i + 1, 'maxScore' => 0, 'driveId' => null];
        $qLabel = "Q" . ($i + 1);
        $scoreStr = ($m['maxScore'] > 0) ? "\n(" . rtrim(rtrim(number_format((float)$m['maxScore'], 1, '.', ''), '0'), '.') . ")" : "";
        $displayTitle = $qLabel . $scoreStr;
        if (!empty($m['driveId'])) {
            $headerRow[] = "=HYPERLINK(\"https://drive.google.com/file/d/{$m['driveId']}/view\", \"{$displayTitle}\")";
        } else {
            $headerRow[] = $displayTitle;
        }
    }
    $headerRow[] = "지도 구분";
    $headerRow[] = "틀린 문항";
    $headerRow[] = "채점 일시";
    $headerRow[] = "시험지 원본";
    $headerRow[] = "RAW_DATA_HIDDEN";

    $guideColIdx   = 3 + $itemCount;
    $wrongColIdx   = 4 + $itemCount;
    $timeColIdx    = 5 + $itemCount;
    $linkColIdx    = 6 + $itemCount;
    $rawColIdx     = 7 + $itemCount;

    $wrongStudentsByQ = array_fill(0, $itemCount, []);
    $passCountByQ     = array_fill(0, $itemCount, 0);

    $studentRows = [];
    foreach ($examData as $sIdx => $item) {
        $rowNum = $firstStudentRow + $sIdx;
        $stName = (string)($item['student_name'] ?? '');
        $rawArr = is_string($item['raw_results'] ?? null)
            ? json_decode($item['raw_results'], true)
            : ($item['raw_results'] ?? []);

        $rawJson = json_encode($rawArr, JSON_UNESCAPED_UNICODE);

        $row = [
            $sIdx + 1,
            $stName,
            (float)($item['total_score'] ?? 0)
        ];

        $wrongLabels = [];
        if (is_array($rawArr)) {
            foreach ($rawArr as $qIdx => $subItem) {
                $sc = (float)($subItem['currentScore'] ?? ($subItem['isCorrect'] ?? false ? ($subItem['score'] ?? 0) : 0));
                $row[] = $sc;

                $maxSc = (float)($questionMeta[$qIdx]['maxScore'] ?? $subItem['score'] ?? 0);
                if ($maxSc > 0) {
                    $isFull = ($sc >= $maxSc - 0.001);
                } else {
                    $stVal = $subItem['status'] ?? null;
                    $isFull = !empty($subItem['isCorrect']) || $stVal === 1 || $stVal === 'correct';
                }
                if ($isFull) {
                    if ($qIdx < $itemCount) $passCountByQ[$qIdx]++;
                } else {
                    if ($maxSc > 0) {
                        $wrongLabels[] = "Q" . ($qIdx + 1);
                    }
                    if ($qIdx < $itemCount) $wrongStudentsByQ[$qIdx][] = $stName;
                }
            }
        }

        $row[] = "=IF(C{$rowNum}<80,\"보충필요\",IF(C{$rowNum}>=90,\"우수\",\"양호\"))";
        $row[] = !empty($wrongLabels) ? implode(', ', $wrongLabels) : '-';
        $row[] = date('Y-m-d H:i');

        $driveFileId = $item['drive_file_id'] ?? null;
        if (!$driveFileId && is_array($rawArr)) {
            foreach ($rawArr as $subItem) {
                if (!empty($subItem['drive_file_id'])) {
                    $driveFileId = $subItem['drive_file_id'];
                    break;
                }
            }
        }
        $row[] = $driveFileId
            ? "=HYPERLINK(\"https://drive.google.com/file/d/{$driveFileId}/view\", \"시험지 보기\")"
            : "-";

        $row[] = $rawJson;
        $studentRows[] = $row;
    }

    $weakQuestions = [];
    for ($i = 0; $i < $itemCount; $i++) {
        $maxSc = (float)($questionMeta[$i]['maxScore'] ?? 0);
        $rate = $studentCount > 0 ? round(($passCountByQ[$i] / $studentCount) * 100) : 0;
        $questionMeta[$i]['passRate'] = $rate;
        if ($maxSc > 0 && $rate < 70) {
            $weakQuestions[] = [
                'idx'      => $i,
                'qNum'     => $i + 1,
                'label'    => "Q" . ($i + 1),
                'type'     => $questionMeta[$i]['type'] ?? '문항',
                'maxScore' => $maxSc,
                'answer'   => $questionMeta[$i]['answer'] ?? '-',
                'driveId'  => $questionMeta[$i]['driveId'] ?? null,
                'rate'     => $rate,
                'wrong'    => $wrongStudentsByQ[$i] ?? []
            ];
        }
    }
    usort($weakQuestions, function ($a, $b) {
        return $a['rate'] <=> $b['rate'];
    });

    $allSortedByRate = array_values(array_filter($questionMeta, function ($m) {
        return ((float)($m['maxScore'] ?? 0)) > 0;
    }));
    usort($allSortedByRate, function ($a, $b) {
        return ($a['passRate'] ?? 100) <=> ($b['passRate'] ?? 100);
    });
    $top3Parts = [];
    foreach (array_slice($allSortedByRate, 0, 3) as $wq) {
        $top3Parts[] = "{$wq['label']}({$wq['passRate']}%)";
    }
    $top3Text = !empty($top3Parts) ? implode(' · ', $top3Parts) : '-';

    $row1Title = ["📊 {$examName} 채점 결과"];
    $row2KpiLabel = ["", "학급 평균", "최고점", "최저점", "응시 인원", "90점 이상", "80점대", "80점 미만", "⚠️ 재지도 TOP 3"];
    $row3KpiValue = [
        "",
        "=AVERAGE(C{$firstStudentRow}:C{$lastStudentRow})",
        "=MAX(C{$firstStudentRow}:C{$lastStudentRow})",
        "=MIN(C{$firstStudentRow}:C{$lastStudentRow})",
        "=COUNTA(B{$firstStudentRow}:B{$lastStudentRow})",
        "=COUNTIF(C{$firstStudentRow}:C{$lastStudentRow},\">=90\")",
        "=COUNTIFS(C{$firstStudentRow}:C{$lastStudentRow},\">=80\",C{$firstStudentRow}:C{$lastStudentRow},\"<90\")",
        "=COUNTIF(C{$firstStudentRow}:C{$lastStudentRow},\"<80\")",
        $top3Text
    ];

    $bottomAvgRow  = ["", "문항별 평균", "=AVERAGE(C{$firstStudentRow}:C{$lastStudentRow})"];
    $bottomRateRow = ["", "문항별 정답률", "-"];
    for ($i = 0; $i < $itemCount; $i++) {
        $colLetter = getColLetter(4 + $i);
        $bottomAvgRow[] = "=AVERAGE({$colLetter}{$firstStudentRow}:{$colLetter}{$lastStudentRow})";

        $maxSc = (float)($questionMeta[$i]['maxScore'] ?? 0);
        if ($maxSc > 0) {
            $thr = $maxSc - 0.001;
            $bottomRateRow[] = "=COUNTIF({$colLetter}{$firstStudentRow}:{$colLetter}{$lastStudentRow},\">={$thr}\")/COUNTA(B{$firstStudentRow}:B{$lastStudentRow})";
        } else {
            $bottomRateRow[] = "=COUNTIF({$colLetter}{$firstStudentRow}:{$colLetter}{$lastStudentRow},\">0\")/COUNTA(B{$firstStudentRow}:B{$lastStudentRow})";
        }
    }

    $allValues = [];
    $allValues[] = $row1Title;
    $allValues[] = $row2KpiLabel;
    $allValues[] = $row3KpiValue;
    $allValues[] = [];
    $allValues[] = $headerRow;

    foreach ($studentRows as $sRow) {
        $allValues[] = $sRow;
    }
    $avgRowNum  = count($allValues) + 1;
    $allValues[] = $bottomAvgRow;
    $rateRowNum = count($allValues) + 1;
    $allValues[] = $bottomRateRow;

    $weakTitleRowNum = null;
    $weakHeaderRowNum = null;
    $weakDataStartRowNum = null;
    if (!empty($weakQuestions)) {
        $allValues[] = [];
        $weakTitleRowNum = count($allValues) + 1;
        $allValues[] = ["", "📌 재지도 필요 문항 상세 (정답률 70% 미만)"];
        $weakHeaderRowNum = count($allValues) + 1;
        // 병합 레이아웃: B(문항), C(유형·배점), D:G(문제 미리보기), H:I(정답), J(정답률), K:Q(틀린 학생 명단)
        $allValues[] = ["", "문항", "유형·배점", "문제 미리보기", "", "", "", "정답", "", "정답률", "틀린 학생 명단"];
        $weakDataStartRowNum = count($allValues) + 1;

        foreach ($weakQuestions as $wq) {
            $scoreTxt = ($wq['maxScore'] > 0) ? rtrim(rtrim(number_format((float)$wq['maxScore'], 1, '.', ''), '0'), '.') . "점" : "-";
            $previewFormula = !empty($wq['driveId'])
                ? "=IMAGE(\"https://drive.google.com/uc?export=view&id={$wq['driveId']}\")"
                : "-";
            $wrongTxt = !empty($wq['wrong']) ? (implode(', ', $wq['wrong']) . " (" . count($wq['wrong']) . "명)") : "-";
            $allValues[] = [
                "",
                $wq['label'],
                "{$wq['type']} · {$scoreTxt}",
                $previewFormula,
                "", "", "",
                $wq['answer'],
                "",
                $wq['rate'] / 100,
                $wrongTxt
            ];
        }
    }

    $range = urlencode("{$examName}!A1");
    $updateUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/{$range}?valueInputOption=USER_ENTERED";

    $uCh = curl_init($updateUrl);
    curl_setopt_array($uCh, [
        CURLOPT_CUSTOMREQUEST  => 'PUT',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => json_encode(['values' => $allValues], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $response = json_decode(curl_exec($uCh), true);
    curl_close($uCh);

    if (!isset($response['updatedRows'])) {
        return false;
    }

    $requests = [];

    $requests[] = [
        'updateSheetProperties' => [
            'properties' => [
                'sheetId' => $newSheetId,
                'gridProperties' => [
                    'frozenRowCount'    => 5,
                    'frozenColumnCount' => 3
                ]
            ],
            'fields' => 'gridProperties.frozenRowCount,gridProperties.frozenColumnCount'
        ]
    ];

    $requests[] = [
        'updateDimensionProperties' => [
            'range' => [
                'sheetId'    => $newSheetId,
                'dimension'  => 'COLUMNS',
                'startIndex' => $rawColIdx,
                'endIndex'   => $rawColIdx + 1
            ],
            'properties' => ['hiddenByUser' => true],
            'fields'     => 'hiddenByUser'
        ]
    ];

    $colWidths = [
        [0, 1, 44],
        [1, 2, 92],
        [2, 3, 64],
        [3, 3 + $itemCount, 54],
        [$guideColIdx, $guideColIdx + 1, 82],
        [$wrongColIdx, $wrongColIdx + 1, 160],
        [$timeColIdx,  $timeColIdx + 1, 122],
        [$linkColIdx,  $linkColIdx + 1, 90],
    ];
    foreach ($colWidths as [$sC, $eC, $px]) {
        $requests[] = [
            'updateDimensionProperties' => [
                'range' => [
                    'sheetId'    => $newSheetId,
                    'dimension'  => 'COLUMNS',
                    'startIndex' => $sC,
                    'endIndex'   => $eC
                ],
                'properties' => ['pixelSize' => $px],
                'fields'     => 'pixelSize'
            ]
        ];
    }

    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 0, 'endColumnIndex' => 9],
            'cell'  => [
                'userEnteredFormat' => [
                    'textFormat' => ['bold' => true, 'fontSize' => 12, 'foregroundColor' => ['red' => 0.06, 'green' => 0.09, 'blue' => 0.16]]
                ]
            ],
            'fields' => 'userEnteredFormat.textFormat'
        ]
    ];

    $kpiPalette = [
        [1, ['red' => 0.93, 'green' => 0.96, 'blue' => 1.0],  ['red' => 0.11, 'green' => 0.31, 'blue' => 0.85]],
        [2, ['red' => 0.92, 'green' => 0.99, 'blue' => 0.96], ['red' => 0.02, 'green' => 0.47, 'blue' => 0.34]],
        [3, ['red' => 1.0,  'green' => 0.94, 'blue' => 0.95], ['red' => 0.75, 'green' => 0.07, 'blue' => 0.24]],
        [4, ['red' => 0.96, 'green' => 0.97, 'blue' => 0.98], ['red' => 0.20, 'green' => 0.25, 'blue' => 0.33]],
        [5, ['red' => 0.93, 'green' => 0.95, 'blue' => 1.0],  ['red' => 0.26, 'green' => 0.22, 'blue' => 0.79]],
        [6, ['red' => 0.93, 'green' => 0.95, 'blue' => 1.0],  ['red' => 0.26, 'green' => 0.22, 'blue' => 0.79]],
        [7, ['red' => 1.0,  'green' => 0.94, 'blue' => 0.95], ['red' => 0.75, 'green' => 0.07, 'blue' => 0.24]],
        [8, ['red' => 1.0,  'green' => 0.98, 'blue' => 0.90], ['red' => 0.57, 'green' => 0.25, 'blue' => 0.05]],
    ];
    foreach ($kpiPalette as [$colIdx, $bgCol, $fgCol]) {
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 1, 'endRowIndex' => 2, 'startColumnIndex' => $colIdx, 'endColumnIndex' => $colIdx + 1],
                'cell'  => [
                    'userEnteredFormat' => [
                        'backgroundColor'     => $bgCol,
                        'horizontalAlignment' => 'CENTER',
                        'textFormat'          => ['bold' => true, 'fontSize' => 9, 'foregroundColor' => $fgCol]
                    ]
                ],
                'fields' => 'userEnteredFormat(backgroundColor,horizontalAlignment,textFormat)'
            ]
        ];
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 2, 'endRowIndex' => 3, 'startColumnIndex' => $colIdx, 'endColumnIndex' => $colIdx + 1],
                'cell'  => [
                    'userEnteredFormat' => [
                        'backgroundColor'     => $bgCol,
                        'horizontalAlignment' => 'CENTER',
                        'textFormat'          => ['bold' => true, 'fontSize' => ($colIdx === 8 ? 10 : 12), 'foregroundColor' => $fgCol]
                    ]
                ],
                'fields' => 'userEnteredFormat(backgroundColor,horizontalAlignment,textFormat)'
            ]
        ];
    }
    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 2, 'endRowIndex' => 3, 'startColumnIndex' => 1, 'endColumnIndex' => 2],
            'cell'  => ['userEnteredFormat' => ['numberFormat' => ['type' => 'NUMBER', 'pattern' => '0.0']]],
            'fields' => 'userEnteredFormat.numberFormat'
        ]
    ];

    // 4행 여백 & 5행 헤더 높이(38px) & 상단 재지도 TOP3 4열 병합(I2:L3)
    $requests[] = [
        'updateDimensionProperties' => [
            'range'      => ['sheetId' => $newSheetId, 'dimension' => 'ROWS', 'startIndex' => 3, 'endIndex' => 4],
            'properties' => ['pixelSize' => 10],
            'fields'     => 'pixelSize'
        ]
    ];
    $requests[] = [
        'updateDimensionProperties' => [
            'range'      => ['sheetId' => $newSheetId, 'dimension' => 'ROWS', 'startIndex' => 4, 'endIndex' => 5],
            'properties' => ['pixelSize' => 38],
            'fields'     => 'pixelSize'
        ]
    ];
    $requests[] = [
        'mergeCells' => [
            'range'     => ['sheetId' => $newSheetId, 'startRowIndex' => 1, 'endRowIndex' => 2, 'startColumnIndex' => 8, 'endColumnIndex' => 13],
            'mergeType' => 'MERGE_ALL'
        ]
    ];
    $requests[] = [
        'mergeCells' => [
            'range'     => ['sheetId' => $newSheetId, 'startRowIndex' => 2, 'endRowIndex' => 3, 'startColumnIndex' => 8, 'endColumnIndex' => 13],
            'mergeType' => 'MERGE_ALL'
        ]
    ];
    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 1, 'endRowIndex' => 3, 'startColumnIndex' => 8, 'endColumnIndex' => 13],
            'cell'  => [
                'userEnteredFormat' => [
                    'backgroundColor'     => ['red' => 1.0, 'green' => 0.98, 'blue' => 0.90],
                    'horizontalAlignment' => 'CENTER',
                    'textFormat'          => ['bold' => true, 'fontSize' => 10, 'foregroundColor' => ['red' => 0.57, 'green' => 0.25, 'blue' => 0.05]]
                ]
            ],
            'fields' => 'userEnteredFormat(backgroundColor,horizontalAlignment,textFormat)'
        ]
    ];
    // 상단 KPI 카드 테두리
    $thinBorder = ['style' => 'SOLID', 'width' => 1, 'color' => ['red' => 0.80, 'green' => 0.84, 'blue' => 0.88]];
    $requests[] = [
        'updateBorders' => [
            'range'           => ['sheetId' => $newSheetId, 'startRowIndex' => 1, 'endRowIndex' => 3, 'startColumnIndex' => 1, 'endColumnIndex' => 13],
            'top'             => $thinBorder,
            'bottom'          => $thinBorder,
            'left'            => $thinBorder,
            'right'           => $thinBorder,
            'innerHorizontal' => $thinBorder,
            'innerVertical'   => $thinBorder
        ]
    ];

    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 4, 'endRowIndex' => 5, 'startColumnIndex' => 0, 'endColumnIndex' => $rawColIdx],
            'cell'  => [
                'userEnteredFormat' => [
                    'backgroundColor'     => ['red' => 0.12, 'green' => 0.16, 'blue' => 0.23],
                    'horizontalAlignment' => 'CENTER',
                    'verticalAlignment'   => 'MIDDLE',
                    'wrapStrategy'        => 'WRAP',
                    'textFormat'          => ['bold' => true, 'fontSize' => 9.5, 'foregroundColor' => ['red' => 1, 'green' => 1, 'blue' => 1]]
                ]
            ],
            'fields' => 'userEnteredFormat(backgroundColor,horizontalAlignment,verticalAlignment,wrapStrategy,textFormat)'
        ]
    ];
    // 성적표 본문 테두리
    $requests[] = [
        'updateBorders' => [
            'range'           => ['sheetId' => $newSheetId, 'startRowIndex' => 4, 'endRowIndex' => $rateRowNum, 'startColumnIndex' => 0, 'endColumnIndex' => $rawColIdx],
            'top'             => $thinBorder,
            'bottom'          => $thinBorder,
            'left'            => $thinBorder,
            'right'           => $thinBorder,
            'innerHorizontal' => $thinBorder,
            'innerVertical'   => $thinBorder
        ]
    ];

    for ($i = 0; $i < $itemCount; $i++) {
        $m = $questionMeta[$i];
        $scTxt = ($m['maxScore'] > 0) ? rtrim(rtrim(number_format((float)$m['maxScore'], 1, '.', ''), '0'), '.') . "점" : "-";
        $noteTxt = "문항: Q" . ($i + 1) . "\n유형: {$m['type']}\n배점: {$scTxt}\n정답: {$m['answer']}";
        $requests[] = [
            'updateCells' => [
                'rows'   => [['values' => [['note' => $noteTxt]]]],
                'fields' => 'note',
                'start'  => ['sheetId' => $newSheetId, 'rowIndex' => 4, 'columnIndex' => 3 + $i]
            ]
        ];
    }

    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 5, 'endRowIndex' => $rateRowNum, 'startColumnIndex' => 0, 'endColumnIndex' => $rawColIdx],
            'cell'  => [
                'userEnteredFormat' => [
                    'horizontalAlignment' => 'CENTER',
                    'verticalAlignment'   => 'MIDDLE',
                    'textFormat'          => ['fontSize' => 10]
                ]
            ],
            'fields' => 'userEnteredFormat(horizontalAlignment,verticalAlignment,textFormat.fontSize)'
        ]
    ];
    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => 5, 'endRowIndex' => $lastStudentRow, 'startColumnIndex' => $wrongColIdx, 'endColumnIndex' => $wrongColIdx + 1],
            'cell'  => ['userEnteredFormat' => ['horizontalAlignment' => 'LEFT']],
            'fields' => 'userEnteredFormat.horizontalAlignment'
        ]
    ];

    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $avgRowNum - 1, 'endRowIndex' => $avgRowNum, 'startColumnIndex' => 2, 'endColumnIndex' => 3 + $itemCount],
            'cell'  => [
                'userEnteredFormat' => [
                    'backgroundColor' => ['red' => 0.95, 'green' => 0.96, 'blue' => 0.98],
                    'textFormat'      => ['bold' => true],
                    'numberFormat'    => ['type' => 'NUMBER', 'pattern' => '0.0']
                ]
            ],
            'fields' => 'userEnteredFormat(backgroundColor,textFormat.bold,numberFormat)'
        ]
    ];
    $requests[] = [
        'repeatCell' => [
            'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $rateRowNum - 1, 'endRowIndex' => $rateRowNum, 'startColumnIndex' => 3, 'endColumnIndex' => 3 + $itemCount],
            'cell'  => [
                'userEnteredFormat' => [
                    'backgroundColor' => ['red' => 0.97, 'green' => 0.98, 'blue' => 0.99],
                    'textFormat'      => ['bold' => true],
                    'numberFormat'    => ['type' => 'PERCENT', 'pattern' => '0%']
                ]
            ],
            'fields' => 'userEnteredFormat(backgroundColor,textFormat.bold,numberFormat)'
        ]
    ];

    for ($i = 0; $i < $itemCount; $i++) {
        $qRange = ['sheetId' => $newSheetId, 'startRowIndex' => 5, 'endRowIndex' => $lastStudentRow, 'startColumnIndex' => 3 + $i, 'endColumnIndex' => 4 + $i];
        $maxSc = (float)($questionMeta[$i]['maxScore'] ?? 0);

        $requests[] = [
            'addConditionalFormatRule' => [
                'rule' => [
                    'ranges' => [$qRange],
                    'booleanRule' => [
                        'condition' => ['type' => 'NUMBER_EQ', 'values' => [['userEnteredValue' => '0']]],
                        'format'    => [
                            'backgroundColor' => ['red' => 1.0, 'green' => 0.89, 'blue' => 0.90],
                            'textFormat'      => ['bold' => true, 'foregroundColor' => ['red' => 0.75, 'green' => 0.07, 'blue' => 0.24]]
                        ]
                    ]
                ],
                'index' => 0
            ]
        ];
        if ($maxSc > 0) {
            $thr = (string)($maxSc - 0.001);
            $requests[] = [
                'addConditionalFormatRule' => [
                    'rule' => [
                        'ranges' => [$qRange],
                        'booleanRule' => [
                            'condition' => ['type' => 'NUMBER_GREATER_THAN_EQ', 'values' => [['userEnteredValue' => $thr]]],
                            'format'    => [
                                'backgroundColor' => ['red' => 0.93, 'green' => 0.99, 'blue' => 0.96],
                                'textFormat'      => ['foregroundColor' => ['red' => 0.02, 'green' => 0.37, 'blue' => 0.27]]
                            ]
                        ]
                    ],
                    'index' => 1
                ]
            ];
            $requests[] = [
                'addConditionalFormatRule' => [
                    'rule' => [
                        'ranges' => [$qRange],
                        'booleanRule' => [
                            'condition' => ['type' => 'NUMBER_BETWEEN', 'values' => [['userEnteredValue' => '0.01'], ['userEnteredValue' => $thr]]],
                            'format'    => [
                                'backgroundColor' => ['red' => 1.0, 'green' => 0.96, 'blue' => 0.78],
                                'textFormat'      => ['bold' => true, 'foregroundColor' => ['red' => 0.57, 'green' => 0.25, 'blue' => 0.05]]
                            ]
                        ]
                    ],
                    'index' => 2
                ]
            ];
        }
    }

    $rateRange = ['sheetId' => $newSheetId, 'startRowIndex' => $rateRowNum - 1, 'endRowIndex' => $rateRowNum, 'startColumnIndex' => 3, 'endColumnIndex' => 3 + $itemCount];
    $requests[] = [
        'addConditionalFormatRule' => [
            'rule' => [
                'ranges' => [$rateRange],
                'booleanRule' => [
                    'condition' => ['type' => 'NUMBER_LESS', 'values' => [['userEnteredValue' => '0.7']]],
                    'format'    => [
                        'backgroundColor' => ['red' => 1.0, 'green' => 0.89, 'blue' => 0.90],
                        'textFormat'      => ['bold' => true, 'foregroundColor' => ['red' => 0.75, 'green' => 0.07, 'blue' => 0.24]]
                    ]
                ]
            ],
            'index' => 0
        ]
    ];

    $guideRange = ['sheetId' => $newSheetId, 'startRowIndex' => 5, 'endRowIndex' => $lastStudentRow, 'startColumnIndex' => $guideColIdx, 'endColumnIndex' => $guideColIdx + 1];
    $requests[] = [
        'addConditionalFormatRule' => [
            'rule' => [
                'ranges' => [$guideRange],
                'booleanRule' => [
                    'condition' => ['type' => 'TEXT_EQ', 'values' => [['userEnteredValue' => '보충필요']]],
                    'format'    => [
                        'backgroundColor' => ['red' => 1.0, 'green' => 0.89, 'blue' => 0.90],
                        'textFormat'      => ['bold' => true, 'foregroundColor' => ['red' => 0.75, 'green' => 0.07, 'blue' => 0.24]]
                    ]
                ]
            ],
            'index' => 0
        ]
    ];
    $requests[] = [
        'addConditionalFormatRule' => [
            'rule' => [
                'ranges' => [$guideRange],
                'booleanRule' => [
                    'condition' => ['type' => 'TEXT_EQ', 'values' => [['userEnteredValue' => '우수']]],
                    'format'    => [
                        'backgroundColor' => ['red' => 0.92, 'green' => 0.99, 'blue' => 0.96],
                        'textFormat'      => ['bold' => true, 'foregroundColor' => ['red' => 0.02, 'green' => 0.47, 'blue' => 0.34]]
                    ]
                ]
            ],
            'index' => 1
        ]
    ];

    if ($weakTitleRowNum !== null) {
        $weakEndCol = max(17, min($rawColIdx, 18));
        $requests[] = [
            'mergeCells' => [
                'range'     => ['sheetId' => $newSheetId, 'startRowIndex' => $weakTitleRowNum - 1, 'endRowIndex' => $weakTitleRowNum, 'startColumnIndex' => 1, 'endColumnIndex' => $weakEndCol],
                'mergeType' => 'MERGE_ALL'
            ]
        ];
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $weakTitleRowNum - 1, 'endRowIndex' => $weakTitleRowNum, 'startColumnIndex' => 1, 'endColumnIndex' => $weakEndCol],
                'cell'  => ['userEnteredFormat' => ['textFormat' => ['bold' => true, 'fontSize' => 11]]],
                'fields' => 'userEnteredFormat.textFormat'
            ]
        ];
        $weakEndRow = $weakDataStartRowNum + count($weakQuestions) - 1;
        // 하단 재지도 표 행 병합 (헤더 + 데이터 행): D:G(문제 미리보기), H:I(정답), K:Q(틀린 학생 명단)
        for ($r = $weakHeaderRowNum - 1; $r < $weakEndRow; $r++) {
            $requests[] = ['mergeCells' => ['range' => ['sheetId' => $newSheetId, 'startRowIndex' => $r, 'endRowIndex' => $r + 1, 'startColumnIndex' => 3, 'endColumnIndex' => 7], 'mergeType' => 'MERGE_ALL']];
            $requests[] = ['mergeCells' => ['range' => ['sheetId' => $newSheetId, 'startRowIndex' => $r, 'endRowIndex' => $r + 1, 'startColumnIndex' => 7, 'endColumnIndex' => 9], 'mergeType' => 'MERGE_ALL']];
            $requests[] = ['mergeCells' => ['range' => ['sheetId' => $newSheetId, 'startRowIndex' => $r, 'endRowIndex' => $r + 1, 'startColumnIndex' => 10, 'endColumnIndex' => $weakEndCol], 'mergeType' => 'MERGE_ALL']];
        }
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $weakHeaderRowNum - 1, 'endRowIndex' => $weakHeaderRowNum, 'startColumnIndex' => 1, 'endColumnIndex' => $weakEndCol],
                'cell'  => [
                    'userEnteredFormat' => [
                        'backgroundColor'     => ['red' => 1.0, 'green' => 0.98, 'blue' => 0.90],
                        'horizontalAlignment' => 'CENTER',
                        'verticalAlignment'   => 'MIDDLE',
                        'textFormat'          => ['bold' => true, 'foregroundColor' => ['red' => 0.57, 'green' => 0.25, 'blue' => 0.05]]
                    ]
                ],
                'fields' => 'userEnteredFormat(backgroundColor,horizontalAlignment,verticalAlignment,textFormat)'
            ]
        ];
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $weakDataStartRowNum - 1, 'endRowIndex' => $weakEndRow, 'startColumnIndex' => 1, 'endColumnIndex' => $weakEndCol],
                'cell'  => [
                    'userEnteredFormat' => [
                        'horizontalAlignment' => 'CENTER',
                        'verticalAlignment'   => 'MIDDLE',
                        'wrapStrategy'        => 'WRAP'
                    ]
                ],
                'fields' => 'userEnteredFormat(horizontalAlignment,verticalAlignment,wrapStrategy)'
            ]
        ];
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $weakDataStartRowNum - 1, 'endRowIndex' => $weakEndRow, 'startColumnIndex' => 10, 'endColumnIndex' => $weakEndCol],
                'cell'  => ['userEnteredFormat' => ['horizontalAlignment' => 'LEFT']],
                'fields' => 'userEnteredFormat.horizontalAlignment'
            ]
        ];
        $requests[] = [
            'updateDimensionProperties' => [
                'range' => [
                    'sheetId'    => $newSheetId,
                    'dimension'  => 'ROWS',
                    'startIndex' => $weakDataStartRowNum - 1,
                    'endIndex'   => $weakEndRow
                ],
                'properties' => ['pixelSize' => 92],
                'fields'     => 'pixelSize'
            ]
        ];
        $requests[] = [
            'repeatCell' => [
                'range' => ['sheetId' => $newSheetId, 'startRowIndex' => $weakDataStartRowNum - 1, 'endRowIndex' => $weakEndRow, 'startColumnIndex' => 9, 'endColumnIndex' => 10],
                'cell'  => [
                    'userEnteredFormat' => [
                        'numberFormat' => ['type' => 'PERCENT', 'pattern' => '0%'],
                        'textFormat'   => ['bold' => true, 'foregroundColor' => ['red' => 0.75, 'green' => 0.07, 'blue' => 0.24]]
                    ]
                ],
                'fields' => 'userEnteredFormat(numberFormat,textFormat)'
            ]
        ];
        $requests[] = [
            'updateBorders' => [
                'range'           => ['sheetId' => $newSheetId, 'startRowIndex' => $weakHeaderRowNum - 1, 'endRowIndex' => $weakEndRow, 'startColumnIndex' => 1, 'endColumnIndex' => $weakEndCol],
                'top'             => $thinBorder,
                'bottom'          => $thinBorder,
                'left'            => $thinBorder,
                'right'           => $thinBorder,
                'innerHorizontal' => $thinBorder,
                'innerVertical'   => $thinBorder
            ]
        ];
    }

    $batchUrl = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}:batchUpdate";
    $bCh = curl_init($batchUrl);
    curl_setopt_array($bCh, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => json_encode(['requests' => $requests], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    curl_exec($bCh);
    curl_close($bCh);

    return ['success' => true, 'sheet_gid' => $newSheetId];
}

/**
 * 11. 복원 데이터 읽기
 */
function readExamScoresFromSheet($accessToken, $spreadsheetId, $examName) {
    $range = urlencode("{$examName}!A6:ZZ200");
    $url = "https://sheets.googleapis.com/v4/spreadsheets/{$spreadsheetId}/values/{$range}";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);

    $values = $res['values'] ?? [];
    $studentResults = [];

    foreach ($values as $row) {
        if (empty($row[1])) continue;

        $rawJson = null;
        for ($i = count($row) - 1; $i >= 3; $i--) {
            $cellVal = trim((string)($row[$i] ?? ''));
            $isJsonFormat = (substr($cellVal, 0, 1) === '[') && (substr($cellVal, -1) === ']');
            if ($isJsonFormat) {
                $rawJson = $cellVal;
                break;
            }
        }
        if ($rawJson === null) continue;

        $studentResults[] = [
            'student_name'     => (string)($row[1]),
            'total_score'      => (float)($row[2] ?? 0),
            'raw_results_json' => $rawJson
        ];
    }

    return $studentResults;
}

/**
 * 12. 구글 드라이브 파일 덮어쓰기 (PATCH)
 */
function updateDriveFile($accessToken, $fileId, $filePath) {
    if (!file_exists($filePath)) return null;

    $url = "https://www.googleapis.com/upload/drive/v3/files/{$fileId}?uploadType=media";
    $fileData = file_get_contents($filePath);
    $mimeType = mime_content_type($filePath) ?: 'image/jpeg';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PATCH',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $fileData,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: ' . $mimeType,
            'Content-Length: ' . strlen($fileData)
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);

    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);
    return $res['id'] ?? null;
}



/**
 * 알파벳 열 변환 헬퍼 함수
 */
function getColLetter($num) {
    $num = (int)$num;
    $numeric = ($num - 1) % 26;
    $letter = chr(65 + $numeric);
    $num2 = (int)(($num - 1) / 26);
    if ($num2 > 0) {
        return getColLetter($num2) . $letter;
    } else {
        return $letter;
    }
}

/**
 * 구글 드라이브 파일/폴더 이름 변경 (PATCH)
 */
function renameDriveItem($accessToken, $fileId, $newName) {
    if (!$fileId || !$newName) return false;

    $url = "https://www.googleapis.com/drive/v3/files/{$fileId}";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'PATCH',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => json_encode(['name' => $newName]),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json'
        ],
        CURLOPT_SSL_VERIFYPEER => true
    ]);
    $res = json_decode(curl_exec($ch), true);
    curl_close($ch);
    return isset($res['id']);
}

