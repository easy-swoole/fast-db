<?php

declare(strict_types=1);

namespace EasySwoole\FastDb\Tests;

use EasySwoole\FastDb\Mysql\Connection;
use EasySwoole\FastDb\Tests\Model\User;

final class SerializationTest extends EntityTestCase
{
    public function testPaginatedListKeepsHiddenFieldsInJson(): void
    {
        $client = $this->getMockBuilder(Connection::class)->disableOriginalConstructor()
            ->onlyMethods(['query', 'getLastAffectRows', 'getLastInsertId'])->getMock();
        $client->method('getLastAffectRows')->willReturn(0);
        $client->method('getLastInsertId')->willReturn(0);
        $client->expects($this->exactly(2))->method('query')->willReturn(
            [['id' => 1, 'name' => 'secret', 'email' => 'public@example.com']],
            [['aggregate' => 1]]
        );
        $this->useEntityConnection($client);
        $user = new User();
        $user->queryLimit()->hideFields('name')->persistFieldLimit()
            ->where('status', 0)->page(1, true, 10)->orderBy('id', 'DESC');
        $result = $user->all();
        for ($i = 0; $i < 2; $i++) {
            $data = json_decode(json_encode([
                'list' => $result->list(),
                'total' => $result->totalCount(),
                'page' => 1,
                'pageSize' => 10,
            ], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('name', $data['list'][0]);
            $this->assertSame('public@example.com', $data['list'][0]['email']);
            $this->assertSame(1, $data['total']);
        }
    }

    public function testHiddenFieldsRemainHiddenAcrossJsonSerializations(): void
    {
        $user = new User(['id' => 1, 'name' => 'secret', 'email' => 'private@example.com']);
        $user->queryLimit()->hideFields(['name', 'email']);

        for ($i = 0; $i < 3; $i++) {
            $data = json_decode(json_encode($user, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(1, $data['id']);
            $this->assertArrayNotHasKey('name', $data);
            $this->assertArrayNotHasKey('email', $data);
        }
    }

    public function testFieldSelectionSurvivesMixedSerializationCalls(): void
    {
        $user = new User(['id' => 1, 'name' => 'secret', 'score' => 10]);
        $user->queryLimit()->fields(['id', 'name'])->hideFields('name')->persistFieldLimit();

        $this->assertSame(['id' => 1], $user->toArray());
        $this->assertSame(['id' => 1], json_decode(json_encode($user), true));
        $this->assertSame(['id' => 1], $user->toArray(true));
        $this->assertTrue($user->queryLimit()->isPersistFieldLimit());
    }

    public function testSerializationPreservesThePendingQueryAndOutputSelection(): void
    {
        $user = new User(['id' => 1, 'name' => 'secret']);
        $selection = $user->queryLimit()->where('status', 0)->orderBy('id', 'DESC')
            ->page(2, false, 5)->fields(['id', 'name'])->hideFields('name');
        $query = $selection->__getQueryBuilder();
        $this->assertSame(['id' => 1], $user->toArray());
        $this->assertSame(['id' => 1], json_decode(json_encode($user, JSON_THROW_ON_ERROR), true));
        $this->assertSame($selection, $user->queryLimit());
        $this->assertSame($query, $user->queryLimit()->__getQueryBuilder());

        $query->get($user->tableName());
        $this->assertStringContainsString('WHERE', $query->getLastPrepareQuery());
        $this->assertSame([0], $query->getLastBindParams());
        $this->assertStringContainsString('ORDER BY id DESC', $query->getLastPrepareQuery());
        $this->assertMatchesRegularExpression('/LIMIT\s+5\s*,\s*5/i', $query->getLastPrepareQuery());
        $this->assertArrayNotHasKey('name', $user->toArray());
    }

    public function testHiddenFieldsCanBeExplicitlyCleared(): void
    {
        $user = new User(['id' => 1, 'name' => 'secret']);
        $user->queryLimit()->hideFields('name');
        $this->assertArrayNotHasKey('name', $user->toArray());
        $user->queryLimit()->hideFields([]);
        $this->assertSame('secret', $user->toArray()['name']);
    }
}
