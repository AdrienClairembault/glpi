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

use Config;
use Glpi\Controller\Inventory\V2\EnrollmentController;
use Glpi\Http\Firewall;
use Glpi\Http\SessionManager;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\EnrollmentToken;
use Glpi\Kernel\Listener\ControllerListener\FirewallStrategyListener;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

use function Safe\json_decode;
use function Safe\json_encode;

final class EnrollmentControllerTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Config::setConfigurationValues('inventory', ['enabled_inventory' => 1]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function createPlainToken(array $input = []): string
    {
        $this->login();
        $token = $this->createItem(EnrollmentToken::class, $input + [
            'name'        => $this->getUniqueString(),
            'entities_id' => $this->getTestRootEntity(only_id: true),
        ]);
        $this->assertInstanceOf(EnrollmentToken::class, $token);
        $this->logOut();

        return $token->getPlainToken();
    }

    private function request(?string $authorization, string $content, string $client_ip = '192.0.2.10'): Response
    {
        $server = ['REMOTE_ADDR' => $client_ip, 'CONTENT_TYPE' => 'application/json'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        return (new EnrollmentController())(
            Request::create('/Inventory/V2/Enroll', 'POST', server: $server, content: $content)
        );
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

    public function testEnroll(): void
    {
        $plain = $this->createPlainToken();
        $deviceid = $this->getUniqueString();

        $response = $this->request('Bearer ' . $plain, json_encode(['deviceid' => $deviceid]));

        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
        $content = $this->getJson($response);
        $this->assertSame(['token'], array_keys($content));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $content['token']);

        $enrolled = new EnrolledAgent();
        $this->assertTrue($enrolled->getFromDBByCrit(['deviceid' => $deviceid]));
        $this->assertSame(hash('sha256', $content['token']), $enrolled->fields['token_hash']);
    }

    public function testBearerSchemeIsCaseInsensitive(): void
    {
        $plain = $this->createPlainToken();

        $response = $this->request('bearer ' . $plain, json_encode(['deviceid' => $this->getUniqueString()]));
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function invalidAuthorizationProvider(): iterable
    {
        yield 'no header' => [null];
        yield 'empty header' => [''];
        yield 'basic scheme' => ['Basic Zm9vOmJhcg=='];
        yield 'no token' => ['Bearer '];
        yield 'unknown token' => ['Bearer ' . str_repeat('a', 64)];
    }

    #[DataProvider('invalidAuthorizationProvider')]
    public function testInvalidAuthorization(?string $authorization): void
    {
        $this->createPlainToken();
        $deviceid = $this->getUniqueString();

        $response = $this->request($authorization, json_encode(['deviceid' => $deviceid]));

        $this->assertUnauthorized($response);
        $this->assertSame(0, countElementsInTable(EnrolledAgent::getTable(), ['deviceid' => $deviceid]));
    }

    /**
     * Refusal reasons must not be disclosed: all refusals get the same response.
     *
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedTokenProvider(): iterable
    {
        yield 'revoked' => [['status' => EnrollmentToken::STATUS_REVOKED], '192.0.2.10'];
        yield 'expired' => [['date_expiration' => '2020-01-01 00:00:00'], '192.0.2.10'];
        yield 'IP out of range' => [['ip_range' => '198.51.100.0/24'], '192.0.2.10'];
    }

    /**
     * @param array<string, mixed> $token_input
     */
    #[DataProvider('refusedTokenProvider')]
    public function testRefusedToken(array $token_input, string $client_ip): void
    {
        $plain = $this->createPlainToken($token_input);

        $response = $this->request('Bearer ' . $plain, json_encode(['deviceid' => $this->getUniqueString()]), $client_ip);

        $this->assertUnauthorized($response);
    }

    public function testClientIpIsChecked(): void
    {
        $plain = $this->createPlainToken(['ip_range' => '198.51.100.0/24']);

        $response = $this->request('Bearer ' . $plain, json_encode(['deviceid' => $this->getUniqueString()]), '198.51.100.42');
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    private function assertUnauthorized(Response $response): void
    {
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $response->getStatusCode());
        $this->assertSame('Bearer error="invalid_token"', $response->headers->get('WWW-Authenticate'));
        $this->assertSame(['error' => 'Invalid enrollment token.'], $this->getJson($response));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBodyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'not JSON' => ['deviceid=foo'];
        yield 'JSON string' => ['"foo"'];
        yield 'missing deviceid' => ['{"name": "foo"}'];
        yield 'empty deviceid' => ['{"deviceid": ""}'];
        yield 'non string deviceid' => ['{"deviceid": 42}'];
        yield 'padded deviceid' => ['{"deviceid": " foo "}'];
        yield 'too long deviceid' => [json_encode(['deviceid' => str_repeat('a', 256)])];
    }

    #[DataProvider('invalidBodyProvider')]
    public function testInvalidBody(string $content): void
    {
        $plain = $this->createPlainToken();

        $response = $this->request('Bearer ' . $plain, $content);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        $this->assertSame(
            ['error' => 'The request body must be a JSON object with a valid "deviceid" string.'],
            $this->getJson($response)
        );
    }

    public function testExtraBodyFieldsAreIgnored(): void
    {
        $plain = $this->createPlainToken();

        $response = $this->request(
            'Bearer ' . $plain,
            json_encode(['deviceid' => $this->getUniqueString(), 'agent' => ['version' => '1.12']])
        );
        $this->assertSame(Response::HTTP_CREATED, $response->getStatusCode());
    }

    public function testInventoryDisabled(): void
    {
        $plain = $this->createPlainToken();
        Config::setConfigurationValues('inventory', ['enabled_inventory' => 0]);

        $response = $this->request('Bearer ' . $plain, json_encode(['deviceid' => $this->getUniqueString()]));

        $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        $this->assertSame(['error' => 'Inventory is disabled.'], $this->getJson($response));
    }

    public function testEndpointIsStateless(): void
    {
        $this->assertTrue(
            (new SessionManager())->isResourceStateless(Request::create('/Inventory/V2/Enroll', 'POST'))
        );
    }

    /**
     * Stateless resources are not checked by the firewall, but the endpoint also declares
     * explicitly that it needs no session: check it with a session manager that does not know it.
     */
    public function testFirewallRequiresNoSession(): void
    {
        $this->logOut();

        $session_manager = $this->createStub(SessionManager::class);
        $session_manager->method('isResourceStateless')->willReturn(false);

        $event = new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            new EnrollmentController(),
            Request::create('/Inventory/V2/Enroll', 'POST'),
            HttpKernelInterface::MAIN_REQUEST,
        );

        // Throws an access denied exception if a session is required
        (new FirewallStrategyListener(new Firewall(), $session_manager))->onKernelController($event);
        $this->assertNull(\Session::getLoginUserID() ?: null);
    }
}
