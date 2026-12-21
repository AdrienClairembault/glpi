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

use CommonDBTM;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Inventory\Inventory;
use Log;
use Session;

use function Safe\preg_replace;

/**
 * Policy checked by the agents on their device.
 *
 * The query is run by the agent, in its own SQL dialect: GLPI only stores it, it never runs it.
 */
final class Policy extends CommonDBTM
{
    /**
     * Maximum length of the query, in bytes (size of the `TEXT` column).
     */
    public const QUERY_MAX_LENGTH = 65535;

    /**
     * Number of characters of the query displayed in lists.
     */
    private const QUERY_PREVIEW_LENGTH = 100;

    public bool $dohistory = true;

    public static string $rightname = 'config';

    public static function getTypeName($nb = 0)
    {
        return _n('Policy', 'Policies', $nb);
    }

    public static function getIcon()
    {
        return 'ti ti-shield-check';
    }

    public static function getSectorizedDetails(): array
    {
        return ['admin', Inventory::class, self::class];
    }

    public static function getLogDefaultServiceName(): string
    {
        return 'inventory';
    }

    public static function canView(): bool
    {
        // Policies are run by every agent: restricted to users who can update the configuration.
        return static::canUpdate();
    }

    public static function canCreate(): bool
    {
        // required due to usage of `config` rightname
        return static::canUpdate();
    }

    public static function canPurge(): bool
    {
        // required due to usage of `config` rightname
        return static::canUpdate();
    }

    public function cleanDBonPurge()
    {
        global $DB;

        $DB->delete(PolicyResult::getTable(), [self::getForeignKeyField() => $this->getID()]);
    }

    public function defineTabs($options = [])
    {
        $tabs = [];
        $this->addDefaultFormTab($tabs);
        $this->addStandardTab(Log::class, $tabs, $options);

        return $tabs;
    }

    public function showForm($ID, array $options = [])
    {
        $this->initForm($ID, $options);
        TemplateRenderer::getInstance()->display('pages/admin/inventory/v2/policy.html.twig', [
            'item'   => $this,
            'params' => $options,
        ]);

        return true;
    }

    public function prepareInputForAdd($input)
    {
        return $this->prepareInputs($input, true);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->prepareInputs($input, false);
    }

    /**
     * Validate inputs common to add and update.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>|false
     */
    private function prepareInputs(array $input, bool $is_new): array|false
    {
        $valid = true;

        $mandatory_fields = [
            'name'  => __('Name'),
            'query' => __('Query'),
        ];
        foreach ($mandatory_fields as $field => $label) {
            if (!$is_new && !array_key_exists($field, $input)) {
                // Not updated
                continue;
            }
            if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(__('The "%s" field is mandatory.'), $label)),
                    false,
                    ERROR
                );
                $valid = false;
            }
        }

        // The query is kept as typed: its formatting is meaningful to the user.
        if (is_string($input['query'] ?? null) && strlen($input['query']) > self::QUERY_MAX_LENGTH) {
            Session::addMessageAfterRedirect(
                htmlescape(sprintf(__('The query must not exceed %d bytes.'), self::QUERY_MAX_LENGTH)),
                false,
                ERROR
            );
            $valid = false;
        }

        return $valid ? $input : false;
    }

    /**
     * Get the beginning of the query, on a single line.
     */
    public static function getQueryPreview(string $query): string
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query));
        if (mb_strlen($query) <= self::QUERY_PREVIEW_LENGTH) {
            return $query;
        }

        return mb_substr($query, 0, self::QUERY_PREVIEW_LENGTH) . '…';
    }

    public function rawSearchOptions()
    {
        $tab = parent::rawSearchOptions();

        $tab[] = [
            'id'            => 2,
            'table'         => static::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 3,
            'table'         => static::getTable(),
            'field'         => 'query',
            'name'          => __('Query'),
            'datatype'      => 'specific',
            'searchtype'    => ['contains', 'notcontains'],
            'nosort'        => true,
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 16,
            'table'         => static::getTable(),
            'field'         => 'comment',
            'name'          => _n('Comment', 'Comments', Session::getPluralNumber()),
            'datatype'      => 'text',
        ];

        $tab[] = [
            'id'            => 19,
            'table'         => static::getTable(),
            'field'         => 'date_mod',
            'name'          => __('Last update'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $tab[] = [
            'id'            => 121,
            'table'         => static::getTable(),
            'field'         => 'date_creation',
            'name'          => __('Creation date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $tab;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        if ($field === 'query') {
            $preview = self::getQueryPreview((string) $values[$field]);
            return $preview === '' ? '' : '<code>' . htmlescape($preview) . '</code>';
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }
}
