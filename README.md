# 쌤글라스 (ssgs)

AI 기반 시험지 채점 웹앱. 닷홈 PHP/MySQL에서 운영한다(`app/`이 웹 루트).
운영 의존성은 없고, Composer는 개발 도구(테스트·정적 분석) 전용이다.

## 개발 검증

PHP 8.1+와 Composer가 필요하다.

```bash
composer install   # 개발 도구 설치 (vendor/는 배포 대상 아님)
composer test      # PHPUnit 순수 함수 테스트
composer analyse   # PHPStan level 0
composer lint      # 전체 php -l 문법 검사
```

push/PR 시 GitHub Actions가 같은 검사를 PHP 8.3으로 실행한다.
DB 구조는 `schema.sql` 참조(코드에서 복원, 스테이징에서 검증됨).
