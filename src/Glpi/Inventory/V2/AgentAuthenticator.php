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

namespace Glpi\Inventory\V2;

use Glpi\Event;

/**
 * Authenticates enrolled agents using the inventory token they received on enrollment.
 */
final class AgentAuthenticator
{
    /**
     * Get the enrolled agent owning the given inventory token.
     *
     * @param string      $plain_token The inventory token sent by the agent
     * @param string|null $client_ip   The agent IP address, null if unknown (only used for logging)
     *
     * @throws AgentAuthenticationException
     */
    public function authenticate(string $plain_token, ?string $client_ip): EnrolledAgent
    {
        if ($plain_token === '') {
            $this->refuse(null, $client_ip, __('no inventory token provided.'));
        }

        // The token is a long random value: its hash can be looked up directly.
        $enrolled = new EnrolledAgent();
        if (!$enrolled->getFromDBByCrit(['token_hash' => EnrollmentManager::hashInventoryToken($plain_token)])) {
            $this->refuse(null, $client_ip, __('unknown inventory token.'));
        }

        return $enrolled;
    }

    /**
     * Check that data sent by an agent concerns its own device.
     *
     * @throws AgentAuthenticationException
     */
    public function checkDevice(EnrolledAgent $enrolled, string $deviceid, ?string $client_ip): void
    {
        if (!hash_equals((string) $enrolled->fields['deviceid'], $deviceid)) {
            $this->refuse(
                $enrolled,
                $client_ip,
                sprintf(
                    __('the inventory token belongs to device "%1$s", but data was sent for device "%2$s".'),
                    $enrolled->fields['deviceid'],
                    $deviceid
                )
            );
        }
    }

    /**
     * @throws AgentAuthenticationException
     */
    private function refuse(?EnrolledAgent $enrolled, ?string $client_ip, string $reason): never
    {
        Event::log(
            $enrolled?->getID() ?? 0,
            EnrolledAgent::class,
            3,
            EnrolledAgent::getLogDefaultServiceName(),
            sprintf(
                __('Agent request from %1$s refused: %2$s'),
                $client_ip ?? __('unknown address'),
                $reason
            )
        );

        throw new AgentAuthenticationException($reason);
    }
}
