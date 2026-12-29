-- 쌤글라스(ssgs) DB 스키마
--
-- 주의: 이 파일은 코드(app/includes/common/db_migration.php의 마이그레이션과
-- 전체 쿼리)에서 복원한 것이다. 실DB와 대조한 것이 아니므로, 컬럼 타입·길이·
-- 기본값·인덱스 중 마이그레이션 코드에 명시되지 않은 부분은 추정이다.
-- 실DB 대조 미확인 (2026-12-29 작성).
--
-- 목적: 테스트 계정 복제(3단계) 시 빈 DB를 세우는 기준. 실DB에 그대로 실행해
-- 기존 테이블을 바꾸는 용도가 아니다.
-- 위치: 웹 루트(app/) 밖에 둔다. app/ 아래에 두면 웹에서 읽힐 수 있다.

SET NAMES utf8mb4;

-- 교사 계정 (구글 로그인 중심, password_hash는 키오스크/레거시)
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(100) NOT NULL,
    `name` VARCHAR(100) NULL,
    `email` VARCHAR(100) NULL,
    `google_id` VARCHAR(100) NULL,
    `kiosk_rank` INT NOT NULL DEFAULT 0,
    `role` VARCHAR(20) NOT NULL DEFAULT 'beta',          -- internal / beta / demo
    `password_hash` VARCHAR(255) NULL,
    `google_access_token` TEXT NULL,                     -- 타입 추정
    `google_refresh_token` TEXT NULL,                    -- 타입 추정
    `google_root_folder_id` VARCHAR(255) NULL,           -- 타입 추정
    `google_folder_name` VARCHAR(255) NULL,              -- 타입 추정
    `created_at` DATETIME NULL,                          -- 타입 추정
    UNIQUE KEY `uniq_user_email` (`email`),
    INDEX `idx_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 학급
CREATE TABLE IF NOT EXISTS `classes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `class_name` VARCHAR(255) NOT NULL,                  -- 타입 추정
    `class_salt` VARCHAR(32) NOT NULL DEFAULT '',
    `kiosk_code` VARCHAR(255) NULL,                      -- 존재만 확인(마이그레이션 AFTER 절), 타입 추정
    `class_password` VARCHAR(255) NULL,
    `drive_folder_id` VARCHAR(255) NULL,                 -- 타입 추정
    `sheet_id` VARCHAR(255) NULL,                        -- 타입 추정
    `is_active` TINYINT NOT NULL DEFAULT 1,              -- 타입 추정
    INDEX `idx_classes_user` (`user_id`)                 -- 추정
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 학생 (제로-지식: 이름 대신 student_hash 중심, name은 레거시 잔존)
CREATE TABLE IF NOT EXISTS `students` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `class_id` INT NOT NULL,
    `student_hash` VARCHAR(32) NOT NULL,
    `name` VARCHAR(100) NULL,                            -- 레거시, 타입 추정
    `pin` VARCHAR(255) NULL,                             -- 타입 추정
    `is_initial_pin` TINYINT NOT NULL DEFAULT 1,         -- 타입 추정
    `is_active` TINYINT NOT NULL DEFAULT 1,              -- 타입 추정
    `login_fail_count` INT NOT NULL DEFAULT 0,
    `locked_until` DATETIME NULL,
    UNIQUE KEY `unique_student_hash_per_class` (`class_id`, `student_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 키오스크(입력기) 계정
CREATE TABLE IF NOT EXISTS `kiosk_accounts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `class_id` INT NOT NULL,
    `kiosk_id` VARCHAR(100) NOT NULL,                    -- 타입 추정
    `created_at` DATETIME NULL,                          -- 타입 추정
    INDEX `idx_kiosk_class` (`class_id`),                -- 추정
    INDEX `idx_kiosk_id` (`kiosk_id`)                    -- 추정 (전역 중복 검사용)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 평가지 템플릿
CREATE TABLE IF NOT EXISTS `templates` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `title` VARCHAR(255) NULL,                           -- 타입 추정
    `image_path` VARCHAR(255) NULL,                      -- 타입 추정
    `pages_data` TEXT NULL,
    `roi_data` TEXT NULL,                                -- 타입 추정 (JSON)
    `privacy_mask_data` TEXT NULL,
    `created_at` DATETIME NULL,                          -- 타입 추정
    INDEX `idx_templates_user` (`user_id`)               -- 추정
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 템플릿을 학급에 배정한 평가
CREATE TABLE IF NOT EXISTS `assignments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `template_id` INT NOT NULL,
    `class_id` INT NULL,                                 -- LEFT JOIN 사용, NULL 허용 추정
    `exam_name` VARCHAR(255) NULL,                       -- 타입 추정
    `assignment_code` VARCHAR(100) NULL,                 -- 타입 추정
    `status` VARCHAR(20) NOT NULL DEFAULT 'in_progress', -- in_progress / completed, 타입 추정
    `sheet_gid` VARCHAR(100) NULL,                       -- 타입 추정
    `show_answer` TINYINT NOT NULL DEFAULT 0,            -- 타입 추정
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, -- ORDER BY a.created_at 사용, 2026-12-29 스테이징에서 누락 확인
    INDEX `idx_assignments_template` (`template_id`),    -- 추정
    INDEX `idx_assignments_class` (`class_id`)           -- 추정
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 학생 제출·채점 결과
CREATE TABLE IF NOT EXISTS `exam_results` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `assignment_id` INT NOT NULL,
    `student_id` INT NOT NULL,
    `total_score` DECIMAL(10,2) NOT NULL DEFAULT 0,      -- 타입 추정
    `is_reviewed` TINYINT NOT NULL DEFAULT 0,            -- 타입 추정
    `raw_results` TEXT NULL,                             -- JSON, 타입 추정 (크면 MEDIUMTEXT일 수 있음)
    `submitted_at` DATETIME NULL,                        -- 타입 추정
    INDEX `idx_results_assignment` (`assignment_id`),    -- 추정
    INDEX `idx_results_student` (`student_id`)           -- 추정
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 비공개 베타 신청 (마이그레이션 CREATE 문 그대로)
CREATE TABLE IF NOT EXISTS `beta_applications` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(80) NOT NULL,
    `email` VARCHAR(150) NOT NULL,
    `school_level` VARCHAR(30) NOT NULL,
    `subject` VARCHAR(60) NOT NULL,
    `contact` VARCHAR(100) NULL,
    `message` TEXT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `reviewed_by` INT NULL,
    `reviewed_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_beta_email` (`email`),
    INDEX `idx_beta_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
