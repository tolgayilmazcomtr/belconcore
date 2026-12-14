<?php

namespace Tests\Unit;

use App\Support\TextNormalizer;
use PHPUnit\Framework\TestCase;

class TextNormalizerTest extends TestCase
{
    public function test_punctuation_case_and_spaces_are_ignored(): void
    {
        $this->assertSame(
            TextNormalizer::forCompare('görüşüldü katalog iletildi'),
            TextNormalizer::forCompare('  Görüşüldü -  Katalog İletildi. ')
        );
    }

    public function test_turkish_characters_are_folded(): void
    {
        $this->assertSame('ilik iyi', TextNormalizer::forCompare('ILIK İYİ'));
        $this->assertSame('high intent', TextNormalizer::forCompare('High Intent'));
        $this->assertSame(TextNormalizer::forCompare('gorusuldu cvp yok'), TextNormalizer::forCompare('Görüşüldü, cvp yok'));
        $this->assertSame('cagri sogus', TextNormalizer::forCompare('ÇAĞRI ŞOĞUŞ'));
    }

    public function test_empty(): void
    {
        $this->assertSame('', TextNormalizer::forCompare(null));
        $this->assertSame('', TextNormalizer::forCompare(' - . '));
    }
}
