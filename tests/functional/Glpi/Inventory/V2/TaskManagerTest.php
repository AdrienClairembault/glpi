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
use Computer;
use Glpi\Inventory\V2\AgentAuthenticationException;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentManager;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Inventory\V2\Policy;
use Glpi\Inventory\V2\TaskManager;
use Glpi\Inventory\V2\TaskResultException;
use Glpi\Tests\InventoryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function Safe\json_decode;
use function Safe\json_encode;

final class TaskManagerTest extends InventoryTestCase
{
    private function enroll(string $deviceid): EnrolledAgent
    {
        $this->login();
        $token = $this->createItem(EnrollmentToken::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(EnrollmentToken::class, $token);
        $this->logOut();

        (new EnrollmentManager())->enroll($token->getPlainToken(), $deviceid, '192.0.2.10');

        $enrolled = new EnrolledAgent();
        $this->assertTrue($enrolled->getFromDBByCrit(['deviceid' => $deviceid]));

        return $enrolled;
    }

    /**
     * A minimal computer inventory, decoded from JSON.
     */
    public static function getInventory(string $deviceid, string $name): stdClass
    {
        $inventory = json_decode(json_encode([
            'action'   => 'inventory',
            'content'  => [
                'bios'          => ['ssn' => 'SN-' . $name],
                'hardware'      => [
                    'chassis_type' => 'Desktop',
                    'name'         => $name,
                    'uuid'         => 'uuid-' . $name,
                ],
                'versionclient' => 'GLPI-Agent_v1.12',
            ],
            'deviceid' => $deviceid,
            'itemtype' => 'Computer',
        ]));
        assert($inventory instanceof stdClass);

        return $inventory;
    }

    public function testGetTasks(): void
    {
        $enrolled = $this->enroll('device-1');
        $manager = new TaskManager();

        // No policy: inventory only
        $this->assertSame('[{"type":"inventory","config":{}}]', json_encode($manager->getTasks($enrolled)));

        // A query task for each policy, ordered by ID
        $this->login();
        $firewall = $this->createItem(Policy::class, ['name' => 'Firewall', 'query' => "SELECT 1\nFROM firewall;"]);
        $encryption = $this->createItem(Policy::class, ['name' => 'Encryption', 'query' => 'SELECT 1 FROM disk;']);
        $this->logOut();

        $this->assertSame(
            [
                ['type' => 'inventory', 'config' => []],
                ['type' => 'query', 'config' => ['id' => $firewall->getID(), 'name' => 'Firewall', 'query' => "SELECT 1\nFROM firewall;"]],
                ['type' => 'query', 'config' => ['id' => $encryption->getID(), 'name' => 'Encryption', 'query' => 'SELECT 1 FROM disk;']],
            ],
            json_decode(json_encode($manager->getTasks($enrolled)), true)
        );

        // Deleted policies are not run anymore
        $this->assertTrue($firewall->delete(['id' => $firewall->getID()], true));
        $tasks = $manager->getTasks($enrolled);
        $this->assertCount(2, $tasks);
        $this->assertSame(['id' => $encryption->getID(), 'name' => 'Encryption', 'query' => 'SELECT 1 FROM disk;'], $tasks[1]['config']);
    }

    public function testQueryResultIsNotAvailableYet(): void
    {
        $enrolled = $this->enroll('device-1');

        $this->expectException(TaskResultException::class);
        $this->expectExceptionMessage('Task "query" is not available.');
        (new TaskManager())->handleResult($enrolled, 'query', new stdClass(), null);
    }

    public function testInventory(): void
    {
        $enrolled = $this->enroll('device-1');
        $this->assertSame(0, $enrolled->fields['agents_id']);

        (new TaskManager())->handleResult($enrolled, 'inventory', self::getInventory('device-1', 'pc-1'), '192.0.2.10');

        $computer = new Computer();
        $this->assertTrue($computer->getFromDBByCrit(['name' => 'pc-1']));
        $this->assertSame('SN-pc-1', $computer->fields['serial']);

        $agent = new Agent();
        $this->assertTrue($agent->getFromDBByCrit(['deviceid' => 'device-1']));
        $this->assertSame(Computer::class, $agent->fields['itemtype']);
        $this->assertSame($computer->getID(), $agent->fields['items_id']);

        // The enrolled agent is linked to the agent created by its first inventory
        $this->assertTrue($enrolled->getFromDB($enrolled->getID()));
        $this->assertSame($agent->getID(), $enrolled->fields['agents_id']);

        // Next inventories update the same computer and agent
        (new TaskManager())->handleResult($enrolled, 'inventory', self::getInventory('device-1', 'pc-1'), '192.0.2.10');
        $this->assertSame(1, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
        $this->assertSame(1, countElementsInTable(Agent::getTable(), ['deviceid' => 'device-1']));
        $this->assertTrue($enrolled->getFromDB($enrolled->getID()));
        $this->assertSame($agent->getID(), $enrolled->fields['agents_id']);
    }

    public function testInventoryOfAnotherDeviceIsRefused(): void
    {
        $enrolled = $this->enroll('device-1');
        $this->enroll('device-2');

        try {
            (new TaskManager())->handleResult($enrolled, 'inventory', self::getInventory('device-2', 'pc-2'), null);
            $this->fail('The inventory should have been refused.');
        } catch (AgentAuthenticationException) {
            // expected
        }

        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-2']));
        $this->assertSame(0, countElementsInTable(Agent::getTable(), ['deviceid' => 'device-2']));
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function invalidResultProvider(): iterable
    {
        yield 'unknown task' => ['netdiscovery', self::getInventory('device-1', 'pc-1'), 'Task "netdiscovery" is not available.'];
        yield 'not an object' => ['inventory', [self::getInventory('device-1', 'pc-1')], 'The inventory result must be a JSON object.'];
        yield 'string' => ['inventory', 'pc-1', 'The inventory result must be a JSON object.'];

        $inventory = self::getInventory('device-1', 'pc-1');
        unset($inventory->deviceid);
        yield 'no device ID' => ['inventory', $inventory, 'The inventory result must contain a "deviceid" string.'];

        $inventory = self::getInventory('device-1', 'pc-1');
        $inventory->deviceid = 42;
        yield 'non string device ID' => ['inventory', $inventory, 'The inventory result must contain a "deviceid" string.'];

        $inventory = self::getInventory('device-1', 'pc-1');
        $inventory->action = 'netdiscovery';
        yield 'network discovery' => ['inventory', $inventory, 'The inventory result must be a local inventory.'];
    }

    #[DataProvider('invalidResultProvider')]
    public function testInvalidResult(string $task, mixed $result, string $message): void
    {
        $enrolled = $this->enroll('device-1');

        try {
            (new TaskManager())->handleResult($enrolled, $task, $result, null);
            $this->fail('The result should have been refused.');
        } catch (TaskResultException $e) {
            $this->assertTrue($e->isClientError());
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
    }

    public function testInvalidInventory(): void
    {
        $enrolled = $this->enroll('device-1');
        $inventory = self::getInventory('device-1', 'pc-1');
        $inventory->unexpected = true;

        try {
            (new TaskManager())->handleResult($enrolled, 'inventory', $inventory, null);
            $this->fail('The inventory should have been refused.');
        } catch (TaskResultException $e) {
            $this->assertTrue($e->isClientError());
            $this->assertStringContainsString('JSON does not validate', $e->getMessage());
        }

        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
        $this->assertTrue($enrolled->getFromDB($enrolled->getID()));
        $this->assertSame(0, $enrolled->fields['agents_id']);
    }
}
