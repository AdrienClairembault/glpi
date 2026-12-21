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
use Glpi\Error\ErrorHandler;
use Glpi\Http\Firewall;
use Glpi\Inventory\Conf;
use Glpi\Inventory\V2\EnrollmentException;
use Glpi\Inventory\V2\EnrollmentManager;
use Glpi\Security\Attribute\SecurityStrategy;
use JsonException;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function Safe\json_decode;
use function Safe\preg_match;

/**
 * Agent enrollment endpoint.
 *
 * Request:
 *  - `POST /Inventory/V2/Enroll`
 *  - `Authorization: Bearer <enrollment token>` header
 *  - JSON body: `{"deviceid": "<agent device ID>"}`
 *
 * Responses (JSON):
 *  - `201`: `{"token": "<inventory token>"}`, the token is returned only once;
 *  - `400`: invalid body;
 *  - `401`: enrollment refused, the reason is not disclosed but logged in GLPI events;
 *  - `403`: inventory is disabled.
 */
final class EnrollmentController extends AbstractController
{
    #[Route("/Inventory/V2/Enroll", name: "glpi_inventory_v2_enroll", methods: ['POST'])]
    #[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)] // Agents are authenticated by their enrollment token
    public function __invoke(Request $request): Response
    {
        if ((int) (new Conf())->enabled_inventory !== 1) {
            return new JsonResponse(['error' => 'Inventory is disabled.'], Response::HTTP_FORBIDDEN);
        }

        $deviceid = $this->getDeviceId($request);
        if ($deviceid === null) {
            return new JsonResponse(
                ['error' => 'The request body must be a JSON object with a valid "deviceid" string.'],
                Response::HTTP_BAD_REQUEST
            );
        }

        try {
            $inventory_token = (new EnrollmentManager())->enroll(
                $this->getBearerToken($request),
                $deviceid,
                $this->getClientIp($request)
            );
        } catch (EnrollmentException) {
            return new JsonResponse(
                ['error' => 'Invalid enrollment token.'],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer error="invalid_token"']
            );
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            return new JsonResponse(['error' => 'Enrollment failed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['token' => $inventory_token], Response::HTTP_CREATED);
    }

    private function getDeviceId(Request $request): ?string
    {
        try {
            $body = json_decode($request->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $deviceid = is_array($body) ? ($body['deviceid'] ?? null) : null;
        if (!is_string($deviceid) || !EnrollmentManager::isValidDeviceId($deviceid)) {
            return null;
        }

        return $deviceid;
    }

    private function getBearerToken(Request $request): string
    {
        $matches = [];
        if (preg_match('/^Bearer\s+(?<token>\S+)$/i', (string) $request->headers->get('Authorization'), $matches) !== 1) {
            return '';
        }

        return $matches['token'] ?? '';
    }

    private function getClientIp(Request $request): ?string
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
