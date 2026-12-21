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

use RuntimeException;
use Throwable;

/**
 * Task result could not be handled.
 *
 * The message can be sent to the authenticated agent.
 */
final class TaskResultException extends RuntimeException
{
    /**
     * @param bool $is_client_error Whether the agent sent invalid data, as opposed to a server failure.
     */
    public function __construct(string $message, private readonly bool $is_client_error, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function isClientError(): bool
    {
        return $this->is_client_error;
    }
}
