<?php

namespace Tests\Unit;

use App\Services\Crm\Outcome;
use PHPUnit\Framework\TestCase;

class OutcomeTest extends TestCase
{
    public function test_suggests_forward_moves(): void
    {
        $this->assertSame('unreachable', Outcome::suggestStatus('no_answer', 'new'));
        $this->assertSame('contacted', Outcome::suggestStatus('answered', 'new'));
        $this->assertSame('follow_up', Outcome::suggestStatus('answered', 'unreachable', true));
        $this->assertSame('appointment', Outcome::suggestStatus('appointment_set', 'follow_up'));
        $this->assertSame('proposal', Outcome::suggestStatus('offer_sent', 'appointment'));
    }

    public function test_never_moves_backward(): void
    {
        $this->assertNull(Outcome::suggestStatus('no_answer', 'follow_up'));
        $this->assertNull(Outcome::suggestStatus('answered', 'proposal'));
    }

    public function test_closing_outcomes(): void
    {
        $this->assertSame('invalid', Outcome::suggestStatus('wrong_number', 'follow_up'));
        $this->assertSame('lost', Outcome::suggestStatus('not_interested', 'proposal'));
    }

    public function test_closed_leads_are_not_touched(): void
    {
        $this->assertNull(Outcome::suggestStatus('answered', 'won'));
        $this->assertNull(Outcome::suggestStatus('no_answer', 'lost'));
    }
}
