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

namespace tests\units\Glpi\Controller\Inventory\V2;

use Agent;
use Closure;
use Computer;
use Config;
use Glpi\Controller\Inventory\V2\TaskController;
use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentManager;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Inventory\V2\Policy;
use Glpi\Inventory\V2\PolicyResult;
use Glpi\Kernel\Listener\ControllerListener\FirewallStrategyListener;
use Glpi\Tests\InventoryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function Safe\gzcompress;
use function Safe\gzdeflate;
use function Safe\gzencode;
use function Safe\json_decode;
use function Safe\json_encode;

final class TaskControllerTest extends InventoryTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Config::setConfigurationValues('inventory', ['enabled_inventory' => 1]);
    }

    /**
     * Enroll a device, and get its inventory token.
     */
    private function enroll(string $deviceid): string
    {
        $this->login();
        $token = $this->createItem(EnrollmentToken::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(EnrollmentToken::class, $token);
        $this->logOut();

        return (new EnrollmentManager())->enroll($token->getPlainToken(), $deviceid, '192.0.2.10');
    }

    private function getTasks(?string $authorization): Response
    {
        $server = ['REMOTE_ADDR' => '192.0.2.10'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        return (new TaskController())->getTasks(Request::create('/Inventory/V2/Tasks', 'GET', server: $server));
    }

    private function sendResult(?string $authorization, string $content, ?string $encoding = null): Response
    {
        $server = ['REMOTE_ADDR' => '192.0.2.10', 'CONTENT_TYPE' => 'application/json'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }
        if ($encoding !== null) {
            $server['HTTP_CONTENT_ENCODING'] = $encoding;
        }

        return (new TaskController())->taskResult(
            Request::create('/Inventory/V2/TaskResult', 'POST', server: $server, content: $content)
        );
    }

    /**
     * A minimal computer inventory, decoded from JSON.
     */
    private static function getInventory(string $deviceid, string $name): stdClass
    {
        $inventory = json_decode(json_encode([
            'action'   => 'inventory',
            'content'  => [
                'bios'          => ['ssn' => 'SN-' . $name],
                'hardware'      => ['chassis_type' => 'Desktop', 'name' => $name, 'uuid' => 'uuid-' . $name],
                'versionclient' => 'GLPI-Agent_v1.12',
            ],
            'deviceid' => $deviceid,
            'itemtype' => 'Computer',
        ]));
        assert($inventory instanceof stdClass);

        return $inventory;
    }

    private static function getResultBody(string $deviceid, string $name): string
    {
        return json_encode([
            'task'   => 'inventory',
            'result' => self::getInventory($deviceid, $name),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getJson(Response $response): array
    {
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $content = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($content);

        return $content;
    }

    private function assertError(Response $response, int $status, string $message): void
    {
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame(['error' => $message], $this->getJson($response));
    }

    private function assertUnauthorized(Response $response): void
    {
        $this->assertError($response, Response::HTTP_UNAUTHORIZED, 'Invalid inventory token.');
        $this->assertSame('Bearer error="invalid_token"', $response->headers->get('WWW-Authenticate'));
    }

    public function testGetTasks(): void
    {
        $token = $this->enroll('device-1');

        $response = $this->getTasks('Bearer ' . $token);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('{"tasks":[{"type":"inventory","config":{}}]}', $response->getContent());
    }

    public function testGetTasksWithPolicies(): void
    {
        $token = $this->enroll('device-1');
        $this->login();
        $policy = $this->createItem(Policy::class, [
            'name'  => 'Firewall <main>',
            'query' => "SELECT 1\nFROM firewall\nWHERE name = 'main' AND path = '/etc/é';",
        ]);
        $this->logOut();

        $response = $this->getTasks('Bearer ' . $token);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(
            [
                'tasks' => [
                    ['type' => 'inventory', 'config' => []],
                    [
                        'type'   => 'query',
                        'config' => [
                            'id'    => $policy->getID(),
                            'name'  => 'Firewall <main>',
                            'query' => "SELECT 1\nFROM firewall\nWHERE name = 'main' AND path = '/etc/é';",
                        ],
                    ],
                ],
            ],
            $this->getJson($response)
        );
        // The inventory configuration is still an object
        $this->assertStringStartsWith('{"tasks":[{"type":"inventory","config":{}},', (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidAuthorizationProvider(): iterable
    {
        yield 'no header' => [null];
        yield 'basic scheme' => ['Basic Zm9vOmJhcg=='];
        yield 'no token' => ['Bearer '];
        yield 'unknown token' => ['Bearer ' . str_repeat('a', 64)];
    }

    #[DataProvider('invalidAuthorizationProvider')]
    public function testGetTasksInvalidAuthorization(?string $authorization): void
    {
        $this->enroll('device-1');

        $this->assertUnauthorized($this->getTasks($authorization));
    }

    #[DataProvider('invalidAuthorizationProvider')]
    public function testTaskResultInvalidAuthorization(?string $authorization): void
    {
        $this->enroll('device-1');

        $response = $this->sendResult($authorization, self::getResultBody('device-1', 'pc-1'));

        $this->assertUnauthorized($response);
        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
    }

    public function testEnrollmentTokenIsNotAnInventoryToken(): void
    {
        $this->login();
        $token = $this->createItem(EnrollmentToken::class, [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(EnrollmentToken::class, $token);
        $this->logOut();

        $this->assertUnauthorized($this->getTasks('Bearer ' . $token->getPlainToken()));
    }

    public function testTaskResult(): void
    {
        $token = $this->enroll('device-1');

        $response = $this->sendResult('Bearer ' . $token, self::getResultBody('device-1', 'pc-1'));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['status' => 'ok'], $this->getJson($response));

        $computer = new Computer();
        $this->assertTrue($computer->getFromDBByCrit(['name' => 'pc-1']));
        $agent = new Agent();
        $this->assertTrue($agent->getFromDBByCrit(['deviceid' => 'device-1']));
        $this->assertSame($computer->getID(), $agent->fields['items_id']);
        $enrolled = new EnrolledAgent();
        $this->assertTrue($enrolled->getFromDBByCrit(['deviceid' => 'device-1']));
        $this->assertSame($agent->getID(), $enrolled->fields['agents_id']);
    }

    public function testQueryResult(): void
    {
        $token = $this->enroll('device-1');
        $this->login();
        $policy = $this->createItem(Policy::class, ['name' => 'Encryption', 'query' => 'SELECT 1;']);
        $this->logOut();
        $body = json_encode(['task' => 'query', 'result' => ['id' => $policy->getID(), 'rows' => [['encrypted' => 1]]]]);

        // An inventory must have been sent first
        $this->assertError(
            $this->sendResult('Bearer ' . $token, $body),
            Response::HTTP_BAD_REQUEST,
            'No asset is linked to this agent yet: an inventory must be sent first.'
        );

        $this->assertSame(Response::HTTP_OK, $this->sendResult('Bearer ' . $token, self::getResultBody('device-1', 'pc-1'))->getStatusCode());
        $response = $this->sendResult('Bearer ' . $token, gzencode($body), 'gzip');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame(['status' => 'ok'], $this->getJson($response));
        $computer = new Computer();
        $this->assertTrue($computer->getFromDBByCrit(['name' => 'pc-1']));
        $result = new PolicyResult();
        $this->assertTrue($result->getFromDBByCrit([
            Policy::getForeignKeyField() => $policy->getID(),
            'itemtype'                   => Computer::class,
            'items_id'                   => $computer->getID(),
        ]));
        $this->assertSame('[{"encrypted":1}]', $result->fields['result']);
    }

    public function testTaskResultOfAnotherDevice(): void
    {
        $token = $this->enroll('device-1');
        $this->enroll('device-2');

        $response = $this->sendResult('Bearer ' . $token, self::getResultBody('device-2', 'pc-2'));

        $this->assertUnauthorized($response);
        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-2']));
    }

    /**
     * @return iterable<string, array{string, Closure(string): string}>
     */
    public static function encodingProvider(): iterable
    {
        yield 'gzip' => ['gzip', static fn(string $data): string => gzencode($data)];
        yield 'x-gzip' => ['x-gzip', static fn(string $data): string => gzencode($data)];
        yield 'deflate (zlib)' => ['deflate', static fn(string $data): string => gzcompress($data)];
        yield 'deflate (raw)' => ['deflate', static fn(string $data): string => gzdeflate($data)];
        yield 'identity' => ['identity', static fn(string $data): string => $data];
        yield 'case and spaces' => [' GZip ', static fn(string $data): string => gzencode($data)];
        yield 'several encodings' => ['deflate, gzip', static fn(string $data): string => gzencode(gzcompress($data))];
    }

    /**
     * @param Closure(string): string $encode
     */
    #[DataProvider('encodingProvider')]
    public function testCompressedTaskResult(string $encoding, Closure $encode): void
    {
        $token = $this->enroll('device-1');

        $response = $this->sendResult('Bearer ' . $token, $encode(self::getResultBody('device-1', 'pc-1')), $encoding);

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(1, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
    }

    public function testUnsupportedEncoding(): void
    {
        $token = $this->enroll('device-1');

        $response = $this->sendResult('Bearer ' . $token, self::getResultBody('device-1', 'pc-1'), 'compress');
        $this->assertError($response, Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'Content encoding "compress" is not supported.');

        if (!function_exists('brotli_uncompress')) {
            $response = $this->sendResult('Bearer ' . $token, self::getResultBody('device-1', 'pc-1'), 'br');
            $this->assertError($response, Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'Content encoding "br" is not supported.');
        }
    }

    public function testCorruptedContent(): void
    {
        $token = $this->enroll('device-1');

        $response = $this->sendResult('Bearer ' . $token, self::getResultBody('device-1', 'pc-1'), 'gzip');

        $this->assertError($response, Response::HTTP_BAD_REQUEST, 'The request body could not be decoded as "gzip".');
    }

    public function testContentIsNotDecodedBeforeAuthentication(): void
    {
        $this->assertUnauthorized($this->sendResult(null, 'not compressed', 'gzip'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBodyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'not JSON' => ['task=inventory'];
        yield 'JSON array' => ['[]'];
        yield 'no task' => ['{"result": {}}'];
        yield 'non string task' => ['{"task": 1, "result": {}}'];
        yield 'no result' => ['{"task": "inventory"}'];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBody(string $content): void
    {
        $token = $this->enroll('device-1');

        $this->assertError(
            $this->sendResult('Bearer ' . $token, $content),
            Response::HTTP_BAD_REQUEST,
            'The request body must be a JSON object with a "task" string and a "result".'
        );
    }

    public function testUnknownTask(): void
    {
        $token = $this->enroll('device-1');

        $this->assertError(
            $this->sendResult('Bearer ' . $token, '{"task": "netdiscovery", "result": {}}'),
            Response::HTTP_BAD_REQUEST,
            'Task "netdiscovery" is not available.'
        );
    }

    public function testInvalidInventory(): void
    {
        $token = $this->enroll('device-1');
        $inventory = self::getInventory('device-1', 'pc-1');
        $inventory->unexpected = true;

        $response = $this->sendResult('Bearer ' . $token, json_encode(['task' => 'inventory', 'result' => $inventory]));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertStringContainsString('JSON does not validate', $this->getJson($response)['error']);
        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
    }

    public function testInventoryDisabled(): void
    {
        $token = $this->enroll('device-1');
        Config::setConfigurationValues('inventory', ['enabled_inventory' => 0]);

        $this->assertError($this->getTasks('Bearer ' . $token), Response::HTTP_FORBIDDEN, 'Inventory is disabled.');
        $this->assertError(
            $this->sendResult('Bearer ' . $token, self::getResultBody('device-1', 'pc-1')),
            Response::HTTP_FORBIDDEN,
            'Inventory is disabled.'
        );
        $this->assertSame(0, countElementsInTable(Computer::getTable(), ['name' => 'pc-1']));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function endpointProvider(): iterable
    {
        yield 'tasks' => ['/Inventory/V2/Tasks', 'GET', 'getTasks'];
        yield 'task result' => ['/Inventory/V2/TaskResult', 'POST', 'taskResult'];
    }

    #[DataProvider('endpointProvider')]
    public function testEndpointIsStateless(string $path, string $method, string $action): void
    {
        $this->assertTrue((new SessionManager())->isResourceStateless(Request::create($path, $method)));
    }

    /**
     * Stateless resources are not checked by the firewall, but the endpoints also declare
     * explicitly that they need no session: check it with a session manager that does not know them.
     */
    #[DataProvider('endpointProvider')]
    public function testFirewallRequiresNoSession(string $path, string $method, string $action): void
    {
        $this->logOut();

        $session_manager = $this->createStub(SessionManager::class);
        $session_manager->method('isResourceStateless')->willReturn(false);

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            (new TaskController())->$action(...),
            Request::create($path, $method),
            HttpKernelInterface::MAIN_REQUEST,
        );

        // Throws an access denied exception if a session is required
        (new FirewallStrategyListener(new Firewall(), $session_manager))->onKernelController($event);
        $this->assertFalse(\Session::getLoginUserID());
    }
}
