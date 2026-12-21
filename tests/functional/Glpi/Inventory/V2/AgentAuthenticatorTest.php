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

use Glpi\Event;
use Glpi\Inventory\V2\AgentAuthenticationException;
use Glpi\Inventory\V2\AgentAuthenticator;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentManager;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AgentAuthenticatorTest extends DbTestCase
{
    /**
     * @return array{EnrolledAgent, string} The enrolled agent and its plain inventory token
     */
    private function enroll(string $deviceid): array
    {
        $this->login();
        $token = $this->createItem(EnrollmentToken::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(EnrollmentToken::class, $token);
        $this->logOut();

        $inventory_token = (new EnrollmentManager())->enroll($token->getPlainToken(), $deviceid, '192.0.2.10');

        $enrolled = new EnrolledAgent();
        $this->assertTrue($enrolled->getFromDBByCrit(['deviceid' => $deviceid]));

        return [$enrolled, $inventory_token];
    }

    private function getLastEventMessage(): string
    {
        global $DB;

        $event = $DB->request([
            'FROM'  => Event::getTable(),
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();

        return (string) $event['message'];
    }

    public function testAuthenticate(): void
    {
        [$enrolled, $inventory_token] = $this->enroll('device-1');
        $this->enroll('device-2');

        $authenticated = (new AgentAuthenticator())->authenticate($inventory_token, '192.0.2.10');

        $this->assertSame($enrolled->getID(), $authenticated->getID());
        $this->assertSame('device-1', $authenticated->fields['deviceid']);
    }

    public function testReEnrollmentInvalidatesPreviousToken(): void
    {
        [, $old_token] = $this->enroll('device-1');
        [$enrolled, $new_token] = $this->enroll('device-1');

        $authenticator = new AgentAuthenticator();
        $this->assertSame($enrolled->getID(), $authenticator->authenticate($new_token, null)->getID());

        $this->expectException(AgentAuthenticationException::class);
        $authenticator->authenticate($old_token, null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTokenProvider(): iterable
    {
        yield 'empty' => ['', 'no inventory token provided.'];
        yield 'unknown' => [str_repeat('a', 64), 'unknown inventory token.'];
    }

    #[DataProvider('invalidTokenProvider')]
    public function testInvalidToken(string $token, string $reason): void
    {
        $this->enroll('device-1');
        $events = countElementsInTable(Event::getTable());

        try {
            (new AgentAuthenticator())->authenticate($token, '192.0.2.10');
            $this->fail('Authentication should have been refused.');
        } catch (AgentAuthenticationException $e) {
            $this->assertSame($reason, $e->getMessage());
        }

        $this->assertSame($events + 1, countElementsInTable(Event::getTable()));
        $this->assertSame('Agent request from 192.0.2.10 refused: ' . $reason, $this->getLastEventMessage());
    }

    public function testDeletedEnrolledAgentCannotAuthenticate(): void
    {
        [$enrolled, $inventory_token] = $this->enroll('device-1');
        $this->assertTrue($enrolled->delete(['id' => $enrolled->getID()], true));

        $this->expectException(AgentAuthenticationException::class);
        (new AgentAuthenticator())->authenticate($inventory_token, null);
    }

    public function testCheckDevice(): void
    {
        [$enrolled] = $this->enroll('device-1');
        $authenticator = new AgentAuthenticator();

        $authenticator->checkDevice($enrolled, 'device-1', null);

        $events = countElementsInTable(Event::getTable());
        try {
            $authenticator->checkDevice($enrolled, 'device-2', null);
            $this->fail('Device check should have failed.');
        } catch (AgentAuthenticationException $e) {
            $this->assertSame(
                'the inventory token belongs to device "device-1", but data was sent for device "device-2".',
                $e->getMessage()
            );
        }

        $this->assertSame($events + 1, countElementsInTable(Event::getTable()));
        $this->assertSame(
            1,
            countElementsInTable(Event::getTable(), [
                'type'     => EnrolledAgent::class,
                'items_id' => $enrolled->getID(),
                'level'    => 3,
            ])
        );
        $this->assertSame(
            'Agent request from unknown address refused: the inventory token belongs to device "device-1", but data was sent for device "device-2".',
            $this->getLastEventMessage()
        );
    }
}
