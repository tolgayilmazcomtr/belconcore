<?php

namespace Tests\Unit;

use App\Services\Crm\Sheet\SheetNoteClassifier;
use Tests\TestCase;

class SheetNoteClassifierTest extends TestCase
{
    private function c(string $t): array
    {
        return (new SheetNoteClassifier())->classify($t);
    }

    public function test_outcome_column_values(): void
    {
        $this->assertSame('contacted', $this->c('görüşüldü- ')['top']);
        $this->assertSame('contacted', $this->c('Görüşüldü')['top']);
        $this->assertSame('unreachable', $this->c('cvp yok')['top']);
        $this->assertSame('busy', $this->c('meşgul')['outcome']);
        $this->assertSame('invalid', $this->c('yanlış nu')['top']);
        $this->assertSame('invalid', $this->c('eksik nu')['top']);
        $this->assertSame('lost', $this->c('kayıp ')['top']);
        $this->assertTrue($this->c('High Intent')['high_intent']);
        $this->assertSame([], $this->c('High Intent')['categories']);
    }

    public function test_precedence(): void
    {
        $this->assertSame('lost', $this->c('görüşüldü katalog iletildi bütçe uygun değil')['top']);
        $this->assertSame('proposal', $this->c('teklif iletildi takip')['top']);
        $this->assertSame('follow_up', $this->c('teklif iletilecek')['top']);
        $this->assertSame('appointment', $this->c('ctesi günü rand alacak 14.10')['top']);
    }

    public function test_typos_and_time_only_notes(): void
    {
        $this->assertSame('contacted', $this->c('görüşşüldü')['top']);
        $this->assertSame('unreachable', $this->c('ulaşıllamadı')['top']);
        $this->assertSame('follow_up', $this->c('14.00')['top']);
        $this->assertSame('follow_up', $this->c('15-16')['top']);
        $this->assertFalse($this->c('xyz abc')['known']);
    }

    public function test_lost_reason(): void
    {
        $cl = new SheetNoteClassifier();
        $this->assertSame('Bütçe uygun değil', $cl->lostReason('bütçe uymamış taksit hatırlatıldı'));
        $this->assertSame('Konum uygun değil', $cl->lostReason('merkez istiyorlar konum uzak'));
    }
}
