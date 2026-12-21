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
use CommonDBTM;
use Exception;
use Glpi\Controller\InventoryController;
use Glpi\Inventory\Inventory;
use Glpi\Inventory\Request;
use Glpi\Plugin\Hooks;
use Plugin;
use stdClass;
use Throwable;
use Toolbox;

use function Safe\ini_get;
use function Safe\json_encode;

/**
 * Tasks of enrolled agents.
 */
final class TaskManager
{
    public const TASK_INVENTORY = 'inventory';
    public const TASK_QUERY = 'query';

    /**
     * Get the tasks the agent has to run: the inventory, then a query for each policy.
     *
     * @return array<int, array{type: string, config: stdClass|array{id: int, name: string, query: string}}>
     */
    public function getTasks(EnrolledAgent $enrolled): array
    {
        global $DB;

        $tasks = [
            [
                'type'   => self::TASK_INVENTORY,
                // No specific configuration yet. An object is used, to be encoded as `{}` in JSON.
                'config' => new stdClass(),
            ],
        ];

        $policies = $DB->request([
            'SELECT' => ['id', 'name', 'query'],
            'FROM'   => Policy::getTable(),
            'ORDER'  => 'id',
        ]);
        foreach ($policies as $policy) {
            $tasks[] = [
                'type'   => self::TASK_QUERY,
                'config' => [
                    'id'    => (int) $policy['id'],
                    'name'  => (string) $policy['name'],
                    'query' => (string) $policy['query'],
                ],
            ];
        }

        return $tasks;
    }

    /**
     * Handle the result of a task.
     *
     * @param string $task   The task type
     * @param mixed  $result The task result, as decoded from JSON (objects as `stdClass`)
     *
     * @throws TaskResultException
     * @throws AgentAuthenticationException If the result concerns another device
     */
    public function handleResult(EnrolledAgent $enrolled, string $task, mixed $result, ?string $client_ip): void
    {
        match ($task) {
            self::TASK_INVENTORY => $this->handleInventoryResult($enrolled, $result, $client_ip),
            self::TASK_QUERY     => $this->handleQueryResult($enrolled, $result),
            default              => throw new TaskResultException(sprintf('Task "%s" is not available.', $task), true),
        };
    }

    /**
     * Store the result of a policy query, on the asset the agent is linked to.
     *
     * The result is `{"id": <policy ID>, "rows": [{"<column>": <value>, ...}, ...]}`,
     * or `{"id": <policy ID>, "error": "<message>"}` if the query failed on the device.
     *
     * @throws TaskResultException
     */
    private function handleQueryResult(EnrolledAgent $enrolled, mixed $data): void
    {
        if (!$data instanceof stdClass) {
            throw new TaskResultException('The query result must be a JSON object.', true);
        }
        if (!is_int($data->id ?? null)) {
            throw new TaskResultException('The query result must contain the policy "id".', true);
        }
        if (property_exists($data, 'rows') === property_exists($data, 'error')) {
            throw new TaskResultException('The query result must contain either "rows" or "error".', true);
        }

        $policy = Policy::getById($data->id);
        if (!$policy instanceof Policy) {
            throw new TaskResultException(sprintf('Policy %d does not exist.', $data->id), true);
        }

        $asset = $this->getAsset($enrolled);
        if ($asset === null) {
            throw new TaskResultException('No asset is linked to this agent yet: an inventory must be sent first.', true);
        }

        if (property_exists($data, 'error')) {
            if (!is_string($data->error) || trim($data->error) === '') {
                throw new TaskResultException('The query "error" must be a non-empty string.', true);
            }
            if (strlen($data->error) > PolicyResult::ERROR_MAX_LENGTH) {
                throw new TaskResultException(
                    sprintf('The query "error" must not exceed %d bytes.', PolicyResult::ERROR_MAX_LENGTH),
                    true
                );
            }
            PolicyResult::store($policy, $asset, null, $data->error);
            return;
        }

        if (!is_array($data->rows) || !array_is_list($data->rows)) {
            throw new TaskResultException('The query "rows" must be a list of objects.', true);
        }
        foreach ($data->rows as $row) {
            if (!$row instanceof stdClass) {
                throw new TaskResultException('The query "rows" must be a list of objects.', true);
            }
            foreach (get_object_vars($row) as $value) {
                if ($value !== null && !is_scalar($value)) {
                    throw new TaskResultException(
                        'The query rows values must be strings, numbers, booleans or null.',
                        true
                    );
                }
            }
        }

        $rows = json_encode($data->rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($rows) > PolicyResult::ROWS_MAX_SIZE) {
            throw new TaskResultException(
                sprintf('The query "rows" must not exceed %d bytes once encoded in JSON.', PolicyResult::ROWS_MAX_SIZE),
                true
            );
        }

        PolicyResult::store($policy, $asset, $rows, null);
    }

