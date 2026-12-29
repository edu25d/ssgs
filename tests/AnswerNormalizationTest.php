<?php

use PHPUnit\Framework\TestCase;

/**
 * 채점 정규화 테스트.
 * 케이스는 2026-12-29 안티그래비티 교차 검토(작업 003) PHP 8.3 실측 표 기준.
 */
final class AnswerNormalizationTest extends TestCase
{
    /** splitAnswerTokens 후 canonicalizeAnswerToken까지 적용한 결과 */
    private function normalize(string $input): array
    {
        return array_map('canonicalizeAnswerToken', splitAnswerTokens($input));
    }

    /** @dataProvider cases */
    public function testNormalization(string $input, array $expected): void
    {
        self::assertSame($expected, $this->normalize($input), "입력: {$input}");
    }

    public static function cases(): array
    {
        return [
            '소수점 보존'        => ['3.14', ['3.14']],
            '천 단위 쉼표'       => ['1,000', ['1000']],
            '천 단위 반복'       => ['12,345,678', ['12345678']],
            '공백 있는 복수 답안' => ['3, 4', ['3', '4']],
            '공백 없는 복수 답안' => ['3,4', ['3', '4']],
            '복수+소수 혼합'     => ['1, 3.14', ['1', '3.14']],
            '분수 슬래시 분리'   => ['1/2', ['1', '2']],
            '맨 앞 소수점'       => ['.5', ['0.5']],
            '앞자리 0 제거'      => ['03', ['3']],
            '소수 끝 0 제거'     => ['3.140', ['3.14']],
            '영문 대소문자'      => ['True', ['true']],
            '영문 약자'          => ['AB', ['ab']],
            '쉼표+3자리 모호성'  => ['3,140', ['3140']],
            '빈 문자열'          => ['', []],
            '한글 답안'          => ['광합성', ['광합성']],
            '음수 소수'          => ['-3.5', ['-3.5']],
            'OX 0'               => ['0', ['○']],
            'OX 00 통일'         => ['00', ['○']],
            'OX 0.0 통일'        => ['0.0', ['○']],
        ];
    }

    public function testStudentAndModelUseSameRules(): void
    {
        // 학생 답안과 정답에 같은 규칙이 적용되어 표기 차이만으로는 오답이 되지 않는다.
        self::assertSame($this->normalize('3.14'), $this->normalize('3.140'));
        self::assertSame($this->normalize('1,000'), $this->normalize('1000'));
        self::assertSame($this->normalize('3, 4'), $this->normalize('3,4'));
    }
}
