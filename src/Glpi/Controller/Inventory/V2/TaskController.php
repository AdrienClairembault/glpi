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

namespace Glpi\Controller\Inventory\V2;

use Glpi\Error\ErrorHandler;
use Glpi\Http\Firewall;
use Glpi\Inventory\V2\AgentAuthenticationException;
use Glpi\Inventory\V2\AgentAuthenticator;
use Glpi\Inventory\V2\EnrolledAgent;
use Glpi\Inventory\V2\TaskManager;
use Glpi\Inventory\V2\TaskResultException;
use Glpi\Security\Attribute\SecurityStrategy;
use JsonException;
use Safe\Exceptions\ZlibException;
use stdClass;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function Safe\gzdecode;
use function Safe\gzinflate;
use function Safe\gzuncompress;
use function Safe\json_decode;

/**
 * Endpoints used by enrolled agents to get their tasks and send the tasks results.
 *
 * Both require the `Authorization: Bearer <inventory token>` header, the token being the one received on enrollment.
 *
 * `GET /Inventory/V2/Tasks`:
 *  - `200`: `{"tasks": [<task>, ...]}`, each task being `{"type": "<task type>", "config": <task configuration>}`:
 *    - first, the inventory task: `{"type": "inventory", "config": {}}`;
 *    - then, a query task for each policy, ordered by policy ID:
 *      `{"type": "query", "config": {"id": <policy ID>, "name": "<policy name>", "query": "<SQL query>"}}`.
 *
 * `POST /Inventory/V2/TaskResult`, with a JSON body `{"task": "<task type>", "result": <task result>}`.
 * For the `inventory` task, the result is the inventory, in the format accepted by the `/Inventory` endpoint;
 * its `deviceid` must be the one of the enrolled agent.
 * For the `query` task, the result is `{"id": <policy ID>, "rows": [{"<column>": <value>, ...}, ...]}`,
 * or `{"id": <policy ID>, "error": "<message>"}` if the query failed; values must be scalars or null.
 * It replaces the previous result of the policy, on the asset the agent is linked to (an inventory must have been sent first).
 * The body can be compressed, using the `Content-Encoding` header (`gzip`, `deflate`, or `br` if the PHP Brotli
 * extension is installed).
 *  - `200`: `{"status": "ok"}`;
 *  - `400`: invalid body, unknown task or invalid task result;
 *  - `415`: unsupported content encoding;
 *  - `500`: the task result could not be handled.
 *
 * Common responses (JSON, errors as `{"error": "<message>"}`):
 *  - `401`: invalid inventory token, the reason is not disclosed but logged in GLPI events;
 *  - `403`: inventory is disabled.
 */
final class TaskController extends AbstractAgentController
{
    #[Route("/Inventory/V2/Tasks", name: "glpi_inventory_v2_tasks", methods: ['GET'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)] // Agents are authenticated by their inventory token
    public function getTasks(Request $request): Response
    {
        if (($response = $this->checkInventoryIsEnabled()) !== null) {
            return $response;
        }

        try {
            $enrolled = $this->authenticate($request);
            $tasks = (new TaskManager())->getTasks($enrolled);
        } catch (AgentAuthenticationException) {
            return $this->getInvalidTokenResponse('Invalid inventory token.');
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            return $this->getErrorResponse('Tasks could not be retrieved.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['tasks' => $tasks]);
    }

    #[Route("/Inventory/V2/TaskResult", name: "glpi_inventory_v2_task_result", methods: ['POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)] // Agents are authenticated by their inventory token
    public function taskResult(Request $request): Response
    {
        if (($response = $this->checkInventoryIsEnabled()) !== null) {
            return $response;
        }

        try {
            // Authenticate first: nothing is decoded for unknown clients.
            $enrolled = $this->authenticate($request);
            ['task' => $task, 'result' => $result] = $this->getBody($request);
            (new TaskManager())->handleResult($enrolled, $task, $result, $this->getClientIp($request));
        } catch (AgentAuthenticationException) {
            return $this->getInvalidTokenResponse('Invalid inventory token.');
        } catch (HttpException $e) {
            return $this->getErrorResponse($e->getMessage(), $e->getStatusCode());
        } catch (TaskResultException $e) {
            if ($e->isClientError()) {
                return $this->getErrorResponse($e->getMessage(), Response::HTTP_BAD_REQUEST);
            }
            ErrorHandler::logCaughtException($e->getPrevious() ?? $e);
            return $this->getErrorResponse($e->getMessage(), Response::HTTP_INTERNAL_SERVER_ERROR);
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            return $this->getErrorResponse('The task result could not be handled.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * @throws AgentAuthenticationException
     */
    private function authenticate(Request $request): EnrolledAgent
    {
        return (new AgentAuthenticator())->authenticate($this->getBearerToken($request), $this->getClientIp($request));
    }

    /**
     * @return array{task: string, result: mixed}
     *
     * @throws HttpException
     */
    private function getBody(Request $request): array
    {
        $error = 'The request body must be a JSON object with a "task" string and a "result".';

        try {
            $body = json_decode($this->decodeContent($request), false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BadRequestHttpException($error);
        }

        if (!$body instanceof stdClass || !is_string($body->task ?? null) || !property_exists($body, 'result')) {
            throw new BadRequestHttpException($error);
        }

        return ['task' => $body->task, 'result' => $body->result];
    }

    /**
     * Get the request content, decoded according to its `Content-Encoding` header.
     *
     * @throws HttpException
     */
    private function decodeContent(Request $request): string
    {
        $content = $request->getContent();

        $encodings = array_filter(array_map(
            static fn(string $encoding): string => strtolower(trim($encoding)),
            explode(',', (string) $request->headers->get('Content-Encoding'))
        ));

        // Encodings are listed in the order they were applied.
        foreach (array_reverse($encodings) as $encoding) {
            try {
                // The content is sent by the client: invalid data must not trigger PHP warnings, hence the `@`.
                $content = match ($encoding) {
                    'identity'       => $content,
                    'gzip', 'x-gzip' => @gzdecode($content),
                    'deflate'        => $this->inflate($content),
                    'br'             => $this->brotliDecode($content),
                    default          => throw new UnsupportedMediaTypeHttpException(
                        sprintf('Content encoding "%s" is not supported.', $encoding)
                    ),
                };
            } catch (ZlibException) {
                throw new BadRequestHttpException(sprintf('The request body could not be decoded as "%s".', $encoding));
            }
        }

        return $content;
    }

    /**
     * @throws ZlibException
     */
    private function inflate(string $content): string
    {
        // HTTP `deflate` is the zlib format, but some clients send raw deflate data.
        try {
            return @gzuncompress($content);
        } catch (ZlibException) {
            return @gzinflate($content);
        }
    }

    /**
     * @throws HttpException
     */
    private function brotliDecode(string $content): string
    {
        if (!function_exists('brotli_uncompress')) {
            throw new UnsupportedMediaTypeHttpException('Content encoding "br" is not supported.');
        }

        $decoded = @brotli_uncompress($content);
        if (!is_string($decoded)) {
            throw new BadRequestHttpException('The request body could not be decoded as "br".');
        }

        return $decoded;
    }
}
