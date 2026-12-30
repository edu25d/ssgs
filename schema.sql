-- 쌤글라스(ssgs) DB 스키마
--
-- 기준: jinsu2 실서버 DB 구조 덤프 (2026-12-30 실DB 대조 반영)
-- 목적: 테스트 서버 또는 신규 환경 구축 시 빈 DB를 세우는 기준.
-- 위치: 웹 루트(app/) 밖에 둔다.

SET NAMES utf8mb4;

-- 교사 계정 (구글 로그인 중심, password_hash는 키오스크/레거시)
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(50) NOT NULL COMMENT '이메일 아이디 기반 키오스크 접두사',
    `name` VARCHAR(50) NOT NULL COMMENT '교사 성명 (구글 프로필 연동)',
    `email` VARCHAR(100) NOT NULL COMMENT '교육청 공식 구글 이메일 (SSOT 고유키)',
    `google_id` VARCHAR(100) DEFAULT NULL COMMENT '구글 고유 sub 식별자',
    `kiosk_rank` INT NOT NULL DEFAULT '0' COMMENT '아이디 중복 시 키오스크 접미사 교차 생성 순번',
    `role` VARCHAR(20) NOT NULL DEFAULT 'beta',
    `password_hash` VARCHAR(255) DEFAULT NULL,
    `google_access_token` TEXT,
    `google_refresh_token` TEXT,
    `google_root_folder_id` VARCHAR(255) DEFAULT NULL,
    `google_folder_name` VARCHAR(255) DEFAULT '쌤글라스',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_user_email` (`email`),
    KEY `idx_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 학급
CREATE TABLE IF NOT EXISTS `classes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `class_name` VARCHAR(100) NOT NULL,
    `class_salt` VARCHAR(32) NOT NULL DEFAULT '',
    `kiosk_code` VARCHAR(50) DEFAULT NULL,
    `class_password` VARCHAR(255) DEFAULT NULL COMMENT '학급 키오스크 접속 전용 비밀번호 (해시)',
    `drive_folder_id` VARCHAR(255) DEFAULT NULL,
    `sheet_id` VARCHAR(255) DEFAULT NULL,
    `is_active` TINYINT(1) DEFAULT '1',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `user_id` (`user_id`),
    CONSTRAINT `classes_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 학생 (제로-지식: 실명 대신 student_hash 중심)
CREATE TABLE IF NOT EXISTS `students` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `class_id` INT NOT NULL,
    `student_hash` VARCHAR(64) NOT NULL COMMENT '학생 실명 기반 해시 — 로그인 매칭용',
    `pin` VARCHAR(10) NOT NULL,
    `is_initial_pin` TINYINT(1) NOT NULL DEFAULT '1',
    `is_active` TINYINT(1) DEFAULT '1',
    `login_fail_count` INT NOT NULL DEFAULT '0',
    `locked_until` DATETIME DEFAULT NULL,
    `order_index` INT NOT NULL DEFAULT '0',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `pin_fail_count` INT NOT NULL DEFAULT '0' COMMENT 'PIN 로그인 실패 누적 횟수',
    `pin_locked_until` DATETIME DEFAULT NULL COMMENT '잠금 해제 예정 시각',
    PRIMARY KEY (`id`),
    KEY `class_id` (`class_id`),
    CONSTRAINT `students_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 키오스크(입력기) 계정
CREATE TABLE IF NOT EXISTS `kiosk_accounts` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `class_id` INT NOT NULL,
    `kiosk_id` VARCHAR(50) NOT NULL COMMENT 'test-1, test-a, test--1 순차 교차 고유 식별자',
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `kiosk_id` (`kiosk_id`),
    KEY `class_id` (`class_id`),
    CONSTRAINT `kiosk_accounts_ibfk_1` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 평가지 템플릿
CREATE TABLE IF NOT EXISTS `templates` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `image_path` VARCHAR(255) NOT NULL,
    `pages_data` TEXT,
    `roi_data` TEXT,
    `privacy_mask_data` TEXT COMMENT 'Upstage 감지 인적사항 단색 마스킹 좌표',
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `user_id` (`user_id`),
    CONSTRAINT `templates_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 템플릿을 학급에 배정한 평가
CREATE TABLE IF NOT EXISTS `assignments` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `template_id` INT NOT NULL,
    `class_id` INT NOT NULL,
    `exam_name` VARCHAR(255) DEFAULT NULL,
    `assignment_code` VARCHAR(32) NOT NULL,
    `status` ENUM('waiting','in_progress','completed','deleted') DEFAULT 'waiting',
    `show_answer` TINYINT(1) NOT NULL DEFAULT '0',
    `sheet_gid` VARCHAR(64) DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `assignment_code` (`assignment_code`),
    KEY `template_id` (`template_id`),
    KEY `class_id` (`class_id`),
    CONSTRAINT `assignments_ibfk_1` FOREIGN KEY (`template_id`) REFERENCES `templates` (`id`) ON DELETE CASCADE,
    CONSTRAINT `assignments_ibfk_2` FOREIGN KEY (`class_id`) REFERENCES `classes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 학생 제출·채점 결과
CREATE TABLE IF NOT EXISTS `exam_results` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `assignment_id` INT NOT NULL,
    `student_id` INT DEFAULT NULL,
    `total_score` INT DEFAULT '0',
    `is_reviewed` TINYINT(1) DEFAULT '0',
    `raw_results` JSON DEFAULT NULL,
    `submitted_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `assignment_id` (`assignment_id`),
    KEY `fk_exam_results_student` (`student_id`),
    CONSTRAINT `exam_results_ibfk_1` FOREIGN KEY (`assignment_id`) REFERENCES `assignments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_exam_results_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 비공개 베타 신청
CREATE TABLE IF NOT EXISTS `beta_applications` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(80) NOT NULL,
    `email` VARCHAR(150) NOT NULL,
    `school_level` VARCHAR(30) NOT NULL,
    `subject` VARCHAR(60) NOT NULL,
    `contact` VARCHAR(100) DEFAULT NULL,
    `message` TEXT,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `reviewed_by` INT DEFAULT NULL,
    `reviewed_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_beta_email` (`email`),
    KEY `idx_beta_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
