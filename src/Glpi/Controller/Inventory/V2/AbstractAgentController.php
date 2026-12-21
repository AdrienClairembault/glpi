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

use Glpi\Controller\AbstractController;
use Glpi\Inventory\Conf;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function Safe\preg_match;

/**
 * Base class of the endpoints used by enrolled agents.
 *
 * These endpoints are stateless (see `SessionManager::isResourceStateless()`) and answer in JSON,
 * errors are returned as `{"error": "<message>"}`.
 */
abstract class AbstractAgentController extends AbstractController
{
    /**
     * Get the error response to send when inventory is disabled, null if it is enabled.
     */
    protected function checkInventoryIsEnabled(): ?JsonResponse
    {
        if ((int) (new Conf())->enabled_inventory !== 1) {
            return $this->getErrorResponse('Inventory is disabled.', Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * @param array<string, string> $headers
     */
    protected function getErrorResponse(string $message, int $status, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status, $headers);
    }

    /**
     * Get the response to send when the bearer token is refused. The reason must not be disclosed.
     */
    protected function getInvalidTokenResponse(string $message): JsonResponse
    {
        return $this->getErrorResponse(
            $message,
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer error="invalid_token"']
        );
    }

    /**
     * Get the token sent in the `Authorization: Bearer <token>` header, an empty string if there is none.
     */
    protected function getBearerToken(Request $request): string
    {
        $matches = [];
        if (preg_match('/^Bearer\s+(?<token>\S+)$/i', (string) $request->headers->get('Authorization'), $matches) !== 1) {
            return '';
        }

        return $matches['token'] ?? '';
    }

    /**
     * Get the client IP address, null if it cannot be trusted.
     */
    protected function getClientIp(Request $request): ?string
    {
        try {
            $ip = $request->getClientIp();
        } catch (ConflictingHeadersException) {
            // The trusted proxies headers contain different client IPs.
            return null;
        }

        // Once the conflict has been reported, Symfony returns `0.0.0.0` on the next calls on the same request.
        return $ip !== '0.0.0.0' ? $ip : null;
    }
}
