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

use CommonDBChild;
use CommonDBTM;
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Session;

use function Safe\json_decode;

/**
 * Latest result of a policy query, run by an agent on the asset it is linked to.
 *
 * Results are only written by the task result endpoint: they cannot be created or updated manually.
 * They are deleted with their asset or their policy.
 */
final class PolicyResult extends CommonDBChild
{
    /**
     * Maximum size of the rows of a result, once encoded in JSON, in bytes.
     */
    public const ROWS_MAX_SIZE = 1048576;

    /**
     * Maximum length of an error message, in bytes (size of the `TEXT` column).
     */
    public const ERROR_MAX_LENGTH = 65535;

    public static string $itemtype = 'itemtype';
    public static string $items_id = 'items_id';
    public static bool $mustBeAttached = true;

    // Results are replaced on each run: they are not part of the asset history.
    public static bool $logs_for_parent = false;
    public bool $dohistory = false;

    public static string $rightname = 'config';

    public static function getTypeName($nb = 0)
    {
        return _n('Policy result', 'Policy results', $nb);
    }

    public static function getIcon()
    {
        return Policy::getIcon();
    }

    public static function canView(): bool
    {
        // Results are only displayed to the users who can see the policies.
        return Policy::canView();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canUpdate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /**
     * Store the result of a policy for an asset, replacing the previous one.
     *
     * @param string|null $rows  The rows, encoded in JSON, null if the query failed
     * @param string|null $error The error message, null if the query succeeded
     */
    public static function store(Policy $policy, CommonDBTM $asset, ?string $rows, ?string $error): void
    {
        global $DB;

        $now = Session::getCurrentTime() ?? date('Y-m-d H:i:s');
        $criteria = [
            Policy::getForeignKeyField() => $policy->getID(),
            'itemtype'                   => $asset::class,
            'items_id'                   => $asset->getID(),
        ];
        $values = [
            'result'   => $rows,
            'error'    => $error,
            'date_mod' => $now,
        ];

        $existing = $DB->request([
            'SELECT' => 'id',
            'FROM'   => self::getTable(),
            'WHERE'  => $criteria,
        ])->current();

        if ($existing !== null) {
            $DB->update(self::getTable(), $values, ['id' => $existing['id']]);
        } else {
            $DB->insert(self::getTable(), $criteria + $values + ['date_creation' => $now]);
        }
    }

    /**
     * @return string
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!self::isDisplayedFor($item) || !self::canView()) {
            return '';
        }

        $count = 0;
        if ($_SESSION['glpishow_count_on_tabs']) {
            $count = countElementsInTable(self::getTable(), [
                'itemtype' => $item::class,
                'items_id' => $item->getID(),
            ]);
        }

        return self::createTabEntry(Policy::getTypeName(Session::getPluralNumber()), $count, $item::class, Policy::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!self::isDisplayedFor($item) || !self::canView()) {
            return false;
        }

        self::showForItem($item);
        return true;
    }

    /**
     * Results are displayed on the assets that agents can be linked to.
     *
     * @phpstan-assert-if-true CommonDBTM $item
     */
    private static function isDisplayedFor(CommonGLPI $item): bool
    {
        global $CFG_GLPI;

        return $item instanceof CommonDBTM
            && !$item->isNewItem()
            && in_array($item::class, $CFG_GLPI['agent_types'], true);
    }

    /**
     * Display the results of the policies for the given asset.
     */
    private static function showForItem(CommonDBTM $item): void
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT'     => [
                self::getTable() . '.*',
                Policy::getTable() . '.name AS policy_name',
            ],
            'FROM'       => self::getTable(),
            'INNER JOIN' => [
                Policy::getTable() => [
                    'ON' => [
                        self::getTable()   => Policy::getForeignKeyField(),
                        Policy::getTable() => 'id',
                    ],
                ],
            ],
            'WHERE'      => [
                self::getTable() . '.itemtype' => $item::class,
                self::getTable() . '.items_id' => $item->getID(),
            ],
            'ORDER'      => [Policy::getTable() . '.name', Policy::getTable() . '.id'],
        ]);

        $results = [];
        foreach ($iterator as $data) {
            $results[] = [
                'policy_name' => (string) $data['policy_name'],
                'policy_url'  => Policy::getFormURLWithID($data[Policy::getForeignKeyField()]),
                'date'        => $data['date_mod'],
                'error'       => $data['error'],
            ] + self::getRowsTable($data['result']);
        }

        TemplateRenderer::getInstance()->display('pages/admin/inventory/v2/policy_results.html.twig', [
            'results'     => $results,
            'policy_icon' => Policy::getIcon(),
        ]);
    }

    /**
     * Get the rows of a result as a table.
     *
     * @return array{columns: array<int, string>, rows: array<int, array<int, string|null>>}
     *      Cells are aligned on the columns; a `null` cell is a SQL `NULL` value.
     */
    public static function getRowsTable(?string $rows_json): array
    {
        $rows = $rows_json === null ? [] : json_decode($rows_json, true);
        if (!is_array($rows)) {
            $rows = [];
        }

        // Rows may not all have the same columns: use all of them, in their order of appearance.
        $columns = [];
        foreach ($rows as $row) {
            foreach (array_keys((array) $row) as $column) {
                $columns[(string) $column] = true;
            }
        }
        $columns = array_keys($columns);

        $table = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $cells = [];
            foreach ($columns as $column) {
                $value = array_key_exists($column, $row) ? $row[$column] : '';
                $cells[] = match (true) {
                    $value === null => null,
                    is_bool($value) => $value ? 'true' : 'false',
                    default         => (string) $value,
                };
            }
            $table[] = $cells;
        }

        return ['columns' => array_map('strval', $columns), 'rows' => $table];
    }
}
