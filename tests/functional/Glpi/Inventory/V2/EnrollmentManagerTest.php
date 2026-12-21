<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

namespace tests\units\Glpi\Inventory\V2;

use Agent;
use AgentType;
use Computer;
use Glpi\Event;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentException;
use Glpi\Inventory\V2\EnrollmentManager;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Tests\DbTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

final class EnrollmentManagerTest extends DbTestCase
{
    /**
     * @param array<string, mixed> $input
     *
     * @return array{EnrollmentToken, string}
     */
    private function createToken(array $input = []): array
    {
        $this->login();
        $token = $this->createItem(EnrollmentToken::class, $input + [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(EnrollmentToken::class, $token);
        $this->logOut();

        return [$token, $token->getPlainToken()];
    }

    /**
     * @return array<string, mixed>
     */
    private function getLastEvent(): array
    {
        global $DB;

        $event = $DB->request([
            'FROM'  => Event::getTable(),
            'WHERE' => ['type' => EnrollmentToken::class],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();
        $this->assertIsArray($event);

        return $event;
    }

    private function getUseCount(EnrollmentToken $token): int
    {
        $this->assertTrue($token->getFromDB($token->getID()));
        return $token->fields['use_count'];
    }

    public function testEnroll(): void
    {
        [$token, $plain] = $this->createToken();
        $deviceid = $this->getUniqueString();

        // No session: the endpoint is not authenticated
        $this->assertNull(\Session::getLoginUserID() ?: null);

        $inventory_token = (new EnrollmentManager())->enroll($plain, $deviceid, '192.0.2.10');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $inventory_token);

        $enrolled = new EnrolledAgent();
        $this->assertTrue($enrolled->getFromDBByCrit(['deviceid' => $deviceid]));
        $this->assertSame(hash('sha256', $inventory_token), $enrolled->fields['token_hash']);
        $this->assertSame(EnrollmentManager::hashInventoryToken($inventory_token), $enrolled->fields['token_hash']);
        $this->assertSame($token->getID(), $enrolled->fields[EnrollmentToken::getForeignKeyField()]);
        // Agent is not known yet, it will be linked on its first inventory
        $this->assertSame(0, $enrolled->fields['agents_id']);

        $this->assertSame(1, $this->getUseCount($token));

        $event = $this->getLastEvent();
        $this->assertSame($token->getID(), $event['items_id']);
        $this->assertSame(4, $event['level']);
        $this->assertSame(sprintf('Device "%s" enrolled from 192.0.2.10', $deviceid), $event['message']);
        // The inventory token is never logged
        $this->assertStringNotContainsString($inventory_token, $event['message']);
    }

    public function testEnrollLinksKnownAgent(): void
    {
        $this->login();
        $computer = $this->createItem(Computer::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $agent = $this->createItem(Agent::class, [
            'deviceid'      => $this->getUniqueString(),
            'agenttypes_id' => getItemByTypeName(AgentType::class, 'Core', true),
            'itemtype'      => Computer::class,
            'items_id'      => $computer->getID(),
            'entities_id'   => $this->getTestRootEntity(only_id: true),
        ]);
        [, $plain] = $this->createToken();

        (new EnrollmentManager())->enroll($plain, $agent->fields['deviceid'], null);

        $enrolled = new EnrolledAgent();
        $this->assertTrue($enrolled->getFromDBByCrit(['deviceid' => $agent->fields['deviceid']]));
        $this->assertSame($agent->getID(), $enrolled->fields['agents_id']);
    }

    public function testReEnrollmentReplacesPreviousToken(): void
    {
        [$token, $plain] = $this->createToken();
        $deviceid = $this->getUniqueString();
        $manager = new EnrollmentManager();

        $first  = $manager->enroll($plain, $deviceid, null);
        $second = $manager->enroll($plain, $deviceid, null);
        $this->assertNotSame($first, $second);

        $this->assertSame(1, countElementsInTable(EnrolledAgent::getTable(), ['deviceid' => $deviceid]));
        $this->assertSame(0, countElementsInTable(EnrolledAgent::getTable(), ['token_hash' => hash('sha256', $first)]));
        $this->assertSame(1, countElementsInTable(EnrolledAgent::getTable(), ['token_hash' => hash('sha256', $second)]));
        $this->assertSame(2, $this->getUseCount($token));
    }

    public function testMaxUses(): void
    {
        [$token, $plain] = $this->createToken(['max_uses' => 2]);
        $manager = new EnrollmentManager();

        $manager->enroll($plain, $this->getUniqueString(), null);
        $manager->enroll($plain, $this->getUniqueString(), null);
        $this->assertSame(2, $this->getUseCount($token));

        $this->expectException(EnrollmentException::class);
        $this->expectExceptionMessage('the enrollment token reached its maximum number of uses.');
        $manager->enroll($plain, $this->getUniqueString(), null);
    }

    /**
     * Two concurrent enrollments may both pass the initial checks: the DB update must refuse the extra one.
     */
    public function testUseIsConsumedAtomically(): void
    {
        global $DB;

        [$token] = $this->createToken(['max_uses' => 1]);
        $stale_token = EnrollmentToken::getById($token->getID());
        $this->assertInstanceOf(EnrollmentToken::class, $stale_token);

        // Another enrollment consumed the last use in the meantime
        $DB->update(EnrollmentToken::getTable(), ['use_count' => 1], ['id' => $token->getID()]);

        $deviceid = $this->getUniqueString();
        try {
            (new ReflectionMethod(EnrollmentManager::class, 'createEnrolledAgent'))
                ->invoke(new EnrollmentManager(), $stale_token, $deviceid);
            $this->fail('Enrollment should have been refused.');
        } catch (EnrollmentException $e) {
            $this->assertSame('the enrollment token cannot be used anymore.', $e->getMessage());
        }

        $this->assertSame(1, $this->getUseCount($token));
        $this->assertSame(0, countElementsInTable(EnrolledAgent::getTable(), ['deviceid' => $deviceid]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, ?string, string}>
     */
    public static function refusedEnrollmentProvider(): iterable
    {
        yield 'no token' => [[], '', '192.0.2.10', 'no enrollment token provided.'];
        yield 'unknown token' => [[], str_repeat('a', 64), '192.0.2.10', 'unknown enrollment token.'];
        yield 'revoked' => [['status' => EnrollmentToken::STATUS_REVOKED], null, '192.0.2.10', 'the enrollment token is revoked.'];
        yield 'expired' => [['date_expiration' => '2020-01-01 00:00:00'], null, '192.0.2.10', 'the enrollment token is expired.'];
        yield 'IPv4 out of range' => [['ip_range' => '192.0.2.0/24'], null, '198.51.100.10', 'the client address is not in the allowed IP range 192.0.2.0/24.'];
        yield 'IPv4 client, IPv6 range' => [['ip_range' => '2001:db8::/32'], null, '192.0.2.10', 'the client address is not in the allowed IP range 2001:db8::/32.'];
        yield 'IPv6 out of range' => [['ip_range' => '2001:db8::/32'], null, '2001:db9::1', 'the client address is not in the allowed IP range 2001:db8::/32.'];
        yield 'unknown address' => [['ip_range' => '192.0.2.0/24'], null, null, 'the client address is not in the allowed IP range 192.0.2.0/24.'];
    }

    /**
     * @param array<string, mixed> $token_input
     */
    #[DataProvider('refusedEnrollmentProvider')]
    public function testRefusedEnrollment(array $token_input, ?string $sent_token, ?string $client_ip, string $reason): void
    {
        [$token, $plain] = $this->createToken($token_input);
        $deviceid = $this->getUniqueString();

        try {
            (new EnrollmentManager())->enroll($sent_token ?? $plain, $deviceid, $client_ip);
            $this->fail('Enrollment should have been refused.');
        } catch (EnrollmentException $e) {
            $this->assertSame($reason, $e->getMessage());
        }

        // Nothing created nor consumed
        $this->assertSame(0, countElementsInTable(EnrolledAgent::getTable(), ['deviceid' => $deviceid]));
        $this->assertSame(0, $this->getUseCount($token));

        // Reason is logged
        $event = $this->getLastEvent();
        $this->assertSame($sent_token === null ? $token->getID() : 0, $event['items_id']);
        $this->assertSame(3, $event['level']);
        $this->assertSame(
            sprintf('Enrollment of device "%s" from %s refused: %s', $deviceid, $client_ip ?? 'unknown address', $reason),
            $event['message']
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedAddressProvider(): iterable
    {
        yield 'IPv4' => ['192.0.2.0/24', '192.0.2.254'];
        yield 'single IPv4' => ['192.0.2.10/32', '192.0.2.10'];
        yield 'IPv6' => ['2001:db8::/32', '2001:db8:1::42'];
    }

    #[DataProvider('allowedAddressProvider')]
    public function testAllowedAddress(string $ip_range, string $client_ip): void
    {
        [, $plain] = $this->createToken(['ip_range' => $ip_range]);

        $this->assertNotEmpty((new EnrollmentManager())->enroll($plain, $this->getUniqueString(), $client_ip));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidDeviceIdProvider(): iterable
    {
        yield [''];
        yield [' padded '];
        yield [str_repeat('a', 256)];
    }

    #[DataProvider('invalidDeviceIdProvider')]
    public function testInvalidDeviceId(string $deviceid): void
    {
        [, $plain] = $this->createToken();

        $this->assertFalse(EnrollmentManager::isValidDeviceId($deviceid));
        $this->expectException(InvalidArgumentException::class);
        (new EnrollmentManager())->enroll($plain, $deviceid, null);
    }
}