    /**
     * Get the asset the enrolled agent is linked to, through the agent created by its inventory.
     */
    private function getAsset(EnrolledAgent $enrolled): ?CommonDBTM
    {
        global $CFG_GLPI;

        $agent = Agent::getById((int) $enrolled->fields['agents_id']);
        if (!$agent instanceof Agent || !in_array($agent->fields['itemtype'], $CFG_GLPI['agent_types'], true)) {
            return null;
        }

        $asset = getItemForItemtype($agent->fields['itemtype']);
        if (!$asset instanceof CommonDBTM || !$asset->getFromDB((int) $agent->fields['items_id'])) {
            return null;
        }

        return $asset;
    }

    /**
     * @throws TaskResultException
     * @throws AgentAuthenticationException
     */
    private function handleInventoryResult(EnrolledAgent $enrolled, mixed $data, ?string $client_ip): void
    {
        if (!$data instanceof stdClass) {
            throw new TaskResultException('The inventory result must be a JSON object.', true);
        }
        if (!is_string($data->deviceid ?? null)) {
            throw new TaskResultException('The inventory result must contain a "deviceid" string.', true);
        }
        if (property_exists($data, 'action') && $data->action !== Request::INVENT_ACTION) {
            throw new TaskResultException('The inventory result must be a local inventory.', true);
        }

        (new AgentAuthenticator())->checkDevice($enrolled, $data->deviceid, $client_ip);

        $this->raiseLimits();

        try {
            $data = Plugin::doHook(Hooks::PRE_INVENTORY, $data);
        } catch (Exception $e) {
            throw new TaskResultException('Rejected by a plugin: ' . $e->getMessage(), true, $e);
        }
        if ($data === null) {
            throw new TaskResultException('Rejected by a plugin: No reason specified', true);
        }

        $inventory = new Inventory();
        $inventory
            ->setDiscovery(false)
            ->setRequestQuery(Request::INVENT_ACTION)
            ->setData($data, Request::JSON_MODE);

        if ($inventory->inError()) {
            // Only the JSON schema validation reports errors.
            throw new TaskResultException(implode("\n", $inventory->getErrors()), true);
        }

        // Global flag used to detect the inventory context, see `Session::isInventory()`.
        InventoryController::$is_running = true;
        try {
            $inventory->doInventory();
        } catch (Throwable $e) {
            throw new TaskResultException('The inventory could not be handled.', false, $e);
        } finally {
            InventoryController::$is_running = false;
        }

        Plugin::doHookFunction(Hooks::POST_INVENTORY, $inventory->getRawData());

        $this->linkAgent($enrolled, $inventory->getAgent());
    }

    /**
     * Link the enrolled agent to the agent created or updated by the inventory.
     */
    private function linkAgent(EnrolledAgent $enrolled, mixed $agent): void
    {
        if (!$agent instanceof Agent || $agent->isNewItem() || $agent->getID() === $enrolled->fields['agents_id']) {
            return;
        }

        $enrolled->update([
            'id'        => $enrolled->getID(),
            'agents_id' => $agent->getID(),
        ]);
    }

    /**
     * Raise memory and time limits, as done by the legacy inventory endpoint: some inventories are huge.
     */
    private function raiseLimits(): void
    {
        $memory_limit       = (int) Toolbox::getMemoryLimit();
        $max_execution_time = ini_get('max_execution_time');
        if ($memory_limit > 0 && $memory_limit < (1024 * 1024 * 1024)) {
            Toolbox::safeIniSet('memory_limit', '1024M');
        }
        if ($max_execution_time > 0 && $max_execution_time < 300) {
            Toolbox::safeIniSet('max_execution_time', '300');
        }
    }
}
