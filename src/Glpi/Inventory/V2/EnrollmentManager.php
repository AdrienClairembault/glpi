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

use Agent;
use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\Event;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Enrolls agents using an enrollment token.
 */
final class EnrollmentManager
{
    /**
     * Maximum length of a device ID.
     */
    public const DEVICEID_MAX_LENGTH = 255;

    /**
     * Enroll an agent.
     *
     * @param string      $plain_token The enrollment token sent by the agent
     * @param string      $deviceid    The agent device ID
     * @param string|null $client_ip   The agent IP address, null if unknown
     *
     * @return string The inventory token to give to the agent. It is not stored, only its hash is.
     *
     * @throws EnrollmentException If the enrollment is refused
     * @throws InvalidArgumentException If the device ID is not valid, see `isValidDeviceId()`
     */
    public function enroll(string $plain_token, string $deviceid, ?string $client_ip): string
    {
        if (!self::isValidDeviceId($deviceid)) {
            throw new InvalidArgumentException('Invalid device ID.');
        }

        $token = null;
        try {
            $token = $this->findToken($plain_token);
            $this->checkToken($token, $client_ip);
            $inventory_token = $this->createEnrolledAgent($token, $deviceid);
        } catch (EnrollmentException $e) {
            $this->logEvent(
                $token,
                3,
                sprintf(
                    __('Enrollment of device "%1$s" from %2$s refused: %3$s'),
                    $deviceid,
                    $client_ip ?? __('unknown address'),
                    $e->getMessage()
                )
            );
            throw $e;
        }

        $this->logEvent(
            $token,
            4,
            sprintf(
                __('Device "%1$s" enrolled from %2$s'),
                $deviceid,
                $client_ip ?? __('unknown address')
            )
        );

        return $inventory_token;
    }

    /**
     * Check whether the given device ID can be used for an enrollment.
     */
    public static function isValidDeviceId(string $deviceid): bool
    {
        return trim($deviceid) === $deviceid
            && $deviceid !== ''
            && mb_strlen($deviceid) <= self::DEVICEID_MAX_LENGTH;
    }

    /**
     * Find the enrollment token matching the given value.
     *
     * @throws EnrollmentException
     */
    private function findToken(string $plain_token): EnrollmentToken
    {
        global $DB;

        if ($plain_token === '') {
            throw new EnrollmentException(__('no enrollment token provided.'));
        }

        // Lookup is filtered by the hint, then candidates are decrypted and compared in constant time.
        $iterator = $DB->request([
            'FROM'  => EnrollmentToken::getTable(),
            'WHERE' => ['token_hint' => EnrollmentToken::computeTokenHint($plain_token)],
        ]);
        foreach ($iterator as $data) {
            $token = new EnrollmentToken();
            $token->getFromResultSet($data);
            if (hash_equals($token->getPlainToken(), $plain_token)) {
                return $token;
            }
        }

        throw new EnrollmentException(__('unknown enrollment token.'));
    }

    /**
     * Check that the token can be used by the given client.
     *
     * @throws EnrollmentException
     */
    private function checkToken(EnrollmentToken $token, ?string $client_ip): void
    {
        match ($token->getEffectiveStatus()) {
            EnrollmentToken::STATUS_REVOKED   => throw new EnrollmentException(__('the enrollment token is revoked.')),
            EnrollmentToken::STATUS_EXPIRED   => throw new EnrollmentException(__('the enrollment token is expired.')),
            EnrollmentToken::STATUS_EXHAUSTED => throw new EnrollmentException(__('the enrollment token reached its maximum number of uses.')),
            default                           => null,
        };

        $ip_range = $token->fields['ip_range'];
        if ($ip_range !== null && $ip_range !== '') {
            if ($client_ip === null || !IpUtils::checkIp($client_ip, $ip_range)) {
                throw new EnrollmentException(sprintf(
                    __('the client address is not in the allowed IP range %s.'),
                    $ip_range
                ));
            }
        }
    }

    /**
     * Consume a use of the token and create the enrolled agent.
     *
     * @return string The inventory token
     *
     * @throws EnrollmentException
     */
    private function createEnrolledAgent(EnrollmentToken $token, string $deviceid): string
    {
        global $DB;

        $DB->beginTransaction();
        try {
            // Atomic consumption: the conditions are checked again by the DB, so concurrent
            // enrollments cannot exceed the maximum number of uses.
            $DB->update(
                EnrollmentToken::getTable(),
                ['use_count' => new QueryExpression('`use_count` + 1')],
                [
                    'id'     => $token->getID(),
                    'status' => EnrollmentToken::STATUS_ACTIVE,
                    [
                        'OR' => [
                            ['date_expiration' => null],
                            ['date_expiration' => ['>', QueryFunction::now()]],
                        ],
                    ],
                    [
                        'OR' => [
                            ['max_uses' => 0],
                            new QueryExpression('`use_count` < `max_uses`'),
                        ],
                    ],
                ]
            );
            if ($DB->getAffectedRows() !== 1) {
                throw new EnrollmentException(__('the enrollment token cannot be used anymore.'));
            }

            // A device has a single valid inventory token: a new enrollment replaces the previous one.
            $enrolled = new EnrolledAgent();
            $enrolled->deleteByCriteria(['deviceid' => $deviceid], true);

            // Link the agent if it is already known, otherwise it will be linked on its first inventory.
            $agent = new Agent();
            $agents_id = $agent->getFromDBByCrit(['deviceid' => $deviceid]) ? $agent->getID() : 0;

            $inventory_token = bin2hex(random_bytes(32));
            $created = $enrolled->add([
                'deviceid'                            => $deviceid,
                'agents_id'                           => $agents_id,
                EnrollmentToken::getForeignKeyField() => $token->getID(),
                'token_hash'                          => self::hashInventoryToken($inventory_token),
            ]);
            if ($created === false) {
                throw new RuntimeException(sprintf('Unable to create the enrolled agent for device "%s".', $deviceid));
            }

            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }

        return $inventory_token;
    }

    /**
     * Compute the hash of an inventory token, as it is stored.
     */
    public static function hashInventoryToken(string $inventory_token): string
    {
        return hash('sha256', $inventory_token);
    }

    private function logEvent(?EnrollmentToken $token, int $level, string $message): void
    {
        Event::log(
            $token?->getID() ?? 0,
            EnrollmentToken::class,
            $level,
            EnrollmentToken::getLogDefaultServiceName(),
            $message
        );
    }
}
