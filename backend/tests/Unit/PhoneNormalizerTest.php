<?php

namespace Tests\Unit;

use App\Services\Crm\PhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNormalizerTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'meta +90'            => ['p:+905301112255', '5301112255'],
            'meta başında 0'      => ['p:0 (530) 111 22 99', '5301112299'],
            'meta 10 hane'        => ['p:5301112288', '5301112288'],
            'yanlış + ile 10 hane'=> ['p:+5301112255', '5301112255'],
            '+0 ile'              => ['p:+05301112255', '5301112255'],
            'boşluklu'            => ['0530 111 22 55', '5301112255'],
            '0090'                => ['00905301112255', '5301112255'],
            'sabit hat'           => ['0266 123 45 67', '2661234567'],
            'almanya'             => ['p:+4915112345678', '+4915112345678'],
            'abd'                 => ['+1 202 555 0143', '+12025550143'],
            'boş'                 => ['', null],
            'null'                => [null, null],
            'çok kısa'            => ['p:123', null],
        ];
    }

    #[DataProvider('cases')]
    public function test_normalize(?string $in, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNormalizer::normalize($in));
    }

    public function test_is_turkish(): void
    {
        $this->assertTrue(PhoneNormalizer::isTurkish('5301112255'));
        $this->assertFalse(PhoneNormalizer::isTurkish('+4915112345678'));
        $this->assertFalse(PhoneNormalizer::isTurkish(null));
    }

    public function test_search_fragment(): void
    {
        $this->assertSame('5301112255', PhoneNormalizer::searchFragment('+90 530 111 22 55'));
        $this->assertSame('530111', PhoneNormalizer::searchFragment('0530111'));
        $this->assertNull(PhoneNormalizer::searchFragment('Ayşe'));
        $this->assertNull(PhoneNormalizer::searchFragment('12'));
    }
}
