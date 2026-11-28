<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use DateTimeImmutable;
use EasySwoole\FastDb\AbstractInterface\AbstractEntity;
use EasySwoole\FastDb\Attributes\Property;
use EasySwoole\FastDb\Convert\ConvertDate;
use EasySwoole\FastDb\Convert\ConvertTimestamp;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConvertDateAndTimestampTest extends TestCase
{
    public function testConvertDateParsesFormatsAndNormalizesTimeToMidnight(): void
    {
        $fromDate = ConvertDate::toObject('2026-11-28');
        $this->assertSame('2026-11-28', $fromDate->toValue());
        $this->assertSame('00:00:00.000000', $fromDate->format('H:i:s.u'));

        $fromDateTime = ConvertDate::toObject('2026-11-28 15:45:30');
        $this->assertSame('2026-11-28', $fromDateTime->toValue());
        $this->assertSame('00:00:00', $fromDateTime->format('H:i:s'));

        $fromImmutable = ConvertDate::toObject(new DateTimeImmutable('2026-11-28 23:59:59'));
        $this->assertSame('2026-11-28', $fromImmutable->toValue());

        $fromNull = ConvertDate::toObject(null);
        $this->assertSame('00:00:00', $fromNull->format('H:i:s'));
    }

    public function testConvertDateRejectsInvalidMysqlDates(): void
    {
        foreach (['0000-00-00', '2026-02-30', '2026-13-01', '', false] as $invalid) {
            try {
                ConvertDate::toObject($invalid);
                $this->fail('Expected invalid date to throw');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testConvertTimestampParsesIntNumericStringDateAndImmutable(): void
    {
        $ts = 1732800000;
        $fromInt = ConvertTimestamp::toObject($ts);
        $this->assertSame($ts, $fromInt->toValue());

        $fromNumericString = ConvertTimestamp::toObject((string)$ts);
        $this->assertSame($ts, $fromNumericString->toValue());

        $fromZero = ConvertTimestamp::toObject('0');
        $this->assertSame(0, $fromZero->toValue());

        $fromNegative = ConvertTimestamp::toObject('-86400');
        $this->assertSame(-86400, $fromNegative->toValue());

        $fromDateString = ConvertTimestamp::toObject('2026-11-28 12:00:00');
        $this->assertSame((new DateTimeImmutable('2026-11-28 12:00:00'))->getTimestamp(), $fromDateString->toValue());

        $fromNull = ConvertTimestamp::toObject(null);
        $this->assertIsInt($fromNull->toValue());
    }

    public function testEntityDirtyTrackingWithConvertDateAndConvertTimestamp(): void
    {
        $entity = new DateAndTimestampEntity([
            'birthday' => '2000-05-20',
            'loginAt' => 1732800000,
        ]);

        $this->assertSame('2000-05-20', $entity->toArray()['birthday']);
        $this->assertSame(1732800000, $entity->toArray()['loginAt']);
        $this->assertFalse($entity->hasChange());

        $entity->birthday->modify('+1 day');
        $entity->loginAt->modify('+60 seconds');

        $this->assertTrue($entity->hasChange('birthday'));
        $this->assertTrue($entity->hasChange('loginAt'));
        $this->assertSame('2000-05-21', $entity->birthday->toValue());
        $this->assertSame(1732800060, $entity->loginAt->toValue());
    }

    public function testOnInitializeCanSafelyReadNullableConvertedPropertyWhenDataIsProvided(): void
    {
        $entity = new OnInitReadsNullableListEntity(['tags' => [1, 2], 'requiredTags' => [3, 4]]);
        $this->assertNull($entity->tagsSeenInInit);
        $this->assertSame(0, $entity->requiredTagsLenInInit);
        $this->assertSame([1, 2], $entity->tags->toArray());
        $this->assertSame([3, 4], $entity->requiredTags->toArray());
    }
}

#[\EasySwoole\FastDb\Attributes\Hook\OnInitialize('onInit')]
class OnInitReadsNullableListEntity extends AbstractEntity
{
    #[Property(convertObject: \EasySwoole\FastDb\Convert\ConvertList::class)]
    public ?\EasySwoole\FastDb\Convert\ConvertList $tags;

    #[Property(convertObject: \EasySwoole\FastDb\Convert\ConvertList::class)]
    public \EasySwoole\FastDb\Convert\ConvertList $requiredTags;

    public mixed $tagsSeenInInit = 'not-called';
    public int $requiredTagsLenInInit = -1;

    protected function onInit(): void
    {
        $this->tagsSeenInInit = $this->tags;
        $this->requiredTagsLenInInit = $this->requiredTags->length();
    }

    public function tableName(): string { return 'on_init_reads_nullable_list'; }
}

class DateAndTimestampEntity extends AbstractEntity
{
    #[Property(convertObject: ConvertDate::class)]
    public ?ConvertDate $birthday;

    #[Property(convertObject: ConvertTimestamp::class)]
    public ?ConvertTimestamp $loginAt;

    public function tableName(): string { return 'date_and_timestamp_entity'; }
}
