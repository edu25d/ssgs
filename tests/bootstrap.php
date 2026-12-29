<?php
/**
 * 테스트 부트스트랩.
 *
 * 순수 함수 파일만 include한다. 확인한 부작용:
 * - config/env.php: APP_ROOT 상수 정의 + app/.env가 있으면 읽어 $_ENV 등록.
 *   CI에는 .env가 없어 무해하고, DB 연결/세션 시작은 없다.
 * - includes/grading/objective.php: env.php만 require. 함수 정의뿐.
 * - includes/common/utils.php: 함수 정의뿐.
 * config/db.php는 PDO 연결과 세션을 시작하므로 테스트에서 include하지 않는다.
 */

$root = dirname(__DIR__);

require_once $root . '/app/config/env.php';
require_once $root . '/app/includes/common/utils.php';
require_once $root . '/app/includes/grading/objective.php';
