<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Tests\Unit\Service;

use OCA\CustomerCheck\Service\FollowupOutcomeLogic;
use PHPUnit\Framework\TestCase;

/**
 * FM-05 parser/convention + FM-06 aggregation pure rules.
 */
final class FollowupOutcomeLogicTest extends TestCase
{
	public function testParseFirstOutcomeLineWins(): void
	{
		// AC-5.4: first `outcome:` line wins, rest untouched.
		$details = "call notes\noutcome:no_reply\noutcome:price_objection later text";
		$this->assertSame('no_reply', FollowupOutcomeLogic::parse($details));
		$this->assertSame('no_reply', FollowupOutcomeLogic::parse('outcome:no_reply'));
		$this->assertNull(FollowupOutcomeLogic::parse('no outcome here'));
		$this->assertNull(FollowupOutcomeLogic::parse(null));
		$this->assertNull(FollowupOutcomeLogic::parse(''));
	}

	public function testPrependWritesFirstLineAndReplacesExistingFirstLine(): void
	{
		$this->assertSame('outcome:no_reply', FollowupOutcomeLogic::prepend('no_reply', null));
		$this->assertSame("outcome:no_reply\nleft a message", FollowupOutcomeLogic::prepend('no_reply', 'left a message'));
		$this->assertSame(
			"outcome:price_objection\nhuman text\noutcome:no_reply in body stays",
			FollowupOutcomeLogic::prepend('price_objection', "outcome:no_reply\nhuman text\noutcome:no_reply in body stays"),
		);
	}

	public function testClampDays(): void
	{
		// AC-6.4 / AC-6.2 window: default 28, clamp 7..90.
		$this->assertSame(28, FollowupOutcomeLogic::clampDays(0));
		$this->assertSame(28, FollowupOutcomeLogic::clampDays(28));
		$this->assertSame(7, FollowupOutcomeLogic::clampDays(1));
		$this->assertSame(90, FollowupOutcomeLogic::clampDays(999));
		$this->assertSame(90, FollowupOutcomeLogic::clampDays(90));
	}

	public function testAggregateCountsKnownUnknownAndStageless(): void
	{
		// AC-6.1 exact counts + _other/_none buckets.
		$agg = FollowupOutcomeLogic::aggregate([
			['details' => 'outcome:no_reply', 'stage' => 'quoted'],
			['details' => "outcome:no_reply\ncalled twice", 'stage' => 'quoted'],
			['details' => 'outcome:price_objection', 'stage' => null],
			['details' => 'outcome:something_new', 'stage' => 'lead'],
			['details' => 'free text without code', 'stage' => 'lead'],
		]);

		$this->assertSame(4, $agg['total']);
		$this->assertSame(['_other' => 1, 'no_reply' => 2, 'price_objection' => 1], $agg['byOutcome']);
		$this->assertSame(['_none' => 1, 'lead' => 1, 'quoted' => 2], $agg['byStage']);
	}

	public function testAggregatePayloadContainsNoAtSign(): void
	{
		// AC-6.3: serialized aggregate is counts-only — no '@' anywhere.
		$agg = FollowupOutcomeLogic::aggregate([
			['details' => 'outcome:no_reply', 'stage' => 'quoted'],
		]);
		$this->assertStringNotContainsString('@', (string)json_encode($agg));
	}

	public function testClosedSetValidation(): void
	{
		$this->assertTrue(FollowupOutcomeLogic::isValidCode('no_reply'));
		$this->assertTrue(FollowupOutcomeLogic::isValidCode('unsubscribed'));
		$this->assertFalse(FollowupOutcomeLogic::isValidCode('bogus'));
		$this->assertFalse(FollowupOutcomeLogic::isValidCode(''));
		$this->assertFalse(FollowupOutcomeLogic::isValidCode('_other'));
	}
}
